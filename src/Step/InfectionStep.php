<?php

declare(strict_types=1);

namespace App\Step;

use App\Support\ComposerJson;
use App\Support\ComposerUpgradeTrial;
use App\Support\EphemeralBuildRetry;
use App\Support\ShellRunner;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Upgrades `infection/infection` to a version compatible with the already-upgraded PHPUnit and
 * PHP, and validates by actually RUNNING it — the only step that does. It runs late, after
 * `php-upgrade`, so both are at their final versions.
 *
 * It needs its own step because no family step owns infection and the `*-tests` steps run only
 * the phpunit script, so an incompatible infection would sail through here and break the repo's
 * real CI, where `composer ci` includes `@infection`.
 *
 * `NothingToDo` when infection isn't a dev dependency, has no composer script, or won't resolve.
 * A failing infection RUN is fatal and the bump is reverted — committing it would just hand the
 * repo a red CI.
 */
final class InfectionStep extends AbstractStep
{
    private const string PACKAGE = 'infection/infection';

    public function __construct(
        ShellRunner $shell,
        #[Autowire(service: 'monolog.logger.agent')] LoggerInterface $logger,
        private readonly ComposerUpgradeTrial $trial,
        private readonly EphemeralBuildRetry $ephemeralRetry,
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
        if (!$composer->hasRequireDevPackage(self::PACKAGE)) {
            return StepResult::nothingToDo('infection/infection is not a dev dependency — nothing to upgrade.');
        }

        $infectionScript = $this->findInfectionScript($composer);
        if ($infectionScript === null) {
            return StepResult::nothingToDo('No infection composer script to run — skipping infection upgrade.');
        }

        $showResult = $this->runComposerCommand($ctx, sprintf('show %s --all 2>&1', self::PACKAGE));
        $latest = $this->parseLatestStableVersion($showResult->output);
        if ($latest === null) {
            return StepResult::nothingToDo(
                "Could not determine the latest infection version — leaving it unchanged.\n\n{$showResult->output}",
            );
        }

        $current = $composer->getRequireDevPackage(self::PACKAGE);
        $candidates = $this->infectionConstraints($latest, $current);
        if ($candidates === []) {
            return StepResult::nothingToDo(
                sprintf('infection already at the latest line (%s); nothing to upgrade.', $latest),
            );
        }

        $snapshot = (string) file_get_contents($composerPath);

        $attempts = array_map(
            fn (string $constraint): array => [
                'label' => self::PACKAGE . ':' . $constraint,
                'apply' => function () use ($composerPath, $constraint): void {
                    $c = ComposerJson::read($composerPath);
                    // enforce:false — the file-based monotonicity check would reject each lower
                    // candidate of our own descending ladder.
                    $c->setRequireDevPackage(self::PACKAGE, $constraint, enforce: false);
                    $c->write();
                },
                'command' => sprintf('update %s --with-dependencies --no-interaction 2>&1', self::PACKAGE),
            ],
            $candidates,
        );

        $trialResult = $this->trial->attempt($ctx, $attempts, 'infection');
        if (!$trialResult->resolved) {
            return StepResult::nothingToDo(
                'infection: no candidate version resolved against the current dependencies — left '
                . 'unchanged (a later run may resolve once other deps catch up).',
            );
        }

        $infectionCmd = $this->buildPhpunitCommand($ctx, $infectionScript);
        $run = $this->ephemeralRetry->run($ctx->workDir, $infectionCmd, 'InfectionStep');

        if (!$run->successful()) {
            // A failing run means red CI — don't commit the bump.
            file_put_contents($composerPath, $snapshot);
            $this->runComposerCommand(
                $ctx,
                sprintf('update %s --with-dependencies --no-interaction 2>&1', self::PACKAGE),
            );
            return StepResult::buildFailed(
                "INFECTION_FAILED: infection did not pass after upgrading to {$trialResult->label}. "
                . "Reverted infection to its previous constraint.\n\n{$run->output}",
            );
        }

        $changedFiles = $this->shell->getChangedFiles($ctx->workDir);
        if ($changedFiles === []) {
            return StepResult::nothingToDo('infection already up to date.');
        }

        return StepResult::success(
            sprintf('infection upgraded (%s) and mutation tests pass.', $trialResult->label),
            $changedFiles,
        );
    }

    /** The `infection` composer script, or any script whose command invokes the binary. */
    private function findInfectionScript(ComposerJson $composer): ?string
    {
        $scripts = $composer->getAllScripts();
        if (isset($scripts['infection'])) {
            return 'infection';
        }
        foreach ($scripts as $name => $value) {
            $body = is_array($value)
                ? implode("\n", array_map(static fn (mixed $v): string => is_string($v) ? $v : '', $value))
                : (is_string($value) ? $value : '');
            if (preg_match('/(^|\s|@)infection\b/', $body) === 1) {
                return (string) $name;
            }
        }
        return null;
    }

    /**
     * Constraints to try, highest first. infection ships on a `0.x` line where every minor is
     * breaking, so `descendingMajorConstraints` would only ever yield the latest — step minors
     * instead, down to current+1. A real 1.x release falls back to the standard major stepping.
     *
     * @return list<string>
     */
    public function infectionConstraints(string $latest, ?string $current): array
    {
        $parts = explode('.', ltrim($latest, 'v'));
        $latestMajor = (int) $parts[0];
        if ($latestMajor > 0) {
            return $this->trial->descendingMajorConstraints($latest, $current);
        }

        $latestMinor = (int) ($parts[1] ?? 0);
        $currentMinor = 0;
        if ($current !== null && preg_match('/0\.(\d+)/', $current, $m) === 1) {
            $currentMinor = (int) $m[1];
        }

        $candidates = [];
        for ($minor = $latestMinor; $minor > $currentMinor; $minor--) {
            $candidates[] = "^0.{$minor}";
        }
        return $candidates;
    }

    private function parseLatestStableVersion(string $output): ?string
    {
        if (preg_match('/^versions\s*:\s*(.+)$/mi', $output, $m) !== 1) {
            return null;
        }
        $stable = [];
        foreach (explode(',', $m[1]) as $v) {
            $v = ltrim(trim($v), '* ');
            if (preg_match('/^\d+\.\d+\.\d+$/', $v) === 1) {
                $stable[] = $v;
            }
        }
        if ($stable === []) {
            return null;
        }
        usort($stable, static fn (string $a, string $b): int => version_compare($a, $b));
        return end($stable);
    }
}
