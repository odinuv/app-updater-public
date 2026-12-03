<?php

declare(strict_types=1);

namespace App\Step;

use App\Agent\CodeFixerAgent;
use App\Support\ComposerJson;
use App\Support\FixMemory;
use App\Support\FixProposer;
use App\Support\ModelCatalog;
use App\Support\ShellRunner;
use App\Support\SymfonyVersionLine;
use App\Support\TargetVersions;
use Psr\Log\LoggerInterface;
use SebastianBergmann\Diff\Differ;
use SebastianBergmann\Diff\Output\UnifiedDiffOutputBuilder;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

final class CodingStandardStep extends AbstractStep
{
    private const int MAX_FIX_ITERATIONS = 10;

    /** Single memory key — all phpcs fix examples share one bucket. */
    private const string MEMORY_IDENTIFIER = 'phpcs';

    /**
     * phpcs fits its report to this width, cutting a long `FILE:` path to `...ests/Foo/BarTest.php`,
     * which then names no file on disk. Wide enough that no real path is.
     */
    private const string PHPCS = 'phpcs -- --report-width=1000 2>&1';

    public function __construct(
        ShellRunner $shell,
        #[Autowire(service: 'monolog.logger.agent')] LoggerInterface $logger,
        private readonly CodeFixerAgent $codeFixer,
        #[Autowire(service: 'app.fix_memory.phpcs')] private readonly FixMemory $fixMemory,
        private readonly TargetVersions $targetVersions,
        private readonly FixProposer $proposer,
    ) {
        parent::__construct($shell, $logger);
    }

    public function run(StepContext $ctx): StepResult
    {
        $composerPath = $ctx->workDir . '/composer.json';

        if (!file_exists($composerPath)) {
            return StepResult::prerequisiteFailed('composer.json not found in WORK_DIR.');
        }

        $composer = ComposerJson::read($composerPath);

        $codingStandardPackage = $this->targetVersions->codingStandardPackage();
        $targetConstraint      = $this->targetVersions->codingStandardConstraint();
        $targetScripts         = $this->targetVersions->codingStandardScripts();
        $targetPhpcsScript     = $targetScripts['phpcs'];
        $targetPhpcbfScript    = $targetScripts['phpcbf'];

        $currentConstraint = $composer->getRequireDevPackage($codingStandardPackage);

        if ($currentConstraint !== $targetConstraint) {
            $result = $this->runComposerCommand(
                $ctx,
                sprintf(
                    'require --dev --no-interaction %s 2>&1',
                    escapeshellarg("{$codingStandardPackage}:{$targetConstraint}"),
                ),
            );
            if (!$result->successful()) {
                return StepResult::buildFailed(
                    "COMPOSER_UPDATE_FAILED: composer require keboola/coding-standard failed.\n\n{$result->output}",
                );
            }
            $composer = ComposerJson::read($composerPath);
        }

        $pluginKey = 'dealerdirect/phpcodesniffer-composer-installer';
        $addedPlugin = false;

        if ($composer->getAllowPlugin($pluginKey) === null) {
            $composer->setAllowPlugin($pluginKey, true);
            $addedPlugin = true;
        }

        $scriptChanged = false;

        if ($composer->getScript('phpcs') !== $targetPhpcsScript) {
            $composer->setScript('phpcs', $targetPhpcsScript);
            $scriptChanged = true;
        }

        if ($composer->getScript('phpcbf') !== $targetPhpcbfScript) {
            $composer->setScript('phpcbf', $targetPhpcbfScript);
            $scriptChanged = true;
        }

        if ($addedPlugin || $scriptChanged) {
            $composer->write();

            if ($addedPlugin) {
                $result = $this->runComposerCommand($ctx, 'install --no-interaction 2>&1');
                if (!$result->successful()) {
                    return StepResult::buildFailed(
                        "COMPOSER_UPDATE_FAILED: composer install failed after allow-plugins update.\n\n"
                        . $result->output,
                    );
                }
            }
        }

        return $this->runPhpcsLoop($ctx);
    }

