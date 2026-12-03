<?php

declare(strict_types=1);

namespace App\Step;

use App\Support\RectorRunner;
use App\Support\ShellRunner;
use App\Support\StaleBaselinePruner;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Bulk Rector pass over src/ + tests/ with the deterministic rule sets that fix the easy PHPStan
 * errors (type declarations, dead code) before the LLM is ever called. Runs after phpstan-update
 * and after each `<module>-phpstan-regen`, so a baseline exists for the per-file verification.
 *
 * One invocation over the whole directory costs about as much as a single per-file run (~30s vs
 * ~22s), which is why this is a step rather than the per-iteration pre-pass it used to be inside
 * PhpstanFixStep — minutes saved per check block.
 *
 * Verification is the pre/post per-file phpstan error count with a cleared baseline; pre comes
 * from `git checkout HEAD -- <file>`, safe because nothing is committed before the gate runs.
 * The baseline is regenerated at the end so the phpstan-fix steps start from a clean one.
 */
final class RectorFixStep extends AbstractStep
{
    public function __construct(
        ShellRunner $shell,
        #[Autowire(service: 'monolog.logger.agent')] LoggerInterface $logger,
        private readonly RectorRunner $rector,
    ) {
        parent::__construct($shell, $logger);
    }

    public function run(StepContext $ctx): StepResult
    {
        $distNeonPath = $ctx->workDir . '/phpstan.neon.dist';
        if (!file_exists($distNeonPath)) {
            return StepResult::prerequisiteFailed('phpstan.neon.dist not found — required for baseline regen.');
        }

        if (!$this->rector->ensureInstalled($ctx)) {
            return StepResult::prerequisiteFailed('rector/rector could not be installed in the target repo.');
        }

        $paths = [];
        foreach (['src', 'tests'] as $dir) {
            if (is_dir($ctx->workDir . '/' . $dir)) {
                $paths[] = $dir;
            }
        }
        if ($paths === []) {
            return StepResult::nothingToDo('No src/ or tests/ directory found.');
        }

        $configBody = <<<'PHP'
use Rector\Config\RectorConfig;
use Rector\Set\ValueObject\SetList;

return RectorConfig::configure()
    ->withSets([
        SetList::TYPE_DECLARATION,
        SetList::DEAD_CODE,
    ])
    // Treats `$x = [...$generator];` as dead, but the spread is what runs the generator: it
    // deleted the line that made tests throw their expected exception.
    // The gate below is PHPStan-only, so a dropped side effect passes it.
    ->withSkip(['Rector\DeadCode\Rector\Assign\RemoveUnusedVariableAssignRector'])
    ->withImportNames(importShortClasses: false, removeUnusedImports: false);
PHP;

        $result = $this->rector->run($ctx, $configBody, $paths);
        if (!$result->successful) {
            return StepResult::buildFailed(
                "RECTOR_FAILED: rector process exited non-zero.\n\n"
                . $this->tailOutput($result->output, 2000),
            );
        }

        $changedPhpFiles = $this->collectChangedPhpFiles($ctx, $result->changedFiles);

        if ($changedPhpFiles === []) {
            return StepResult::nothingToDo('Rector found nothing to change in src/ + tests/.');
        }

        $reverted = $this->verifyChangedFilesWithPhpstan($ctx, $changedPhpFiles);

        $survivors = $this->shell->getChangedFiles($ctx->workDir);
        $phpSurvivors = array_values(array_filter(
            $survivors,
            static fn (string $f): bool => str_ends_with($f, '.php')
                && (str_starts_with($f, 'src/') || str_starts_with($f, 'tests/')),
        ));

        $this->logger->info('RectorFixStep: pass complete', [
            'paths'              => $paths,
            'rector_changed'     => count($changedPhpFiles),
            'reverted'           => $reverted,
            'surviving_changes'  => count($phpSurvivors),
        ]);

        if ($phpSurvivors === []) {
            return StepResult::nothingToDo(
                sprintf(
                    'Rector touched %d file(s); phpstan verification reverted all of them.',
                    count($changedPhpFiles),
                ),
            );
        }

        // So phpstan-tests-fix / phpstan-source-fix don't iterate entries Rector just resolved.
        $this->regenerateBaseline($ctx, $distNeonPath);

        // Recomputed after the regen so the baseline and neon changes are included.
        $changedFiles = $this->shell->getChangedFiles($ctx->workDir);

        $fileList = implode("\n", array_map(static fn (string $f): string => "  {$f}", $phpSurvivors));
        $note = sprintf(
            "Rector pass complete.\nFiles changed (after phpstan verification):\n%s\n"
            . "Reverted by guard: %d\nBaseline regenerated.",
            $fileList,
            $reverted,
        );

        return StepResult::success($note, $changedFiles);
    }

    /**
     * The relative PHP paths to verify — Rector's own `changed_files` when it emitted any
     * (cheaper than scanning git), else git, since the JSON shape varies across releases.
     *
     * @param list<string> $rectorReported Files Rector itself reported as changed
     * @return list<string>
     */
    private function collectChangedPhpFiles(StepContext $ctx, array $rectorReported): array
    {
        $normalize = function (string $f) use ($ctx): ?string {
            $f = $this->containerPathToRelative($ctx, $f);
            return ($f !== '' && str_ends_with($f, '.php')
                && (str_starts_with($f, 'src/') || str_starts_with($f, 'tests/')))
                ? $f
                : null;
        };

        $out = [];
        foreach ($rectorReported as $f) {
            $n = $normalize($f);
            if ($n !== null) {
                $out[$n] = true;
            }
        }
        if ($out !== []) {
            return array_keys($out);
        }

        foreach ($this->shell->getChangedFiles($ctx->workDir) as $f) {
            $n = $normalize($f);
            if ($n !== null) {
                $out[$n] = true;
            }
        }
        return array_keys($out);
    }

    private function regenerateBaseline(StepContext $ctx, string $distNeonPath): void
    {
        $this->logger->info('RectorFixStep: regenerating baseline');
        $this->shell->run(
            $ctx->workDir,
            StaleBaselinePruner::regenerateCommand($ctx->composerCommand),
        );

        // PHPStan writes no baseline when there are zero errors, and a dangling include breaks
        // every later phpstan run.
        $this->syncBaselineInclude($ctx, $distNeonPath);
    }

    private function tailOutput(string $output, int $maxLen): string
    {
        return strlen($output) <= $maxLen ? $output : '...' . substr($output, -$maxLen);
    }
}
