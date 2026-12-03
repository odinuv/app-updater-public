<?php

declare(strict_types=1);

namespace App\Step;

use App\Agent\CodeFixerAgent;
use App\Support\EphemeralBuildRetry;
use App\Support\FixMemory;
use App\Support\FixProposer;
use App\Support\ModelCatalog;
use App\Support\RectorRunner;
use App\Support\ShellRunner;
use Psr\Log\LoggerInterface;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Removes the #[AllowMockObjectsWithoutExpectations] attributes PhpUnitStep added during the
 * PHPUnit 12 upgrade, by fixing the underlying mocks instead — createMock → createStub, or an
 * added ->expects(). Must therefore run after PhpUnitStep.
 *
 * Per file: strip the attribute, run that file's tests to collect the real notices, hand them
 * plus the file to the LLM (after a deterministic Rector pre-pass), then re-run. The fix is kept
 * only when every notice for the file is gone and no error appeared; otherwise the original is
 * restored and, once the attempts run out, the file is skipped.
 */
final class PhpUnitNoticesFixStep extends AbstractStep
{
    private const int MIN_FIX_ITERATIONS = 30;
    private const int MAX_PASSES_PER_FILE = 2;

    /** Single memory key — all mock-object fix examples share one bucket. */
    private const string MEMORY_IDENTIFIER = 'mock_object';

    private const string ATTRIBUTE_SHORT = 'AllowMockObjectsWithoutExpectations';
    private const string ATTRIBUTE_FQCN  = 'PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations';

    public function __construct(
        ShellRunner $shell,
        #[Autowire(service: 'monolog.logger.agent')] LoggerInterface $logger,
        private readonly CodeFixerAgent $codeFixer,
        #[Autowire(service: 'app.fix_memory.phpunit')] private readonly FixMemory $fixMemory,
        private readonly RectorRunner $rector,
        private readonly EphemeralBuildRetry $ephemeralRetry,
        private readonly FixProposer $proposer,
    ) {
        parent::__construct($shell, $logger);
    }

    public function run(StepContext $ctx): StepResult
    {
        $phpunitScript = $this->findPhpunitScriptName($ctx);
        if ($phpunitScript === null) {
            return StepResult::prerequisiteFailed(
                'Cannot determine phpunit script from CI command — skipping notices fix.',
            );
        }

        $attributeFiles = $this->findFilesWithAttribute($ctx);
        if ($attributeFiles === []) {
            return StepResult::nothingToDo('No #[AllowMockObjectsWithoutExpectations] attributes found.');
        }

        $this->runFixLoop($ctx, $phpunitScript);

        $changedFiles = $this->shell->getChangedFiles($ctx->workDir);
        if ($changedFiles === []) {
            return StepResult::nothingToDo('PHPUnit notices fix loop made no net changes.');
        }

        // Cross-file regressions, with EphemeralBuildRetry so an external-service flake doesn't
        // undo a clean fix loop. The per-file runs above stay direct — a retry there would mask
        // the notices they exist to find.
        $this->logger->info('PhpUnitNoticesFixStep: running full test suite for final validation');
        $fullSuiteStart = microtime(true);
        $fullResult = $this->ephemeralRetry->run(
            $ctx->workDir,
            $ctx->composerCommand . ' ' . $phpunitScript,
            'PhpUnitNoticesFixStep',
        );
        $this->logger->info('PhpUnitNoticesFixStep: full suite complete', [
            'duration_s' => round(microtime(true) - $fullSuiteStart, 1),
            'successful' => $fullResult->successful(),
        ]);

        if (!$fullResult->successful() && $this->outputHasErrors($fullResult->output)) {
            return StepResult::buildFailed(
                "PHPUNIT_FAILED: Full-suite validation after notices fix failed.\n\n{$fullResult->output}",
            );
        }

        $remaining = count($this->findFilesWithAttribute($ctx));
        $fixed = count($attributeFiles) - $remaining;

        $fileList = implode("\n", array_map(fn ($f) => "  {$f}", $changedFiles));
        return StepResult::success(
            sprintf(
                "PHPUnit notices fix complete.\nFiles changed:\n%s\n"
                . '#[AllowMockObjectsWithoutExpectations] attributes removed: %d, remaining: %d',
                $fileList,
                $fixed,
                $remaining,
            ),
            $changedFiles,
        );
    }


