<?php

declare(strict_types=1);

namespace App\Step;

use App\Support\ComposerJson;
use RuntimeException;

/**
 * Removes the rector packages RectorRunner lazily installed, so upgraded repos don't ship a dev
 * dependency they never asked for. Runs right before final-tests, and only removes what was
 * absent from the committed composer.json at pipeline start. An indeterminate start state leaves
 * rector in place: an extra dev dep is recoverable, a deleted legitimate one is not.
 */
final class RectorCleanupStep extends AbstractStep
{
    private const array RECTOR_PACKAGES = ['rector/rector', 'rector/rector-phpunit'];

    public function run(StepContext $ctx): StepResult
    {
        $composerPath = $ctx->workDir . '/composer.json';
        if (!file_exists($composerPath)) {
            return StepResult::prerequisiteFailed('composer.json not found in WORK_DIR.');
        }

        $composer = ComposerJson::read($composerPath);
        $present = array_values(array_filter(
            self::RECTOR_PACKAGES,
            fn (string $p): bool => $composer->hasRequireDevPackage($p),
        ));

        if ($present === []) {
            return StepResult::nothingToDo('No rector packages in require-dev.');
        }

        if ($ctx->pipelineStartCommit === '') {
            return StepResult::nothingToDo('Pipeline start commit unknown — leaving rector in place.');
        }

        $show = $this->shell->run(
            $ctx->workDir,
            sprintf('git show %s', escapeshellarg($ctx->pipelineStartCommit . ':./composer.json')),
        );
        if (!$show->successful()) {
            return StepResult::nothingToDo(
                'Cannot read composer.json at pipeline start commit — leaving rector in place.',
            );
        }

        try {
            $original = ComposerJson::fromString($show->output);
        } catch (RuntimeException) {
            return StepResult::nothingToDo(
                'composer.json at pipeline start commit is unparseable — leaving rector in place.',
            );
        }

        if ($original->hasRequireDevPackage('rector/rector')) {
            return StepResult::nothingToDo('rector/rector was already a dependency before the pipeline ran.');
        }

        $removeArgs = implode(' ', array_map('escapeshellarg', $present));
        $remove = $this->runComposerCommand($ctx, sprintf('remove --dev --no-interaction %s 2>&1', $removeArgs));

        if (!$remove->successful()) {
            // Non-fatal: shipping an extra dev dep is a cosmetic issue, not a broken build.
            $this->logger->warning('RectorCleanupStep: composer remove failed — leaving rector in place', [
                'packages' => $present,
                'output'   => $remove->output,
            ]);
            return StepResult::nothingToDo('composer remove for rector failed — leaving it in place.');
        }

        $changedFiles = $this->shell->getChangedFiles($ctx->workDir);
        if ($changedFiles === []) {
            return StepResult::nothingToDo('composer remove succeeded but changed no files.');
        }

        return StepResult::success(
            sprintf(
                "Removed pipeline-installed rector packages.\nPackages removed: %s\nFiles changed:\n%s",
                implode(', ', $present),
                implode("\n", array_map(fn (string $f): string => "  {$f}", $changedFiles)),
            ),
            $changedFiles,
        );
    }
}