    private function runPhpcsLoop(StepContext $ctx): StepResult
    {
        // Always, even when nothing about the standard changed: the check-block reruns follow a
        // module step's edits, and their mechanical fallout (unsorted `use` lines from Rector's
        // attribute migration) is phpcbf's job, not one LLM call per file.
        $result = $this->runComposerCommand($ctx, 'phpcbf 2>&1');
        if (self::phpcbfFailed($result->exitCode, $this->phpcsMajor($ctx))) {
            return StepResult::buildFailed(
                "PHPCBF_FAILED: phpcbf exited with unexpected code {$result->exitCode}.\n\n{$result->output}",
            );
        }

        for ($i = 1; $i <= self::MAX_FIX_ITERATIONS; $i++) {
            $phpcsResult = $this->runComposerCommand($ctx, self::PHPCS);

            if ($phpcsResult->successful()) {
                break;
            }

            $this->logger->info('CodingStandardStep: phpcs violations found', ['iteration' => $i]);

            $byFile = $this->parsePhpcsOutputByFile($ctx, $phpcsResult->output);
            if ($byFile === []) {
                // Failed, but nothing parseable to fix — treat as clean enough.
                break;
            }

            $memories = $this->fixMemory->getExamples(self::MEMORY_IDENTIFIER);

            foreach ($byFile as $relativePath => $entry) {
                $absolutePath = $ctx->workDir . '/' . $relativePath;
                if (!file_exists($absolutePath)) {
                    $this->logger->warning('CodingStandardStep: file not found for fixing', ['path' => $absolutePath]);
                    continue;
                }

                $fileContent = (string) file_get_contents($absolutePath);

                $fixed = $this->tryPhpcsFix(
                    $relativePath,
                    $fileContent,
                    $entry['violations'],
                    $entry['lines'],
                    $memories,
                    useExpensive: false,
                );
                if ($fixed === null) {
                    $fixed = $this->tryPhpcsFix(
                        $relativePath,
                        $fileContent,
                        $entry['violations'],
                        $entry['lines'],
                        $memories,
                        useExpensive: true,
                    );
                }

                if ($fixed !== null) {
                    file_put_contents($absolutePath, $fixed);
                    // Before phpcbf runs, so memory captures only the LLM's own changes.
                    $diffResult = $this->shell->run($ctx->workDir, 'git diff -- ' . $relativePath);
                    if (trim($diffResult->output) !== '') {
                        $this->fixMemory->recordFix(self::MEMORY_IDENTIFIER, $diffResult->output);
                    }
                }
            }

            $phpcbfResult = $this->runComposerCommand($ctx, 'phpcbf 2>&1');
            if (self::phpcbfFailed($phpcbfResult->exitCode, $this->phpcsMajor($ctx))) {
                return StepResult::buildFailed(
                    "PHPCBF_FAILED: phpcbf exited with unexpected code {$phpcbfResult->exitCode}.\n\n"
                    . $phpcbfResult->output,
                );
            }

            if ($i === self::MAX_FIX_ITERATIONS) {
                // Re-check after the last pass before declaring failure.
                $finalCheck = $this->runComposerCommand($ctx, self::PHPCS);
                if (!$finalCheck->successful()) {
                    return StepResult::buildFailed(
                        "BUILD_FAILED: phpcs still reports errors after {$i} fix iterations.\n\n{$finalCheck->output}",
                    );
                }
                break;
            }
        }

        $changedFiles = $this->shell->getChangedFiles($ctx->workDir);

        if ($changedFiles === []) {
            return StepResult::nothingToDo('Coding standard already up to date. No changes required.');
        }

        $fileList = implode("\n", array_map(fn ($f) => "  {$f}", $changedFiles));

        return StepResult::success(
            "Upgrade Keboola Coding Standard complete.\nFiles changed:\n{$fileList}\ncomposer phpcs: OK",
            $changedFiles,
        );
    }

    /**
     * One phpcs LLM fix on one file — corrected content, or null unless it is valid PHP,
     * different from the original, and scope-preserved.
     *
     * @param list<int>                                                  $violationLines
     * @param list<array{diff_hunk: string, recorded_at: string}>        $memories
     */
    private function tryPhpcsFix(
        string $relativePath,
        string $fileContent,
        string $violations,
        array $violationLines,
        array $memories,
        bool $useExpensive,
    ): ?string {
        $modelLabel = ModelCatalog::modelName($useExpensive);
        $fixed = $this->proposer->propose(
            'CodingStandardStep',
            $fileContent,
            fn (): string => $this->codeFixer->fixPhpcsViolations(
                $relativePath,
                $fileContent,
                $violations,
                $memories,
                $useExpensive,
            ),
            ['path' => $relativePath, 'model' => $modelLabel],
        );
        if ($fixed === null) {
            return null;
        }

        if (!$this->isOuterContentPreserved($fileContent, $fixed, $violationLines, $relativePath, $modelLabel)) {
            return null;
        }

        return $fixed;
    }

