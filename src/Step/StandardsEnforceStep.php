<?php

declare(strict_types=1);

namespace App\Step;

use App\Support\ComposerJson;
use App\Support\ShellRunner;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Early normalisation: brings the target's tooling config in line with what the rest of the
 * pipeline assumes, before any upgrade work runs.
 *
 * 1. **PHPStan config name.** `phpstan.neon` → `phpstan.neon.dist`, the name every later PHPStan
 *    step treats as canonical — without it a repo shipping only `phpstan.neon` skips the whole
 *    PHPStan half of the pipeline. Composer scripts hardcoding `-c phpstan.neon` are rewritten so
 *    the rename doesn't dangle; a local override alongside an existing `.dist` is left alone.
 *
 * 2. **Deprecated dev tooling.** Drops the abandoned `sempro/phpunit-pretty-print` and any
 *    `printerClass` referencing it. Doing only one of the two would break every phpunit run on
 *    the pre-upgrade PHPUnit the early steps still use.
 */
final class StandardsEnforceStep extends AbstractStep
{
    /** Abandoned dev packages removed (no replacement) during normalisation. */
    private const array DEPRECATED_DEV_PACKAGES = ['sempro/phpunit-pretty-print'];

    public function __construct(
        ShellRunner $shell,
        #[Autowire(service: 'monolog.logger.agent')] LoggerInterface $logger,
    ) {
        parent::__construct($shell, $logger);
    }

    public function run(StepContext $ctx): StepResult
    {
        $changedFiles = [];
        $messages = [];

        $renameResult = $this->renamePhpstanConfig($ctx, $changedFiles, $messages);
        if ($renameResult !== null) {
            return $renameResult;
        }

        $this->removeDeprecatedPackages($ctx, $changedFiles, $messages);

        if ($changedFiles === []) {
            return StepResult::nothingToDo(
                'Standards already enforced (canonical phpstan config, no deprecated dev packages).',
            );
        }

        return StepResult::success(
            implode(' ', $messages),
            array_values(array_unique($changedFiles)),
        );
    }


    /**
     * Renames phpstan.neon → phpstan.neon.dist and updates the composer references, appending to
     * $changedFiles and $messages. Returns BuildFailed only if the rename itself failed.
     *
     * @param list<string> $changedFiles
     * @param list<string> $messages
     */
    private function renamePhpstanConfig(StepContext $ctx, array &$changedFiles, array &$messages): ?StepResult
    {
        $neonPath = $ctx->workDir . '/phpstan.neon';
        $distPath = $ctx->workDir . '/phpstan.neon.dist';

        // If both exist, phpstan.neon is a local override and stays put.
        if (file_exists($distPath) || !file_exists($neonPath)) {
            return null;
        }

        // `git mv` keeps the history; an untracked file falls back to a plain rename.
        $mv = $this->shell->run($ctx->workDir, 'git mv phpstan.neon phpstan.neon.dist');
        if (!$mv->successful() && !rename($neonPath, $distPath)) {
            return StepResult::buildFailed(
                "BUILD_FAILED: could not rename phpstan.neon to phpstan.neon.dist.\n\n{$mv->output}",
            );
        }

        $this->logger->info('StandardsEnforceStep: renamed phpstan.neon to phpstan.neon.dist');
        $changedFiles[] = 'phpstan.neon';
        $changedFiles[] = 'phpstan.neon.dist';
        $messages[] = 'Renamed phpstan.neon to phpstan.neon.dist.';

        if ($this->updateComposerScriptReferences($ctx->workDir)) {
            $changedFiles[] = 'composer.json';
        }

        return null;
    }

    /** Repoints composer scripts at `phpstan.neon.dist`; true when composer.json was rewritten. */
    private function updateComposerScriptReferences(string $workDir): bool
    {
        $composerPath = $workDir . '/composer.json';
        if (!file_exists($composerPath)) {
            return false;
        }

        $composer = ComposerJson::read($composerPath);
        $changed = false;

        foreach ($composer->getAllScripts() as $name => $value) {
            $rewritten = $this->rewriteNeonReference($value);
            if ($rewritten !== $value) {
                $composer->setScript($name, $rewritten);
                $changed = true;
            }
        }

        if (!$changed) {
            return false;
        }

        $composer->write();
        $this->logger->info('StandardsEnforceStep: updated composer phpstan.neon references to phpstan.neon.dist');

        return true;
    }

    /** Rewrites a script value — string or list — skipping an already-suffixed `.dist`. */
    private function rewriteNeonReference(mixed $value): mixed
    {
        if (is_string($value)) {
            return preg_replace('/phpstan\.neon(?!\.dist)/', 'phpstan.neon.dist', $value);
        }

        if (is_array($value)) {
            return array_map(fn (mixed $item): mixed => $this->rewriteNeonReference($item), $value);
        }

        return $value;
    }


    /**
     * Removes the deprecated dev packages and any phpunit.xml `printerClass` referencing them.
     *
     * @param list<string> $changedFiles
     * @param list<string> $messages
     */
    private function removeDeprecatedPackages(StepContext $ctx, array &$changedFiles, array &$messages): void
    {
        $composerPath = $ctx->workDir . '/composer.json';
        if (!file_exists($composerPath)) {
            return;
        }

        $composer = ComposerJson::read($composerPath);
        $removed = [];
        foreach (self::DEPRECATED_DEV_PACKAGES as $package) {
            if ($composer->hasRequireDevPackage($package)) {
                $composer->removeRequireDevPackage($package);
                $removed[] = $package;
            }
        }

        if ($removed === []) {
            return;
        }

        $composer->write();
        $changedFiles[] = 'composer.json';
        $messages[] = 'Removed deprecated dev packages: ' . implode(', ', $removed) . '.';
        $this->logger->info('StandardsEnforceStep: removed deprecated dev packages', ['packages' => $removed]);

        // Or phpunit fails on the missing class while the old PHPUnit is still in use.
        foreach (['phpunit.xml.dist', 'phpunit.xml'] as $name) {
            $path = $ctx->workDir . '/' . $name;
            if (!file_exists($path)) {
                continue;
            }
            $original = (string) file_get_contents($path);
            $stripped = $this->stripPrettyPrinterReference($original);
            if ($stripped !== $original) {
                file_put_contents($path, $stripped);
                $changedFiles[] = $name;
                $this->logger->info('StandardsEnforceStep: stripped pretty-printer reference', ['file' => $name]);
            }
        }
    }

    /** Drops a `printerClass`/`printerFile` naming the sempro printer; leaves others alone. */
    private function stripPrettyPrinterReference(string $xml): string
    {
        return (string) preg_replace(
            '/\s+printer(?:Class|File)\s*=\s*([\'"])[^\'"]*(?:Sempro|PrettyPrint)[^\'"]*\1/i',
            '',
            $xml,
        );
    }
}
