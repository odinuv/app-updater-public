<?php

declare(strict_types=1);

namespace App\Step;

use App\Support\ShellResult;
use App\Support\StaleBaselinePruner;

/**
 * Runs after phpstan-source-fix to catch test regressions introduced by the LLM fixes.
 *
 * PipelineRunner captures HEAD immediately before each block's phpstan-tests-fix step and
 * delivers it as StepContext::$preFixHash, which scopes both the diff that identifies the
 * phpstan-era changes and the checkouts that undo them.
 *
 * Phase 1 is surgical: revert the tests/ files that both changed during the phpstan fixes and
 * appear in the failure output. Phase 2 is the coarse fallback — additionally revert every src/
 * file changed since the snapshot, which catches the PHPDoc-vs-native type mismatches that pass
 * every per-file gate yet break callers using runtime PHPDoc reflection (Valinor, the Symfony
 * serializer). Phase 3 un-reverts everything when neither helped, leaving the failures to
 * surface at the next *-tests step as pre-existing.
 *
 * Returns NothingToDo when tests already pass.
 */
final class PhpstanRegressionFixStep extends AbstractStep
{
    public function run(StepContext $ctx): StepResult
    {
        $distNeonPath = $ctx->workDir . '/phpstan.neon.dist';
        if (!file_exists($distNeonPath)) {
            return StepResult::prerequisiteFailed('No phpstan.neon.dist found');
        }

        $phpunitScript = $this->findPhpunitScriptName($ctx);
        if ($phpunitScript === null) {
            return StepResult::prerequisiteFailed(
                'Cannot determine phpunit script name from composer.json — cannot verify regressions.',
            );
        }
        $testResult = $this->runTests($ctx, $phpunitScript);

        if ($testResult->exitCode === 0) {
            return StepResult::nothingToDo('Tests pass, no phpstan regressions detected');
        }

        $initialFailures = $this->countFailures($testResult->output);
        $this->logger->warning('PhpstanRegressionFixStep: tests failing after phpstan fixes', [
            'exit_code'        => $testResult->exitCode,
            'initial_failures' => $initialFailures,
        ]);

        $changedTestFiles = $this->getFilesChangedSincePreFix($ctx, 'tests/');
        $changedSrcFiles  = $this->getFilesChangedSincePreFix($ctx, 'src/');

        if ($changedTestFiles === [] && $changedSrcFiles === []) {
            // The phpstan-fix block changed no src/ or tests/ file, so it cannot have caused the
            // failures: they are pre-existing or environmental. Defer to the next *-tests gate,
            // which retries and reports with clean signal, rather than halt here.
            if ($ctx->preFixHash === null) {
                $this->logger->warning(
                    'PhpstanRegressionFixStep: no pre-fix hash set — cannot scope reverts; '
                    . 'deferring failing tests to the next -tests step',
                    ['initial_failures' => $initialFailures],
                );
            } else {
                $this->logger->info(
                    'PhpstanRegressionFixStep: phpstan fixes changed no src/ or tests/ files, so they '
                    . 'cannot have caused the failing tests; deferring to the next -tests step',
                    ['initial_failures' => $initialFailures],
                );
            }

            return StepResult::nothingToDo(
                'Tests failing but the phpstan-fix block changed no src/ or tests/ files — the failure '
                . 'is pre-existing or environmental and will be surfaced (with retry) at the next '
                . '-tests / build gate.',
            );
        }

        $failingTestFiles = $this->parseFailingTestFiles($ctx, $testResult->output);

        // Phase 1 — surgical: only the test files that both changed during phpstan-tests-fix
        // and appear in the current failure output.
        $revertedTests = [];
        foreach ($failingTestFiles as $file) {
            if (!in_array($file, $changedTestFiles, true)) {
                $this->logger->info(
                    'PhpstanRegressionFixStep: failing file not in phpstan-changed tests, skipping',
                    ['file' => $file],
                );
                continue;
            }
            if ($this->restoreToPrePhpstanState($ctx, $file)) {
                $revertedTests[] = $file;
                $this->logger->info('PhpstanRegressionFixStep: restored test file to pre-phpstan state', [
                    'file' => $file,
                ]);
            }
        }

        if ($revertedTests !== []) {
            $this->regenBaseline($ctx, $distNeonPath, 'after test-side revert');
            $verify = $this->runTests($ctx, $phpunitScript);
            if ($verify->exitCode === 0) {
                return $this->successResult($ctx, $revertedTests, [], $initialFailures, 0);
            }
            $this->logger->warning(
                'PhpstanRegressionFixStep: tests still failing after test-side revert; trying src-side revert',
                [
                    'reverted_tests'  => $revertedTests,
                    'failures_after'  => $this->countFailures($verify->output),
                    'failures_before' => $initialFailures,
                ],
            );
        } else {
            $this->logger->info(
                'PhpstanRegressionFixStep: no overlap between failing tests and phpstan-changed tests; '
                . 'skipping straight to src-side revert',
                [
                    'failing'         => $failingTestFiles,
                    'phpstan_changed' => $changedTestFiles,
                ],
            );
        }

        // Phase 2 — coarse: every src/ file phpstan-source-fix touched.
        $revertedSrc = [];
        foreach ($changedSrcFiles as $file) {
            if ($this->restoreToPrePhpstanState($ctx, $file)) {
                $revertedSrc[] = $file;
            }
        }

        if ($revertedSrc !== []) {
            $this->regenBaseline($ctx, $distNeonPath, 'after src-side revert');
            $verify = $this->runTests($ctx, $phpunitScript);

            if ($verify->exitCode === 0) {
                return $this->successResult($ctx, $revertedTests, $revertedSrc, $initialFailures, 0);
            }

            // Count-based, not binary: keep the reverts whenever they reduced the failure count,
            // even if not to zero. A binary exit-code check would treat "12 → 2" like "12 → 12"
            // and throw the improvement away in phase 3.
            $remainingFailures = $this->countFailures($verify->output);
            if ($initialFailures !== null
                && $remainingFailures !== null
                && $remainingFailures < $initialFailures
            ) {
                $this->logger->info(
                    'PhpstanRegressionFixStep: combined revert reduced failure count — keeping reverts; '
                    . 'remaining failures will surface at the next -tests step',
                    [
                        'failures_before'   => $initialFailures,
                        'failures_after'    => $remainingFailures,
                        'reverted_tests'    => $revertedTests,
                        'reverted_src'      => $revertedSrc,
                    ],
                );
                return $this->successResult($ctx, $revertedTests, $revertedSrc, $initialFailures, $remainingFailures);
            }

            $this->logger->warning(
                'PhpstanRegressionFixStep: tests still failing after combined test+src revert and count '
                . 'did not drop — un-reverting; failures appear pre-existing',
                [
                    'reverted_tests'    => $revertedTests,
                    'reverted_src'      => $revertedSrc,
                    'failures_before'   => $initialFailures,
                    'failures_after'    => $remainingFailures,
                ],
            );
        }

        // Phase 3 — nothing helped: restore the LLM's work so the annotation gains aren't lost,
        // and let the following *-tests step surface the real failures.
        foreach (array_merge($revertedTests, $revertedSrc) as $file) {
            $this->shell->run(
                $ctx->workDir,
                sprintf('git checkout HEAD -- %s', escapeshellarg($file)),
            );
        }
        $this->regenBaseline($ctx, $distNeonPath, 'after un-revert');

        return StepResult::nothingToDo(
            'Tests still failing after reverting both phpstan-fix test files and source files '
            . '(failure count did not drop) — failures are pre-existing from the package upgrade '
            . 'and will be caught by the -tests step.',
        );
    }