    /**
     * Checks that the LLM only modified lines near the reported phpcs violations, by walking a
     * sebastian/diff LCS between OLD and NEW. A REMOVED line rejects when it lies outside every
     * violation region (±$margin), an ADDED line when its insertion point does. Wrapping one long
     * line produces several new lines, but they all land next to the line they replace, so only an
     * addition elsewhere rejects. Permissive when no violation lines are known.
     *
     * A rejection logs the first five out-of-bounds removals with their distance to the nearest
     * violation, so the diagnostic says what the LLM touched rather than just "something outside".
     *
     * @param list<int> $violationLines  1-based line numbers from phpcs output
     */
    private function isOuterContentPreserved(
        string $oldContent,
        string $newContent,
        array $violationLines,
        string $relativePath = '',
        string $modelLabel = '',
        int $margin = 5,
    ): bool {
        if ($violationLines === []) {
            return true;
        }

        $oldLines = preg_split('/\R/', $oldContent) ?: [];
        $newLines = preg_split('/\R/', $newContent) ?: [];

        // preg_split leaves a trailing empty element for content ending in a newline, which the
        // diff would report as a REMOVED outer line if the LLM changed that behaviour. Trim one
        // from each side: phpcs would flag a missing trailing newline on its next run anyway.
        if ($oldLines !== [] && end($oldLines) === '') {
            array_pop($oldLines);
        }
        if ($newLines !== [] && end($newLines) === '') {
            array_pop($newLines);
        }

        $differ = new Differ(new UnifiedDiffOutputBuilder(''));
        $diff = $differ->diffToArray($oldLines, $newLines);

        $oldLineNum = 0;
        $outOfBounds = [];
        // sebastian/diff 7.0.1 declares the return as a bare `array`; entries are [line, status].
        // @phpstan-ignore offsetAccess.nonArray
        foreach ($diff as [$line, $status]) {
            if ($status === Differ::OLD) {
                $oldLineNum++;
                continue;
            }
            if ($status === Differ::REMOVED) {
                $oldLineNum++;
                $nearest = self::distanceToViolation($oldLineNum, $oldLineNum, $violationLines);
                if ($nearest > $margin) {
                    $outOfBounds[] = ['old_line' => $oldLineNum, 'distance' => $nearest];
                }
            } elseif ($status === Differ::ADDED) {
                // Inserted between old lines $oldLineNum and $oldLineNum + 1.
                $nearest = self::distanceToViolation($oldLineNum, $oldLineNum + 1, $violationLines);
                if ($nearest > $margin) {
                    $outOfBounds[] = ['added_after_old_line' => $oldLineNum, 'distance' => $nearest];
                }
            }
            // The two line-end warnings neither advance the old-line cursor nor count as scope breaks.
        }

        if ($outOfBounds === []) {
            return true;
        }

        $this->logger->warning('CodingStandardStep: fixer mutated lines outside reported violation regions', [
            'path'                     => $relativePath,
            'model'                    => $modelLabel,
            'violation_lines'          => $violationLines,
            'margin'                   => $margin,
            'out_of_bounds_total'      => count($outOfBounds),
            'out_of_bounds_first_five' => array_slice($outOfBounds, 0, 5),
        ]);
        return false;
    }

    /**
     * Lines between the old-line span [$from, $to] and the nearest violation; 0 inside it.
     *
     * @param list<int> $violationLines
     */
    private static function distanceToViolation(int $from, int $to, array $violationLines): int
    {
        $nearest = PHP_INT_MAX;
        foreach ($violationLines as $vl) {
            $d = $vl < $from ? $from - $vl : max(0, $vl - $to);
            $nearest = min($nearest, $d);
        }

        return $nearest;
    }

    /**
     * Whether phpcbf broke rather than reporting what it left. phpcs 3 exits 1 when it fixed
     * something, 2 when a fix failed and 3 on an error. phpcs 4 exits a bitmask: 1 and 2 say
     * fixable / non-fixable issues remain, which is this loop's work
     */
    public static function phpcbfFailed(int $exitCode, int $phpcsMajor): bool
    {
        return $phpcsMajor >= 4
            ? ($exitCode & 4) !== 0 || $exitCode >= 16
            : $exitCode >= 2;
    }

    /** phpcs's major version from composer.lock; 3, the stricter reading, when it can't tell. */
    private function phpcsMajor(StepContext $ctx): int
    {
        $lock = (string) @file_get_contents($ctx->workDir . '/composer.lock');
        $version = SymfonyVersionLine::lockedVersions($lock)['squizlabs/php_codesniffer'] ?? '3';

        return max(3, (int) ltrim($version, 'v'));
    }

    /**
     * phpcs violations grouped by relative file path.
     *
     * @return array<string, array{violations: string, lines: list<int>}>
     */
    private function parsePhpcsOutputByFile(StepContext $ctx, string $output): array
    {
        $result = [];
        $blocks = preg_split('/^FILE:\s+/m', $output);
        if ($blocks === false || count($blocks) <= 1) {
            return $result;
        }

        // The preamble before the first FILE:.
        array_shift($blocks);

        foreach ($blocks as $block) {
            $lines = explode("\n", $block, 2);
            $filePath = trim($lines[0]);
            $violations = $lines[1] ?? '';

            $filePath = $this->containerPathToRelative($ctx, $filePath);

            // Rows like " 2037 | ERROR | …". Continuation rows carry no leading number, so
            // this captures exactly one entry per distinct violation.
            preg_match_all('/^\s*(\d+)\s*\|\s*(?:ERROR|WARNING)/m', $violations, $matches);
            $violationLines = array_values(array_unique(array_map('intval', $matches[1])));

            $result[$filePath] = [
                'violations' => "FILE: {$filePath}\n{$violations}",
                'lines'      => $violationLines,
            ];
        }

        return $result;
    }
}