    private function runFixLoop(StepContext $ctx, string $phpunitScript): void
    {
        /** @var list<string> $skippedFiles Files that exhausted all model attempts. */
        $skippedFiles = [];
        /** @var array<string, int> $retryCounts File → total attempts so far. */
        $retryCounts = [];
        /** @var array<string, true> $rectorProcessed Files already through the Rector pre-pass. */
        $rectorProcessed = [];
        /** @var ?bool $rectorAvailable */
        $rectorAvailable = null;

        // Worst case per file: every model attempt fails, one iteration gives up, one closes the
        // file with no notices left. The constant is a floor, so small repos stay generous.
        $maxIterations = max(
            self::MIN_FIX_ITERATIONS,
            count($this->findFilesWithAttribute($ctx)) * (self::MAX_PASSES_PER_FILE + 2),
        );

        for ($i = 1; $i <= $maxIterations; $i++) {
            $remaining = array_values(array_filter(
                $this->findFilesWithAttribute($ctx),
                fn (string $f) => !in_array($f, $skippedFiles, true),
            ));

            if ($remaining === []) {
                break;
            }

            $targetFile = $remaining[0];
            $relPath = $this->toRelativePath($ctx->workDir, $targetFile);
            $originalContent = (string) file_get_contents($targetFile);

            // Temporarily remove the attribute so phpunit reports the actual notices.
            $contentWithoutAttr = $this->removeAttribute($originalContent);
            file_put_contents($targetFile, $contentWithoutAttr);

            // Rector first, once per file: if its deterministic rewrites clean up enough mocks,
            // the notice scan below comes back empty and the file closes without an LLM call.
            if (!isset($rectorProcessed[$targetFile])) {
                $rectorProcessed[$targetFile] = true;
                if ($rectorAvailable === null) {
                    $rectorAvailable = $this->rector->ensureInstalled($ctx, withPhpUnit: true);
                }
                if ($rectorAvailable) {
                    $this->runRectorMockPrePassOnFile($ctx, $relPath, $contentWithoutAttr);
                    $contentWithoutAttr = (string) file_get_contents($targetFile);
                }
            }

            $t0 = microtime(true);
            $testResult = $this->runComposerCommand(
                $ctx,
                $phpunitScript . ' -- ' . escapeshellarg($relPath) . ' 2>&1',
            );
            $this->logger->info('PhpUnitNoticesFixStep: per-file run (notices scan)', [
                'file'       => $relPath,
                'duration_s' => round(microtime(true) - $t0, 1),
                'iteration'  => $i,
            ]);

            $noticesBefore = $this->parseNoticesForFile($testResult->output, $targetFile, $ctx);

            if ($noticesBefore === []) {
                // Removing the attribute can only turn notices on, never cause a failure, so a
                // red run here means the Rector pre-pass broke the file — e.g. miscounting a
                // `willReturnMap([2 entries])` as `->expects($this->exactly(2))`, which both
                // phpstan and the notice scan accept. Restore the original: the tests go green
                // again and the notice stays silenced.
                if ($this->phpunitRunHasFailures($testResult->output)) {
                    $this->logger->warning(
                        'PhpUnitNoticesFixStep: no notices but tests fail after rector pre-pass — restoring original',
                        ['file' => $targetFile, 'iteration' => $i],
                    );
                    file_put_contents($targetFile, $originalContent);
                    $skippedFiles[] = $targetFile;
                    continue;
                }

                $this->logger->info(
                    'PhpUnitNoticesFixStep: no notices after removing attribute, keeping removed',
                    ['file' => $targetFile, 'iteration' => $i],
                );
                continue;
            }

            $currentAttempt = ($retryCounts[$targetFile] ?? 0) + 1;
            $retryCounts[$targetFile] = $currentAttempt;

            if ($currentAttempt > self::MAX_PASSES_PER_FILE) {
                $this->logger->info('PhpUnitNoticesFixStep: file exhausted all model attempts, permanently skipping', [
                    'file'     => $targetFile,
                    'attempts' => $currentAttempt - 1,
                ]);
                file_put_contents($targetFile, $originalContent);
                $skippedFiles[] = $targetFile;
                continue;
            }

            $modelLabel = ModelCatalog::PRO_MODEL;

            $memories = $this->fixMemory->getExamples(self::MEMORY_IDENTIFIER);
            $noticesText = implode("\n", $noticesBefore);

            $this->logger->info('PhpUnitNoticesFixStep: fixing via LLM', [
                'file'      => $targetFile,
                'notices'   => count($noticesBefore),
                'model'     => $modelLabel,
                'attempt'   => $currentAttempt,
                'memories'  => count($memories),
                'iteration' => $i,
            ]);

            $fixed = $this->proposer->propose(
                'PhpUnitNoticesFixStep',
                $contentWithoutAttr,
                fn (): string => $this->codeFixer->fixMockObjects(
                    $relPath,
                    $contentWithoutAttr,
                    $noticesText,
                    $memories,
                    true,
                ),
                ['file' => $targetFile, 'attempt' => $currentAttempt],
            );
            if ($fixed === null) {
                // Restores the attribute too; the next iteration retries until the attempts run out.
                file_put_contents($targetFile, $originalContent);
                continue;
            }

            file_put_contents($targetFile, $fixed);

            $t1 = microtime(true);
            $testResult2 = $this->runComposerCommand(
                $ctx,
                $phpunitScript . ' -- ' . escapeshellarg($relPath) . ' 2>&1',
            );
            $this->logger->info('PhpUnitNoticesFixStep: per-file run (verification)', [
                'file'       => $relPath,
                'duration_s' => round(microtime(true) - $t1, 1),
                'iteration'  => $i,
            ]);

            $noticesAfter = $this->parseNoticesForFile($testResult2->output, $targetFile, $ctx);
            $hasErrors = $this->outputHasErrors($testResult2->output);

            if ($hasErrors || $noticesAfter !== []) {
                $this->logger->warning(
                    'PhpUnitNoticesFixStep: fix did not clear all notices or introduced errors, reverting',
                    [
                        'file'           => $targetFile,
                        'notices_before' => count($noticesBefore),
                        'notices_after'  => count($noticesAfter),
                        'has_errors'     => $hasErrors,
                        'model'          => $modelLabel,
                        'attempt'        => $currentAttempt,
                        'iteration'      => $i,
                    ],
                );
                file_put_contents($targetFile, $originalContent);
                continue;
            }

            $diffResult = $this->shell->run($ctx->workDir, 'git diff -- ' . $relPath);
            if (trim($diffResult->output) !== '') {
                $this->fixMemory->recordFix(self::MEMORY_IDENTIFIER, $diffResult->output);
            }

            // So the file can be retried if the attribute re-appears.
            unset($retryCounts[$targetFile]);

            $this->logger->info('PhpUnitNoticesFixStep: successfully removed attribute', [
                'file'    => $targetFile,
                'model'   => $modelLabel,
                'attempt' => $currentAttempt,
            ]);
        }
    }

