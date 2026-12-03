<?php

declare(strict_types=1);

namespace App\Step;

use App\Support\ComposerJson;
use App\Support\NeonFile;
use App\Support\ShellRunner;
use App\Support\StaleBaselinePruner;
use App\Support\StaleInlineIgnores;
use App\Support\TargetVersions;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

final class PhpstanStep extends AbstractStep
{
    /**
     * Parameters PHPStan 2.0 removed — left in a repo's neon the upgraded analyser aborts with
     * "Unexpected item 'parameters › …'" before it runs. Each is now an always-on check
     * (`missingType.iterableValue` / `missingType.generics`) that the baseline captures.
     *
     * @var list<string>
     */
    private const array REMOVED_IN_PHPSTAN_2 = [
        'checkMissingIterableValueType',
        'checkGenericClassInNonGenericObjectType',
    ];

    public function __construct(
        ShellRunner $shell,
        #[Autowire(service: 'monolog.logger.agent')] LoggerInterface $logger,
        private readonly TargetVersions $targetVersions,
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

        if (!$composer->hasRequireDevPackage('phpstan/phpstan')) {
            return StepResult::prerequisiteFailed(
                'phpstan/phpstan not found in require-dev. This step only upgrades existing PHPStan installations.',
            );
        }

        $targetMap             = $this->targetVersions->phpstanPackages();
        $alwaysRequired        = $this->targetVersions->phpstanAlwaysRequired();
        $skeletonPhpstanScript = $this->resolvePhpstanScript($ctx);

        $allDepKeys = $composer->getAllDependencyKeys();
        $requiredExtensions = $alwaysRequired;

        if ($this->hasDoctrineDependency($allDepKeys)) {
            $requiredExtensions[] = 'phpstan/phpstan-doctrine';
        }

        // An extension we'd have to ADD needs a configured constraint; one already in
        // require-dev but absent from the target list is left alone.
        foreach ($requiredExtensions as $ext) {
            if (!$composer->hasRequireDevPackage($ext) && !isset($targetMap[$ext])) {
                return StepResult::prerequisiteFailed(sprintf(
                    '%s is required but no target constraint is configured in config/targets/php.yaml.',
                    $ext,
                ));
            }
        }

        $composerModified = false;

        foreach ($targetMap as $package => $targetVersion) {
            if ($composer->hasRequireDevPackage($package)) {
                if ($composer->getRequireDevPackage($package) !== $targetVersion) {
                    $composer->setRequireDevPackage($package, $targetVersion);
                    $composerModified = true;
                }
            }
        }

        foreach ($requiredExtensions as $ext) {
            if (!$composer->hasRequireDevPackage($ext)) {
                if (!isset($targetMap[$ext])) {
                    return StepResult::prerequisiteFailed(sprintf(
                        '%s is required but no target constraint is configured in config/targets/php.yaml.',
                        $ext,
                    ));
                }
                $composer->setRequireDevPackage($ext, $targetMap[$ext]);
                $composerModified = true;
            }
        }

        if ($composer->getScript('phpstan') !== $skeletonPhpstanScript) {
            $composer->setScript('phpstan', $skeletonPhpstanScript);
            $composerModified = true;
        }

        if ($composerModified) {
            $composer->write();
        }

        $neonResult = $this->syncNeonConfig($ctx);
        if ($neonResult !== null) {
            return $neonResult;
        }

        // Across ALL neon files: a repo using `-c phpstan-${APP_ENV}.neon` keeps these params
        // in the per-env file, which syncNeonConfig doesn't touch.
        $this->migratePhpstanSymfonyKeys($ctx);

        $phpstanPackages = $this->getAllPhpstanPackagesInRequireDev(ComposerJson::read($composerPath));
        $updateResult = $this->runComposerCommand($ctx, $this->buildPhpstanUpdateCommand($ctx, $phpstanPackages));

        if (!$updateResult->successful()) {
            return StepResult::buildFailed(
                "COMPOSER_UPDATE_FAILED: composer update for PHPStan packages failed.\n\n{$updateResult->output}",
            );
        }

        $phpstanCmd = sprintf('%s phpstan 2>&1', $ctx->composerCommand);
        $phpstanResult = $this->shell->run($ctx->workDir, $phpstanCmd);

        if ($phpstanResult->successful()) {
            return $this->buildSuccessResult($ctx, 'OK (clean)');
        }

        // Non-ignorable, so the baseline below can't absorb them and nothing later would fix them.
        if (StaleInlineIgnores::reported($phpstanResult->output)) {
            $this->removeStaleInlineIgnores($ctx);
        }
        if (str_contains($phpstanResult->output, 'class.duplicate')) {
            $this->removeStubsDuplicatedByExtensions($ctx, $phpstanResult->output);
        }

        $baselineResult = $this->shell->run(
            $ctx->workDir,
            StaleBaselinePruner::regenerateCommand($ctx->composerCommand),
        );

        if (!$baselineResult->successful()) {
            return StepResult::buildFailed(
                "BUILD_FAILED: Failed to generate PHPStan baseline.\n\n{$baselineResult->output}",
            );
        }

        // An empty baseline (every baselined error fixed) is removed together with its include.
        $this->syncBaselineInclude($ctx, $ctx->workDir . '/phpstan.neon.dist');
        $generated = file_exists($ctx->workDir . '/phpstan-baseline.neon');

        return $this->buildSuccessResult(
            $ctx,
            $generated ? 'OK (baseline generated)' : 'OK (baseline no longer needed)',
        );
    }

