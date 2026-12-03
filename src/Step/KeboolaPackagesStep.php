<?php

declare(strict_types=1);

namespace App\Step;

use App\Support\ComposerJson;
use App\Support\ComposerOutcome;
use App\Support\ComposerRunner;
use App\Support\ComposerUpgradeTrial;
use App\Support\ConstraintPolicy;
use App\Support\ShellRunner;
use Psr\Log\LoggerInterface;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;
use RuntimeException;
use SplFileInfo;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * @phpstan-import-type Attempt from ComposerUpgradeTrial
 */
final class KeboolaPackagesStep extends AbstractStep
{
    /**
     * Published tags that must never be targeted, per package. walzewerk 11.1.1
     * is a stray 2022 tag that outranks the real 6.x line and still requires psr/log ^1.1, which
     * blocks RoadRunner v3 (roadrunner/worker needs psr/log ^2|^3).
     */
    private const array BROKEN_VERSIONS = [
        'keboola/walzewerk' => ['11.1.1'],
    ];

    public function __construct(
        ShellRunner $shell,
        #[Autowire(service: 'monolog.logger.agent')] LoggerInterface $logger,
        private readonly ComposerUpgradeTrial $trial,
    ) {
        parent::__construct($shell, $logger);
    }

    public function run(StepContext $ctx): StepResult
    {

        $composerPath = $ctx->workDir . '/composer.json';
        if (!file_exists($composerPath)) {
            return StepResult::prerequisiteFailed('composer.json not found in WORK_DIR.');
        }

        try {
            $composer = ComposerJson::read($composerPath);
        } catch (RuntimeException $e) {
            return StepResult::prerequisiteFailed(
                sprintf('composer.json is not valid JSON: %s', $e->getMessage()),
            );
        }

        $require = $composer->getRequire();
        $requireDev = $composer->getRequireDev();
        $allPackages = array_merge($require, $requireDev);

        if (!isset($allPackages['keboola/storage-api-client'])) {
            return StepResult::prerequisiteFailed(
                'keboola/storage-api-client is not listed in composer.json require or require-dev. Nothing to upgrade.',
            );
        }

        $apiBundleConstraintBefore = $require['keboola/api-bundle']
            ?? $requireDev['keboola/api-bundle']
            ?? null;

        $this->logger->info('KeboolaPackagesStep: Phase 1 — upgrading keboola/storage-api-client');

        $sapiShowResult = $this->runComposerCommand($ctx, 'show keboola/storage-api-client --all 2>&1');
        $sapiLatestVersion = $this->parseLatestStableVersion('keboola/storage-api-client', $sapiShowResult->output);

        if ($sapiLatestVersion === null) {
            return StepResult::buildFailed(
                "Could not determine latest stable version of keboola/storage-api-client.\n\n{$sapiShowResult->output}",
            );
        }

        $composerForSapi = ComposerJson::read($composerPath);
        $currentSapiConstraint = $composerForSapi->getRequirePackage('keboola/storage-api-client')
            ?? $composerForSapi->getRequireDevPackage('keboola/storage-api-client');
        $sapiConstraints = $this->trial->descendingMajorConstraints($sapiLatestVersion, $currentSapiConstraint);

        if ($sapiConstraints !== []) {
            $sapiTrial = $this->trial->attempt(
                $ctx,
                $this->sapiAttempts($ctx, $sapiConstraints),
                'KeboolaPackagesStep(SAPI)',
            );
            if (!$sapiTrial->resolved) {
                $tried = implode(', ', array_map(
                    static fn (array $f): string => $f['label'],
                    $sapiTrial->failedTrials,
                ));
                return StepResult::nothingToDo(
                    "keboola/storage-api-client not upgraded — no major resolved (tried: {$tried}). "
                    . 'Left at the existing version; a later run will retry once conflicting deps are bumped.',
                );
            }
        }

        foreach (['src', 'tests'] as $dir) {
            $absDir = $ctx->workDir . '/' . $dir;
            if (is_dir($absDir)) {
                $this->applySapiSourceFixes($absDir);
            }
        }

        $this->logger->info('KeboolaPackagesStep: Phase 2 — upgrading remaining keboola/* packages');

        $composer = ComposerJson::read($composerPath);
        $otherKeboolaPackages = $this->collectOtherKeboolaPackages($composer);

        if ($otherKeboolaPackages !== []) {
            $composer = ComposerJson::read($composerPath);
            $composerBeforePhase2 = (string) file_get_contents($composerPath);
            // The update rewrites the lock before its post-update scripts can still fail it.
            $lockPath = $ctx->workDir . '/composer.lock';
            $lockBeforePhase2 = file_exists($lockPath) ? (string) file_get_contents($lockPath) : null;

            foreach ($otherKeboolaPackages as $package) {
                $showResult = $this->runComposerCommand($ctx, sprintf('show %s --all 2>&1', escapeshellarg($package)));
                $latestVersion = $this->parseLatestStableVersion($package, $showResult->output);

                if ($latestVersion === null) {
                    $this->logger->warning('KeboolaPackagesStep: could not determine latest version, skipping', [
                        'package' => $package,
                    ]);
                    continue;
                }

                $target = ConstraintPolicy::caretConstraintForLatest($latestVersion);
                if ($target === null) {
                    $this->logger->warning(
                        'KeboolaPackagesStep: could not build constraint from latest version, skipping',
                        [
                            'package' => $package,
                            'latest'  => $latestVersion,
                        ],
                    );
                    continue;
                }

                // Skip rather than throw when the latest stable wouldn't raise the floor — a 0.x
                // package whose newer releases are all pre-release. A later run retries.
                $current = $composer->getRequirePackage($package) ?? $composer->getRequireDevPackage($package);
                if (!ConstraintPolicy::isMonotonic($current, $target)) {
                    $this->logger->info('KeboolaPackagesStep: skipping sibling — target would not raise the floor', [
                        'package' => $package,
                        'current' => $current,
                        'target'  => $target,
                    ]);
                    continue;
                }

                $this->setPackageConstraint($composer, $package, $target);

                $this->logger->info('KeboolaPackagesStep: queued constraint update', [
                    'package' => $package,
                    'constraint' => $target,
                ]);
            }

            $composer->write();

            $installResult = $this->runComposerCommand(
                $ctx,
                $this->siblingUpdateCommand($ctx, $otherKeboolaPackages),
            );

            $installOutcome = ComposerRunner::classify($installResult);
            if (!$installResult->successful() && $installOutcome === ComposerOutcome::Conflict) {
                $this->logger->info(
                    'KeboolaPackagesStep: conflict after batch update, trying to downgrade conflicting packages',
                );

                $conflicting = $this->extractConflictingPackages($installResult->output);
                $composer = ComposerJson::read($composerPath);

                foreach ($conflicting as $pkg) {
                    if (!in_array($pkg, $otherKeboolaPackages, true)) {
                        continue;
                    }
                    $showResult = $this->runComposerCommand($ctx, sprintf('show %s --all 2>&1', escapeshellarg($pkg)));
                    $latestVersion = $this->parseLatestStableVersion($pkg, $showResult->output);
                    if ($latestVersion === null) {
                        continue;
                    }
                    $fallbackMajor = $this->parseMajor($latestVersion) - 1;
                    if ($fallbackMajor < 1) {
                        continue;
                    }
                    $this->setPackageConstraint($composer, $pkg, "^{$fallbackMajor}.0");

                    $this->logger->info('KeboolaPackagesStep: downgraded conflicting package to fallback', [
                        'package' => $pkg,
                        'constraint' => "^{$fallbackMajor}.0",
                    ]);
                }

                $composer->write();
                $installResult = $this->runComposerCommand(
                    $ctx,
                    $this->siblingUpdateCommand($ctx, $otherKeboolaPackages),
                );
            }

            if ($installResult->successful()) {
                foreach (['src', 'tests'] as $dir) {
                    $absDir = $ctx->workDir . '/' . $dir;
                    if (is_dir($absDir)) {
                        $this->applyOtherKeboolaSourceFixes($absDir);
                    }
                }
            } else {
                // Non-fatal: drop the sibling batch, keep phase 1, reconcile the lock, and let a
                // later run retry once the conflicting deps catch up.
                $this->logger->warning(
                    'KeboolaPackagesStep: other keboola/* packages could not be upgraded this run; '
                    . 'reverting sibling batch',
                    ['output_tail' => substr($installResult->output, -500)],
                );
                file_put_contents($composerPath, $composerBeforePhase2);
                if ($lockBeforePhase2 !== null) {
                    file_put_contents($lockPath, $lockBeforePhase2);
                } else {
                    @unlink($lockPath);
                }
                $this->runComposerCommand($ctx, 'install 2>&1');
            }
        }

        $this->logger->info('KeboolaPackagesStep: running final composer install validation');

        $finalInstall = $this->runComposerCommand($ctx, 'install 2>&1');
        if (!$finalInstall->successful()) {
            return StepResult::buildFailed(
                "COMPOSER_INSTALL_FAILED: Final composer install validation failed.\n\n{$finalInstall->output}",
            );
        }

        $composerAfter = ComposerJson::read($composerPath);
        $requireAfter = $composerAfter->getRequire();
        $requireDevAfter = $composerAfter->getRequireDev();
        $apiBundleConstraintAfter = $requireAfter['keboola/api-bundle']
            ?? $requireDevAfter['keboola/api-bundle']
            ?? null;

        if ($apiBundleConstraintBefore !== $apiBundleConstraintAfter) {
            return StepResult::buildFailed(sprintf(
                'CONSTRAINT_CHANGED: keboola/api-bundle constraint changed from "%s" to "%s". '
                . 'This step must not modify api-bundle.',
                is_scalar($apiBundleConstraintBefore) ? (string) $apiBundleConstraintBefore : '',
                is_scalar($apiBundleConstraintAfter) ? (string) $apiBundleConstraintAfter : '',
            ));
        }

        $changedFiles = $this->shell->getChangedFiles($ctx->workDir);

        if ($changedFiles === []) {
            return StepResult::nothingToDo('All keboola/* packages already up to date. No changes required.');
        }

        $fileList = implode("\n", array_map(fn ($f) => "  {$f}", $changedFiles));

        return StepResult::success(
            sprintf(
                "keboola/* packages upgrade complete.\nFiles changed:\n%s\ncomposer install: OK",
                $fileList,
            ),
            $changedFiles,
        );
    }