    /**
     * Per-file Rector mock-API pre-pass: the same edits the LLM would make, applied
     * deterministically where the situation is unambiguous, verified by phpstan alone against
     * the attribute-less pre-rector bytes.
     *
     * The rules are named individually rather than taken from
     * PHPUnitSetList::PHPUNIT_CODE_QUALITY, whose other ~50 rules rewrite code this step has no
     * business touching — PreferPHPUnitThisCallRector reverses PhpUnitStep::migrateAssertions,
     * FinalizeTestCaseClassRector adds `final`, NarrowUnusedSetUpDefinedPropertyRector inlines
     * setUp() properties, AssertEmptyNullableObjectToAssertInstanceofRector weakens
     * `assertNull()` to `assertNotInstanceOf()` — and the phpstan-only gate passes all of it.
     */
    private function runRectorMockPrePassOnFile(StepContext $ctx, string $relPath, string $preBytes): void
    {
        $absPath = $ctx->workDir . '/' . $relPath;
        $preErrors = $this->getPhpstanJsonErrorsForFile($ctx, $relPath);

        $configBody = <<<'PHP'
use Rector\Config\RectorConfig;

$rules = [
    'Rector\PHPUnit\CodeQuality\Rector\MethodCall\RemoveExpectAnyFromMockRector',
    // createMock → createStub, plus the &MockObject → &Stub type updates that must travel
    // with a converted property or phpstan fails on the mismatch.
    'Rector\PHPUnit\PHPUnit120\Rector\CallLike\CreateStubOverCreateMockArgRector',
    'Rector\PHPUnit\PHPUnit120\Rector\ClassMethod\ExpressionCreateMockToCreateStubRector',
    'Rector\PHPUnit\PHPUnit120\Rector\Class_\PropertyCreateMockToCreateStubRector',
    'Rector\PHPUnit\PHPUnit120\Rector\Property\MockObjectVarToStubRector',
    'Rector\PHPUnit\CodeQuality\Rector\Class_\AddStubIntersectionVarToStubPropertyRector',
    // Delete the mock outright when nothing consumes it.
    'Rector\PHPUnit\CodeQuality\Rector\Class_\RemoveNeverUsedMockPropertyRector',
    'Rector\PHPUnit\CodeQuality\Rector\ClassMethod\RemoveStandaloneCreateMockRector',
    // Give a mock that IS consumed the expects() it lacks.
    'Rector\PHPUnit\CodeQuality\Rector\Expression\DecorateWillReturnMapWithExpectsMockRector',
];

return RectorConfig::configure()
    // The PHPUnit120\* rules only ship with rector 2.x, and naming a missing class aborts the
    // whole run on a 1.x fallback target.
    ->withRules(array_values(array_filter($rules, 'class_exists')))
    ->withImportNames(importShortClasses: false, removeUnusedImports: false);
PHP;

        $result = $this->rector->run($ctx, $configBody, [$relPath]);
        if (!$result->successful) {
            $this->logger->warning('PhpUnitNoticesFixStep: rector mock pre-pass failed', [
                'file'        => $relPath,
                'output_tail' => $this->tailOutput($result->output, 500),
            ]);
            // Leave the attribute-less bytes on disk; the LLM path can still help.
            return;
        }

        $postBytes = (string) file_get_contents($absPath);
        if ($postBytes === $preBytes) {
            return;
        }

        $postErrors = $this->getPhpstanJsonErrorsForFile($ctx, $relPath);
        $preCount = $preErrors === null ? null : count($preErrors);
        $postCount = $postErrors === null ? null : count($postErrors);

        if ($postCount === null || ($preCount !== null && $postCount > $preCount)) {
            file_put_contents($absPath, $preBytes);
            $this->logger->warning('PhpUnitNoticesFixStep: rector raised phpstan errors, reverting', [
                'file'       => $relPath,
                'pre_count'  => $preCount,
                'post_count' => $postCount,
            ]);
            return;
        }

        $this->logger->info('PhpUnitNoticesFixStep: rector mock pre-pass applied', [
            'file'       => $relPath,
            'pre_count'  => $preCount,
            'post_count' => $postCount,
        ]);
    }