    /**
     * Composer refuses a partial `update <pkg>` without a lock file, so a lock-less library
     * (`config.lock: false`) gets a full update — the same convention
     * {@see \App\Support\ComposerUpgradeTrial} uses. Applications keep the narrow partial
     * update so unrelated deps don't churn.
     *
     * @param list<string> $phpstanPackages
     */
    public function buildPhpstanUpdateCommand(StepContext $ctx, array $phpstanPackages): string
    {
        if ($ctx->isLibrary) {
            return 'update --no-interaction 2>&1';
        }
        return sprintf(
            'update %s --with-dependencies 2>&1',
            implode(' ', array_map('escapeshellarg', $phpstanPackages)),
        );
    }

    /**
     * Repos shipping per-environment configs (phpstan-dev.neon / phpstan-prod.neon, the
     * application convention) get the `-c phpstan-${APP_ENV}.neon` script; the rest get the
     * plain auto-discovering one, since the env-specific form would fail with "configuration
     * file does not exist".
     */
    public function resolvePhpstanScript(StepContext $ctx): string
    {
        return $this->hasEnvNeonConfigs($ctx->workDir)
            ? $this->targetVersions->phpstanScript()
            : $this->targetVersions->phpstanScriptNoEnv();
    }

    private function hasEnvNeonConfigs(string $workDir): bool
    {
        foreach ((array) glob($workDir . '/phpstan-*.neon') as $file) {
            // phpstan-baseline.neon is a generated artifact, not a per-environment config.
            if (is_string($file) && basename($file) !== 'phpstan-baseline.neon') {
                return true;
            }
        }
        return false;
    }