    private function applySapiSourceFixes(string $dir): void
    {
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir));
        foreach ($iterator as $file) {
            if (!($file instanceof SplFileInfo) || !$file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }

            $path = $file->getPathname();
            $content = (string) file_get_contents($path);
            $original = $content;

            $content = str_replace('StorageTokenAuth', 'StorageApiTokenAuth', $content);

            $content = str_replace('getBranchClientIfAvailable(', 'getBranchClient(', $content);

            // branch/default/components/ → components/, inside string literals only.
            $content = (string) preg_replace(
                '/([\'"])([^\'"]*)branch\/default\/components\/([^\'"]*)([\'"])/u',
                '$1$2components/$3$4',
                $content,
            );

            if ($content !== $original) {
                file_put_contents($path, $content);
                $this->logger->info('KeboolaPackagesStep: applied SAPI source fixes', ['file' => $path]);
            }
        }
    }

    private function applyOtherKeboolaSourceFixes(string $dir): void
    {
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir));
        foreach ($iterator as $file) {
            if (!($file instanceof SplFileInfo) || !$file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }

            $path = $file->getPathname();
            $content = (string) file_get_contents($path);

            // No safe mechanical rewrite — warn only.
            if (str_contains($content, 'getTableAndFileStorageClient(')) {
                $this->logger->warning(
                    'MANUAL_REVIEW_REQUIRED: getTableAndFileStorageClient() usage found — manual migration needed',
                    ['file' => $path],
                );
            }
        }
    }


    /** Updates $package's constraint in whichever of require / require-dev holds it. */
    private function setPackageConstraint(ComposerJson $composer, string $package, string $constraint): void
    {
        if (isset($composer->getRequire()[$package])) {
            $data = $composer->getRequire();
            $data[$package] = $constraint;
            $this->setSection($composer, 'require', $data);
        } elseif (isset($composer->getRequireDev()[$package])) {
            $data = $composer->getRequireDev();
            $data[$package] = $constraint;
            $this->setSection($composer, 'require-dev', $data);
        }
    }

    /**
     * Writes a whole require / require-dev section back into ComposerJson.
     *
     * @param array<string, mixed> $data
     */
    private function setSection(ComposerJson $composer, string $section, array $data): void
    {
        if ($section === 'require-dev') {
            foreach ($data as $pkg => $constraint) {
                if (!is_string($constraint)) {
                    continue;
                }
                $composer->setRequireDevPackage($pkg, $constraint);
            }
        } elseif ($section === 'require') {
            $this->setRequireViaReflection($composer, $data);
        }
    }

    /**
     * Replaces the whole `require` section in one go, bypassing ComposerJson's per-package
     * setter (and so ConstraintPolicy) — the caller has already policy-checked the constraints.
     *
     * @param array<string, mixed> $data
     */
    private function setRequireViaReflection(ComposerJson $composer, array $data): void
    {
        $ref = new ReflectionClass($composer);
        $prop = $ref->getProperty('data');
        $prop->setAccessible(true);
        /** @var array<string, mixed> $composerData */
        $composerData = $prop->getValue($composer);
        $composerData['require'] = $data;
        $prop->setValue($composer, $composerData);
    }

    /**
     * keboola/* packages in require + require-dev, minus api-bundle and storage-api-client.
     *
     * @return list<string>
     */
    private function collectOtherKeboolaPackages(ComposerJson $composer): array
    {
        $skip = ['keboola/api-bundle', 'keboola/storage-api-client'];
        $all = array_merge($composer->getRequire(), $composer->getRequireDev());

        $packages = [];
        foreach (array_keys($all) as $name) {
            if (!str_starts_with($name, 'keboola/')) {
                continue;
            }
            if (in_array($name, $skip, true)) {
                continue;
            }
            $packages[] = $name;
        }

        return $packages;
    }


    /**
     * One trial per storage-api-client candidate. Each updates the lock: `install` against a
     * just-raised constraint fails with "lock file is not up to date" for every candidate.
     *
     * The update holds a locked monolog on its major ({@see monologHoldArgs()}), like the sibling
     * batch, already on storage-api-client ^18.15, had `--with-all-dependencies`
     * carry monolog 2 → 3 with nothing requiring it, and the kept lock fataled cache:clear on the
     * app's monolog-2 handler for the rest of the step.
     *
     * @param list<string> $constraints
     * @return list<Attempt>
     */
    public function sapiAttempts(StepContext $ctx, array $constraints): array
    {
        $composerPath = $ctx->workDir . '/composer.json';
        $command = sprintf(
            'update keboola/storage-api-client --with-all-dependencies%s --no-interaction 2>&1',
            $this->monologHoldArgs($ctx),
        );
        $attempts = [];
        foreach ($constraints as $constraint) {
            $attempts[] = [
                'label'   => $constraint,
                'apply'   => function () use ($composerPath, $constraint): void {
                    $c = ComposerJson::read($composerPath);
                    $this->setPackageConstraint($c, 'keboola/storage-api-client', $constraint);
                    $c->write();
                },
                'command' => $command,
            ];
        }
        return $attempts;
    }

    /**
     * The update that moves the sibling keboola/* packages to their new constraints: a full update
     * for lock-less libraries, which composer won't update partially, else a partial update.
     *
     * A locked monolog is held on its major ({@see monologHoldArgs()}): `--with-all-dependencies`
     * would otherwise carry it across one no sibling requires.
     *
     * @param list<string> $packages
     */
    public function siblingUpdateCommand(StepContext $ctx, array $packages): string
    {
        if ($ctx->isLibrary) {
            return 'update --no-interaction 2>&1';
        }
        return sprintf(
            'update %s --with-all-dependencies%s --no-interaction 2>&1',
            implode(' ', array_map('escapeshellarg', $packages)),
            $this->monologHoldArgs($ctx),
        );
    }

    /**
     * Highest stable version from the `versions :` line of `composer show --all`, skipping
     * {@see self::BROKEN_VERSIONS}.
     */
    public function parseLatestStableVersion(string $package, string $output): ?string
    {
        if (!preg_match('/^versions\s*:\s*(.+)$/mi', $output, $m)) {
            return null;
        }

        $versions = array_map('trim', explode(',', $m[1]));
        $stable = [];
        foreach ($versions as $v) {
            $v = ltrim($v, '* v');
            if (in_array($v, self::BROKEN_VERSIONS[$package] ?? [], true)) {
                continue;
            }
            if (preg_match('/^\d+\.\d+\.\d+$/', $v)) {
                $stable[] = $v;
            }
        }

        if ($stable === []) {
            return null;
        }

        usort($stable, fn (string $a, string $b) => version_compare($a, $b));
        return end($stable);
    }

    private function parseMajor(string $version): int
    {
        return (int) explode('.', ltrim($version, 'v'))[0];
    }


    /**
     * Package names named in a composer conflict error.
     *
     * @return list<string>
     */
    private function extractConflictingPackages(string $output): array
    {
        $packages = [];
        // "keboola/some-package X.Y.Z conflicts with …"
        if (preg_match_all('/\b(keboola\/[\w-]+)\s+[\d.v]+\s+conflicts\s+with/i', $output, $matches)) {
            foreach ($matches[1] as $pkg) {
                if (!in_array($pkg, $packages, true)) {
                    $packages[] = $pkg;
                }
            }
        }
        // "Problem N - keboola/pkg[…]: …"
        if (preg_match_all('/Problem\s+\d+\s*\n.*\b(keboola\/[\w-]+)\b/s', $output, $matches)) {
            foreach ($matches[1] as $pkg) {
                if (!in_array($pkg, $packages, true)) {
                    $packages[] = $pkg;
                }
            }
        }
        return $packages;
    }
}