    /**
     * @param list<string> $revertedTests
     * @param list<string> $revertedSrc
     */
    private function successResult(
        StepContext $ctx,
        array $revertedTests,
        array $revertedSrc,
        ?int $failuresBefore,
        int $failuresAfter,
    ): StepResult {
        $changedFiles = $this->shell->getChangedFiles($ctx->workDir);
        $summaryParts = [];
        if ($revertedTests !== []) {
            $summaryParts[] = sprintf(
                '%d test file(s): %s',
                count($revertedTests),
                implode(', ', $revertedTests),
            );
        }
        if ($revertedSrc !== []) {
            $summaryParts[] = sprintf(
                '%d source file(s): %s',
                count($revertedSrc),
                implode(', ', $revertedSrc),
            );
        }

        $countNote = $failuresBefore !== null
            ? sprintf(' (failures %d → %d)', $failuresBefore, $failuresAfter)
            : '';

        return StepResult::success(
            'Reverted phpstan-fix changes that caused test regressions: '
            . implode('; ', $summaryParts)
            . $countNote,
            $changedFiles,
        );
    }

    /**
     * Total of `Failures:` + `Errors:` from phpunit's summary line — not the deprecations,
     * notices or risky tests that share it. Null when there is no summary line at all (truncated
     * output, paratest crashed before printing), so callers can fall back to the exit code.
     *
     * ANSI colour is stripped first: `colors="true"` emits `\x1b[37;41mTests: 494\x1b[0m`, whose
     * escape ends in `m` and glues to `Tests`, defeating the `\b` below on every coloured run.
     */
    private function countFailures(string $output): ?int
    {
        $output = (string) preg_replace('/\x1b\[[0-9;]*m/', '', $output);
        if (!preg_match('/\bTests:\s+\d+/', $output)) {
            return null;
        }
        $errors = 0;
        $failures = 0;
        if (preg_match('/\bErrors:\s+(\d+)/', $output, $m)) {
            $errors = (int) $m[1];
        }
        if (preg_match('/\bFailures:\s+(\d+)/', $output, $m)) {
            $failures = (int) $m[1];
        }
        return $errors + $failures;
    }