    /**
     * Merges the skeleton into the target's phpstan.neon.dist, which is a
     * hard prerequisite ({@see StandardsEnforceStep} normalises a `phpstan.neon` into one). The
     * skeleton itself is optional — a run without `--skeleton-path` proceeds on the repo's own
     * config, rather than no-opping the whole PHPStan half of the pipeline.
     *
     * Returns a `PrerequisiteFailed` StepResult to halt the step, or null to proceed.
     */
    public function syncNeonConfig(StepContext $ctx): ?StepResult
    {
        $neonPath = $ctx->workDir . '/phpstan.neon.dist';
        if (!file_exists($neonPath)) {
            return StepResult::prerequisiteFailed(
                'phpstan.neon.dist not found — this step requires it as the canonical phpstan config.',
            );
        }

        $neon = NeonFile::read($neonPath);

        // Drop parameters PHPStan removed in 2.0 so the upgraded analyser can load the config.
        $changed = $neon->removeParameters(self::REMOVED_IN_PHPSTAN_2);
        if ($changed) {
            $this->logger->info('PhpstanStep: removed PHPStan-2.0-removed parameters from phpstan.neon.dist', [
                'parameters' => self::REMOVED_IN_PHPSTAN_2,
            ]);
        }

        $skeletonNeonPath = $ctx->skeletonPath . '/phpstan.neon.dist';
        if ($ctx->skeletonPath !== '' && file_exists($skeletonNeonPath)) {
            $neon->mergeFromSkeleton(NeonFile::read($skeletonNeonPath));
            $changed = true;
        } else {
            $this->logger->info(
                'PhpstanStep: no skeleton phpstan.neon.dist — using the repo config as-is (skipping skeleton merge).',
            );
        }

        // Path- and message-specific ignores belong in the baseline, which the regen after this
        // step's phpstan run writes; with a skeleton the merge above already did this.
        if ($neon->removeSpecificIgnores()) {
            $changed = true;
            $this->logger->info('PhpstanStep: moved specific ignoreErrors out of phpstan.neon.dist into the baseline');
        }

        if ($neon->removeMissingExcludePaths($ctx->workDir)) {
            $changed = true;
            $this->logger->info('PhpstanStep: dropped missing excludePaths entries from phpstan.neon.dist');
        }

        // Requiring an extension isn't enough — without an `includes` entry (or the extension
        // installer, which the pipeline doesn't add) the analyser never loads it.
        foreach ($this->phpstanExtensionIncludePaths($ctx) as $include) {
            if ($neon->addInclude($include)) {
                $changed = true;
                $this->logger->info('PhpstanStep: enabled phpstan extension via include', ['include' => $include]);
            }
        }

        if ($changed) {
            $neon->write($neonPath);
        }

        $this->cleanEnvConfigs($ctx->workDir);

        return null;
    }

    /**
     * The same specific-ignore and dead-exclude rules for the per-env `phpstan-*.neon` files,
     * which the analyser loads in place of the dist one. Rewritten only when an entry actually
     * went, since the NEON round-trip drops comments.
     */
    private function cleanEnvConfigs(string $workDir): void
    {
        foreach ($this->phpstanConfigFiles($workDir) as $path) {
            if (basename($path) === 'phpstan.neon.dist') {
                continue;
            }
            $neon = NeonFile::read($path);
            $movedIgnores = $neon->removeSpecificIgnores();
            $droppedExcludes = $neon->removeMissingExcludePaths(dirname($path));
            if (!$movedIgnores && !$droppedExcludes) {
                continue;
            }
            $neon->write($path);
            if ($movedIgnores) {
                $this->logger->info('PhpstanStep: moved specific ignoreErrors into the baseline', [
                    'file' => basename($path),
                ]);
            }
            if ($droppedExcludes) {
                $this->logger->info('PhpstanStep: dropped excludePaths entries that no longer exist', [
                    'file' => basename($path),
                ]);
            }
        }
    }

    /**
     * `includes` paths enabling the `phpstan/phpstan-*` siblings in require-dev — not the core
     * `phpstan/phpstan`, which ships no extension.neon.
     *
     * @return list<string>
     */
    private function phpstanExtensionIncludePaths(StepContext $ctx): array
    {
        $composerPath = $ctx->workDir . '/composer.json';
        if (!file_exists($composerPath)) {
            return [];
        }

        $paths = [];
        foreach (array_keys(ComposerJson::read($composerPath)->getRequireDev()) as $pkg) {
            $pkg = (string) $pkg;
            if (!str_starts_with($pkg, 'phpstan/') || $pkg === 'phpstan/phpstan') {
                continue;
            }
            $short = substr($pkg, (int) strrpos($pkg, '/') + 1);
            if (!str_starts_with($short, 'phpstan-')) {
                continue;
            }
            $include = $this->resolvePhpstanExtensionInclude($ctx->workDir, $pkg);
            if ($include !== null) {
                $paths[] = $include;
            }
        }
        return $paths;
    }

