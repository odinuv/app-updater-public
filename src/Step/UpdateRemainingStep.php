<?php

declare(strict_types=1);

namespace App\Step;

use App\Support\ComposerJson;
use App\Support\ConstraintPolicy;
use App\Support\EphemeralBuildRetry;
use App\Support\ShellRunner;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Final catch-all: bumps the outdated direct dependencies no family step owns to their latest
 * major, in a single batch, validated by the full build. A plain `composer update` only moves
 * packages within their existing constraints, so this is what closes the major-bump gap for the
 * long tail (monolog and friends).
 *
 * Batch rather than per-package by design: one package that can't reach its latest major, or
 * that breaks the build, defers the whole batch's majors — the accepted price of not spending
 * ages on per-package trials. The plain-update fallback still lands patch/minor freshness.
 * Non-fatal throughout: nothing committable ⇒ `NothingToDo`.
 */
final class UpdateRemainingStep extends AbstractStep
{
    /** Package prefixes owned by a dedicated family step — never touched here. */
    private const array OWNED_PREFIXES = [
        'phpstan/',
        'phpunit/',
        'symfony/',
        'doctrine/',
        'keboola/',
        'monolog/monolog',
        'infection/',
        'rector/',
    ];

    public function __construct(
        ShellRunner $shell,
        #[Autowire(service: 'monolog.logger.agent')] LoggerInterface $logger,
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

        $outdated = $this->runComposerCommand($ctx, 'outdated --direct --format=json 2>&1');
        $packages = $this->parseOutdatedDirect($outdated->output);

        $composer = ComposerJson::read($composerPath);
        $targets = $this->resolveTargets($composer, $packages);

        $snapshot = (string) file_get_contents($composerPath);
        $lockPath = $ctx->workDir . '/composer.lock';
        $lockSnapshot = file_exists($lockPath) ? (string) file_get_contents($lockPath) : null;

        if ($targets !== []) {
            $this->applyTargets($composerPath, $targets);
            $names = array_keys($targets);
            $update = $this->runComposerCommand($ctx, $this->updateCommand($ctx, $names));

            if ($update->successful() && $this->buildPasses($ctx)) {
                $changed = $this->shell->getChangedFiles($ctx->workDir);
                if ($changed !== []) {
                    return StepResult::success(
                        sprintf('Upgraded remaining packages to latest major: %s.', implode(', ', $names)),
                        $changed,
                    );
                }
            }

            $this->logger->warning(
                'UpdateRemainingStep: batch major bump did not resolve/validate — falling back to plain update',
                ['packages' => $names],
            );
            file_put_contents($composerPath, $snapshot);
        }

        $plain = $this->runComposerCommand($ctx, 'update --no-interaction 2>&1');
        if ($plain->successful() && $this->buildPasses($ctx)) {
            $changed = $this->shell->getChangedFiles($ctx->workDir);
            if ($changed !== []) {
                return StepResult::success('Refreshed remaining packages within their existing constraints.', $changed);
            }
            return StepResult::nothingToDo('Remaining packages already up to date within their constraints.');
        }

        // Nothing landed — leave the tree clean. Re-resolving here instead would rewrite the
        // lock with whatever moved since, which the runner then sweeps into the next commit.
        file_put_contents($composerPath, $snapshot);
        if ($lockSnapshot !== null) {
            file_put_contents($lockPath, $lockSnapshot);
        } else {
            @unlink($lockPath);
        }
        $this->runComposerCommand($ctx, 'install --no-interaction 2>&1');
        return StepResult::nothingToDo('No remaining-package update could be applied and validated.');
    }