    private function runTests(StepContext $ctx, string $phpunitScript): ShellResult
    {
        return $this->shell->run(
            $ctx->workDir,
            $this->buildPhpunitCommand($ctx, $phpunitScript) . ' 2>&1',
        );
    }

    private function regenBaseline(StepContext $ctx, string $distNeonPath, string $reason): void
    {
        $this->logger->info('PhpstanRegressionFixStep: regenerating baseline', ['reason' => $reason]);
        $this->shell->run(
            $ctx->workDir,
            StaleBaselinePruner::regenerateCommand($ctx->composerCommand),
        );
        $this->syncBaselineInclude($ctx, $distNeonPath);
    }

    /**
     * Files under $pathPrefix changed between the pre-fix snapshot and HEAD, which scopes the
     * reverts to the phpstan-fix era rather than the whole block.
     *
     * @return list<string>
     */
    private function getFilesChangedSincePreFix(StepContext $ctx, string $pathPrefix): array
    {
        if ($ctx->preFixHash === null) {
            return [];
        }

        $result = $this->shell->run(
            $ctx->workDir,
            sprintf('git diff --name-only %s HEAD -- %s', $ctx->preFixHash, $pathPrefix),
        );

        $files = [];
        foreach (explode("\n", $result->output) as $file) {
            $file = trim($file);
            if ($file !== '') {
                $files[] = $file;
            }
        }

        return $files;
    }

    /**
     * Relative test file paths from phpunit failure output — both the
     * "1) App\Tests\Foo\BarTest::method" lines and the /code/-prefixed docker paths.
     *
     * @return list<string>
     */
    private function parseFailingTestFiles(StepContext $ctx, string $output): array
    {
        $workDir = $ctx->workDir;
        $files = [];

        // "1) App\Tests\Foo\BarTest::testSomething" → tests/Foo/BarTest.php
        preg_match_all('/^\s*\d+\)\s+([A-Za-z\\\\]+Test)::/m', $output, $classMatches);
        foreach ($classMatches[1] as $class) {
            $relative = (string) preg_replace('/^App\\\\Tests\\\\/', 'tests/', $class);
            $relative = str_replace('\\', '/', $relative) . '.php';
            if (file_exists($workDir . '/' . $relative)) {
                $files[] = $relative;
            }
        }

        // Stack-trace paths like "/code/libs/foo/tests/Foo/BarTest.php:123".
        preg_match_all('#/code/[^\s:]+\.php#', $output, $pathMatches);
        foreach ($pathMatches[0] as $abs) {
            $relative = $this->containerPathToRelative($ctx, $abs);
            if (str_starts_with($relative, 'tests/') && file_exists($workDir . '/' . $relative)) {
                $files[] = $relative;
            }
        }

        return array_values(array_unique($files));
    }

    private function restoreToPrePhpstanState(StepContext $ctx, string $file): bool
    {
        if ($ctx->preFixHash === null) {
            $this->logger->warning('PhpstanRegressionFixStep: no pre-fix hash set, cannot restore', ['file' => $file]);
            return false;
        }

        $result = $this->shell->run(
            $ctx->workDir,
            sprintf('git checkout %s -- %s', $ctx->preFixHash, $file),
        );

        if ($result->exitCode !== 0) {
            $this->logger->warning('PhpstanRegressionFixStep: git checkout failed', [
                'file'   => $file,
                'hash'   => $ctx->preFixHash,
                'output' => $result->output,
            ]);
        }

        return $result->exitCode === 0;
    }
}