    /**
     * The `includes` entry that enables a phpstan-* sibling, or null to skip it.
     *
     * Only the type-inference extensions (phpstan-phpunit / -symfony / -doctrine) ship
     * `extension.neon`; the rules-only ones (-strict-rules, -deprecation-rules) ship only
     * `rules.neon`. Including a nonexistent extension.neon aborts the analyser, and force-enabling
     * a rules-only package would switch on opinionated rules the maintainers opted out of. So:
     * enable only what ships extension.neon, trusting the on-disk check, and fall back to the
     * `-rules` naming convention for a package the step just added and hasn't installed yet.
     */
    private function resolvePhpstanExtensionInclude(string $workDir, string $pkg): ?string
    {
        $pkgDir = $workDir . '/vendor/' . $pkg;

        if (file_exists($pkgDir . '/extension.neon')) {
            return 'vendor/' . $pkg . '/extension.neon';
        }
        if (is_dir($pkgDir)) {
            // Installed but ships no extension.neon → rules-only.
            return null;
        }
        return str_ends_with($pkg, '-rules') ? null : 'vendor/' . $pkg . '/extension.neon';
    }

    /**
     * phpstan-symfony 2.x rejects its own 1.x snake_case keys with "Unexpected item
     * 'parameters › symfony › <old>'" before analysing.
     *
     * @var array<string, string>
     */
    private const array PHPSTAN_SYMFONY_KEY_RENAMES = [
        'container_xml_path'         => 'containerXmlPath',
        'console_application_loader' => 'consoleApplicationLoader',
        'constant_hassers'           => 'constantHassers',
    ];

    /**
     * Applies {@see PHPSTAN_SYMFONY_KEY_RENAMES} to every phpstan config file in the repo, as a
     * surgical key-token rewrite rather than a NEON round-trip, so formatting survives.
     */
    private function migratePhpstanSymfonyKeys(StepContext $ctx): void
    {
        foreach ($this->phpstanConfigFiles($ctx->workDir) as $path) {
            $content = (string) file_get_contents($path);
            $updated = $this->renameSymfonyConfigKeys($content);
            if ($updated !== $content) {
                file_put_contents($path, $updated);
                $this->logger->info('PhpstanStep: migrated phpstan-symfony config keys', [
                    'file' => basename($path),
                ]);
            }
        }
    }

    /** Pure: renames the phpstan-symfony snake_case config keys to camelCase in NEON content. */
    public function renameSymfonyConfigKeys(string $content): string
    {
        foreach (self::PHPSTAN_SYMFONY_KEY_RENAMES as $old => $new) {
            $content = (string) preg_replace(
                '/(^\s*)' . preg_quote($old, '/') . '(\s*:)/m',
                '${1}' . $new . '${2}',
                $content,
            );
        }
        return $content;
    }

    /**
     * `phpstan.neon.dist` and per-env `phpstan-*.neon`, minus the generated baseline.
     *
     * @return list<string>
     */
    private function phpstanConfigFiles(string $workDir): array
    {
        $files = [];
        foreach ((array) glob($workDir . '/phpstan*.neon*') as $path) {
            if (is_string($path) && basename($path) !== 'phpstan-baseline.neon') {
                $files[] = $path;
            }
        }
        return $files;
    }


    private function isPhpstanPackage(string $package): bool
    {
        if ($package === 'phpstan/phpstan') {
            return true;
        }
        if (str_starts_with($package, 'phpstan/')) {
            return true;
        }
        $packageName = substr($package, (int) strrpos($package, '/') + 1);
        return str_starts_with($packageName, 'phpstan-');
    }

    /**
     * @param list<string> $keys
     */
    private function hasDoctrineDependency(array $keys): bool
    {
        foreach ($keys as $key) {
            if (str_starts_with($key, 'doctrine/')) {
                return true;
            }
        }
        return false;
    }