    /**
     * The outdated, non-family packages as {section, constraint} targets: whichever of
     * require / require-dev holds each one, and its latest major.minor as `^X.Y`.
     *
     * @param list<array{name: string, latest: string}> $packages
     * @return array<string, array{section: string, constraint: string}>
     */
    public function resolveTargets(ComposerJson $composer, array $packages): array
    {
        $targets = [];
        foreach ($packages as $pkg) {
            $name = $pkg['name'];
            if ($this->isOwned($name)) {
                continue;
            }
            $constraint = $this->latestMajorConstraint($pkg['latest']);
            if ($constraint === null) {
                continue;
            }
            $section = $composer->getRequirePackage($name) !== null ? 'require'
                : ($composer->getRequireDevPackage($name) !== null ? 'require-dev' : null);
            if ($section === null) {
                continue;
            }
            // `outdated --direct` also lists abandoned packages that are up to date, and minor-only
            // updates: "^X.Y" from those can sit below a patch-pinned floor ("^1.1.6" → "^1.1").
            $current = $section === 'require'
                ? $composer->getRequirePackage($name)
                : $composer->getRequireDevPackage($name);
            if (!ConstraintPolicy::isMonotonic($current, $constraint)) {
                continue;
            }
            $targets[$name] = ['section' => $section, 'constraint' => $constraint];
        }
        return $targets;
    }

    private function isOwned(string $name): bool
    {
        if ($name === 'php' || str_starts_with($name, 'ext-')) {
            return true;
        }
        foreach (self::OWNED_PREFIXES as $prefix) {
            if (str_starts_with($name, $prefix)) {
                return true;
            }
        }
        return false;
    }

    /** `^X.Y` from a concrete latest version, or null when it can't be parsed. */
    public function latestMajorConstraint(string $latest): ?string
    {
        if (preg_match('/^v?(\d+)\.(\d+)/', $latest, $m) !== 1) {
            return null;
        }
        return sprintf('^%d.%d', (int) $m[1], (int) $m[2]);
    }

    /**
     * @param array<string, array{section: string, constraint: string}> $targets
     */
    private function applyTargets(string $composerPath, array $targets): void
    {
        $composer = ComposerJson::read($composerPath);
        foreach ($targets as $name => $t) {
            // enforce:false — the file-based monotonicity check would reject legitimate
            // cross-major jumps the batch is deliberately making.
            if ($t['section'] === 'require') {
                $composer->setRequirePackage($name, $t['constraint']);
            } else {
                $composer->setRequireDevPackage($name, $t['constraint'], enforce: false);
            }
        }
        $composer->write();
    }

    /**
     * A full update for lock-less libraries, which composer won't update partially, else a
     * partial update of the named packages with their dependencies.
     *
     * @param list<string> $names
     */
    private function updateCommand(StepContext $ctx, array $names): string
    {
        if ($ctx->isLibrary) {
            return 'update --no-interaction 2>&1';
        }
        $escaped = implode(' ', array_map('escapeshellarg', $names));
        return sprintf('update %s --with-dependencies --no-interaction 2>&1', $escaped);
    }

    private function buildPasses(StepContext $ctx): bool
    {
        $buildCmd = $ctx->dockerBuildCommand !== '' ? $ctx->dockerBuildCommand : $ctx->buildCommand;
        if ($buildCmd === '') {
            return true;
        }
        $build = $this->ephemeralRetry->run($ctx->workDir, $buildCmd, 'UpdateRemainingStep', $ctx->composerCommand);

        return $build->successful();
    }

    /**
     * `composer outdated --direct --format=json` as a name/latest list, skipping composer's
     * "could not detect root package version" preamble.
     *
     * @return list<array{name: string, latest: string}>
     */
    public function parseOutdatedDirect(string $output): array
    {
        $start = strpos($output, '{');
        if ($start === false) {
            return [];
        }
        $data = json_decode(substr($output, $start), true);
        if (!is_array($data) || !isset($data['installed']) || !is_array($data['installed'])) {
            return [];
        }

        $packages = [];
        foreach ($data['installed'] as $entry) {
            if (!is_array($entry) || !isset($entry['name'], $entry['latest'])) {
                continue;
            }
            if (!is_string($entry['name']) || !is_string($entry['latest'])) {
                continue;
            }
            $packages[] = ['name' => $entry['name'], 'latest' => $entry['latest']];
        }
        return $packages;
    }
}