    private function tailOutput(string $output, int $maxLen): string
    {
        return strlen($output) <= $maxLen ? $output : '...' . substr($output, -$maxLen);
    }

    /**
     * Project-root-relative path with forward slashes, so it survives the trip into the Linux
     * container and into git from a Windows host.
     */
    private function toRelativePath(string $workDir, string $absolutePath): string
    {
        return str_replace('\\', '/', ltrim(str_replace($workDir, '', $absolutePath), '/\\'));
    }


    /**
     * @return list<string> Absolute paths to test files that have the attribute.
     */
    private function findFilesWithAttribute(StepContext $ctx): array
    {
        $testsDir = $ctx->workDir . '/tests';
        if (!is_dir($testsDir)) {
            return [];
        }

        $files = [];
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($testsDir));
        foreach ($iterator as $file) {
            if (!($file instanceof SplFileInfo) || !$file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }
            $content = (string) file_get_contents($file->getPathname());
            if (str_contains($content, self::ATTRIBUTE_SHORT)) {
                $files[] = $file->getPathname();
            }
        }

        sort($files);
        return $files;
    }

    private function removeAttribute(string $content): string
    {
        $content = (string) preg_replace(
            '/^[ \t]*#\[' . preg_quote(self::ATTRIBUTE_SHORT, '/') . '\]\r?\n/m',
            '',
            $content,
        );

        $content = (string) preg_replace(
            '/^use ' . preg_quote(self::ATTRIBUTE_FQCN, '/') . ';\r?\n/m',
            '',
            $content,
        );

        return $content;
    }


    /**
     * The "No expectations were configured" notices belonging to the given file.
     *
     * @return list<string>
     */
    private function parseNoticesForFile(string $output, string $absoluteFilePath, StepContext $ctx): array
    {
        if (!str_contains($output, 'No expectations were configured for the mock object')) {
            return [];
        }

        $relPath = $this->toRelativePath($ctx->workDir, $absoluteFilePath);
        $notices = [];

        $lines = explode("\n", $output);
        $buffer = [];
        $inNotice = false;

        foreach ($lines as $line) {
            if (str_contains($line, 'No expectations were configured for the mock object')) {
                $inNotice = true;
                $buffer = [trim($line)];
                continue;
            }

            if ($inNotice) {
                $trimmed = trim($line);
                if (preg_match('#[/\\\\][^\s:]+\.php:\d+$#', $trimmed, $m)) {
                    $noticePath = str_replace('\\', '/', $trimmed);
                    if (str_ends_with($noticePath, '/' . str_replace('\\', '/', $relPath))
                        || str_contains($noticePath, str_replace('\\', '/', $relPath))
                    ) {
                        $notices[] = implode(' ', $buffer);
                    }
                    $buffer = [];
                    $inNotice = false;
                } elseif ($trimmed !== '') {
                    $buffer[] = $trimmed;
                }
            }
        }

        return $notices;
    }

    /** True when the phpunit output reports real errors, not just notices. */
    private function outputHasErrors(string $output): bool
    {
        if (preg_match('/Errors:\s*(\d+)/', $output, $m) && (int) $m[1] > 0) {
            return true;
        }
        if (str_contains($output, 'TypeError:') || str_contains($output, 'Fatal error:')) {
            return true;
        }
        return false;
    }

    /**
     * Like {@see outputHasErrors()} but also counts `Failures: N` — a mock-expectation mismatch
     * is a failure, not an error. Notices and deprecations still don't count. ANSI colour is
     * harmless: each summary segment stays contiguous inside one escape pair.
     */
    private function phpunitRunHasFailures(string $output): bool
    {
        foreach (['Failures', 'Errors'] as $kind) {
            if (preg_match('/\b' . $kind . ':\s*(\d+)/', $output, $m) && (int) $m[1] > 0) {
                return true;
            }
        }
        return str_contains($output, 'TypeError:') || str_contains($output, 'Fatal error:');
    }
}