    /**
     * @return list<string>
     */
    private function getAllPhpstanPackagesInRequireDev(ComposerJson $composer): array
    {
        $packages = [];
        foreach (array_keys($composer->getRequireDev()) as $package) {
            if ($this->isPhpstanPackage($package)) {
                $packages[] = $package;
            }
        }
        return $packages;
    }

    /** Strips the inline ignores phpstan reports as unmatched ({@see StaleInlineIgnores}). */
    /**
     * Drops `stubFiles` entries that redeclare a class an installed extension now stubs itself,
     * and deletes the stub. PHPStan reports the pair as `class.duplicate`, which is non-ignorable:
     * the baseline can't absorb it and `composer phpstan` stays red ("Some errors could not be
     * put into baseline").
     */
    public function removeStubsDuplicatedByExtensions(StepContext $ctx, string $phpstanOutput): void
    {
        foreach ($this->phpstanConfigFiles($ctx->workDir) as $path) {
            $neon = NeonFile::read($path);
            $params = $neon->get('parameters');
            if (!is_array($params) || !is_array($params['stubFiles'] ?? null)) {
                continue;
            }

            $kept = [];
            $dropped = [];
            foreach ($params['stubFiles'] as $stub) {
                if (is_string($stub) && self::stubDuplicatedByExtension($phpstanOutput, $stub)) {
                    $dropped[] = $stub;
                } else {
                    $kept[] = $stub;
                }
            }
            if ($dropped === []) {
                continue;
            }

            if ($kept === []) {
                unset($params['stubFiles']);
            } else {
                $params['stubFiles'] = $kept;
            }
            $neon->set('parameters', $params);
            $neon->write($path);
            foreach ($dropped as $stub) {
                @unlink(dirname($path) . '/' . $stub);
            }
            $this->logger->info('PhpstanStep: dropped repo stubs an extension now declares', [
                'file'  => basename($path),
                'stubs' => $dropped,
            ]);
        }
    }

    /** True when the output's block for $stub reports a class also declared under vendor/. */
    private static function stubDuplicatedByExtension(string $output, string $stub): bool
    {
        // The block runs from the stub's `Line <path>` header to the next header; the path may
        // carry a monorepo prefix, since phpstan reports it relative to the container's mount.
        return preg_match(
            '#Line\s+(?:\S*/)?' . preg_quote(ltrim($stub, './'), '#') . '\s'
            . '(?:(?!\n\s*Line\s).)*?declared multiple times:\s*\n\s*-\s*vendor/#s',
            $output,
        ) === 1;
    }

    private function removeStaleInlineIgnores(StepContext $ctx): void
    {
        $result = $this->shell->run(
            $ctx->workDir,
            sprintf('%s phpstan -- --error-format=json --no-progress 2>&1', $ctx->composerCommand),
        );

        foreach (StaleInlineIgnores::fromJson($result->output) as $reportedPath => $stale) {
            $rel = $this->containerPathToRelative($ctx, $reportedPath);
            $abs = $ctx->workDir . '/' . $rel;
            if (!is_file($abs)) {
                continue;
            }
            $content = (string) file_get_contents($abs);
            $updated = StaleInlineIgnores::removeAll($content, $stale);
            if ($updated !== $content) {
                file_put_contents($abs, $updated);
                $this->logger->info('PhpstanStep: removed stale inline PHPStan ignores', [
                    'file'  => $rel,
                    'lines' => array_column($stale, 'line'),
                ]);
            }
        }
    }

    private function buildSuccessResult(StepContext $ctx, string $phpstanStatus): StepResult
    {
        $changedFiles = $this->shell->getChangedFiles($ctx->workDir);

        if ($changedFiles === []) {
            return StepResult::nothingToDo('PHPStan already up to date. No changes required.');
        }

        $fileList = implode("\n", array_map(fn ($f) => "  {$f}", $changedFiles));

        return StepResult::success(
            sprintf(
                "PHPStan upgrade complete.\nFiles changed:\n%s\ncomposer update: OK\nPHPStan run: %s",
                $fileList,
                $phpstanStatus,
            ),
            $changedFiles,
        );
    }
}
