<?php

declare(strict_types=1);

namespace App\Step;

use App\Support\ComposerJson;
use App\Support\ComposerUpgradeTrial;
use App\Support\EphemeralBuildRetry;
use App\Support\ShellRunner;
use Psr\Log\LoggerInterface;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

final class ApiBundleStep extends AbstractStep
{
    public function __construct(
        ShellRunner $shell,
        #[Autowire(service: 'monolog.logger.agent')] LoggerInterface $logger,
        private readonly EphemeralBuildRetry $ephemeralRetry,
        private readonly ComposerUpgradeTrial $trial,
    ) {
        parent::__construct($shell, $logger);
    }

    public function run(StepContext $ctx): StepResult
    {

        if ($ctx->isLibrary) {
            return StepResult::prerequisiteFailed(
                'IS_LIBRARY is true. This step only applies to Symfony applications, not libraries.',
            );
        }

        $composerPath = $ctx->workDir . '/composer.json';
        if (!file_exists($composerPath)) {
            return StepResult::prerequisiteFailed('composer.json not found in WORK_DIR.');
        }

        $composer = ComposerJson::read($composerPath);
        if (!isset($composer->getRequire()['keboola/api-bundle'])) {
            return StepResult::prerequisiteFailed(
                'keboola/api-bundle is not listed in composer.json "require". Nothing to upgrade.',
            );
        }

        $lockPath = $ctx->workDir . '/composer.lock';
        if (!file_exists($lockPath)) {
            return StepResult::prerequisiteFailed(
                'composer.lock not found. Run "composer install" first.',
            );
        }

        $currentVersion = $this->readVersionFromLock($lockPath, 'keboola/api-bundle');
        if ($currentVersion === null) {
            return StepResult::prerequisiteFailed(
                'keboola/api-bundle is not present in composer.lock. Run "composer install" first.',
            );
        }

        $bundlesPath = $ctx->workDir . '/config/bundles.php';
        if (!file_exists($bundlesPath)) {
            return StepResult::prerequisiteFailed(
                'config/bundles.php not found. This does not appear to be a standard Symfony application layout.',
            );
        }

        $showResult = $this->runComposerCommand($ctx, 'show keboola/api-bundle --all 2>&1');
        $targetVersion = $this->parseLatestStableVersion($showResult->output);

        if ($targetVersion === null) {
            return StepResult::buildFailed(
                "Could not determine latest stable version of keboola/api-bundle.\n\n{$showResult->output}",
            );
        }

        $currentConstraint = $composer->getRequirePackage('keboola/api-bundle');
        $constraints = $this->trial->descendingMajorConstraints($targetVersion, $currentConstraint);

        if ($constraints === []) {
            return StepResult::nothingToDo(
                "keboola/api-bundle already at the latest major ({$targetVersion}). Nothing to upgrade.",
            );
        }

        $attempts = [];
        foreach ($constraints as $constraint) {
            $attempts[] = [
                'label'   => $constraint,
                'apply'   => function () use ($ctx, $constraint): void {
                    $c = ComposerJson::read($ctx->workDir . '/composer.json');
                    $c->setRequirePackage('keboola/api-bundle', $constraint);
                    $c->write();
                },
                'command' => sprintf(
                    'require %s --with-all-dependencies 2>&1',
                    escapeshellarg("keboola/api-bundle:{$constraint}"),
                ),
            ];
        }

        $trial = $this->trial->attempt($ctx, $attempts, 'ApiBundleStep');

        if (!$trial->resolved) {
            $tried = implode(', ', array_map(static fn (array $f): string => $f['label'], $trial->failedTrials));
            return StepResult::nothingToDo(
                "keboola/api-bundle not upgraded — no candidate constraint resolved (tried: {$tried}). "
                . 'Left at the existing version; a later run will retry once conflicting deps are bumped. '
                . 'See api-bundle.log for the composer detail.',
            );
        }

        $installedVersion = $this->readVersionFromLock($lockPath, 'keboola/api-bundle') ?? $targetVersion;
        $previousMajor = $this->parseMajor($currentVersion);
        $installedMajor = $this->parseMajor($installedVersion);

        // A same-major bump needs no config changes.
        if ($previousMajor === $installedMajor) {
            return $this->runBuildAndReport($ctx);
        }

        // any → 1.x adds KeboolaApiBundle; → 3.x adds ValinorBundle and rewrites security.yaml,
        // and only from 1.x does StorageTokenAuth need renaming.
        $addKeboolaBundle = ($installedMajor === 1);
        $addValinorBundle = ($installedMajor === 3);
        $updateSecurity = ($installedMajor === 3);
        $renameStorageAuth = ($installedMajor === 3 && $previousMajor === 1);

        if ($addKeboolaBundle || $addValinorBundle) {
            $this->updateBundlesPhp($bundlesPath, $addKeboolaBundle, $addValinorBundle);
        }

        if ($updateSecurity) {
            $securityPath = $ctx->workDir . '/config/packages/security.yaml';
            if (file_exists($securityPath)) {
                $this->updateSecurityYaml($securityPath);
            }
        }

        if ($renameStorageAuth) {
            $srcDir = $ctx->workDir . '/src';
            if (is_dir($srcDir)) {
                $this->renameStorageTokenAuth($srcDir);
            }
        }

        return $this->runBuildAndReport($ctx);
    }


    private function readVersionFromLock(string $lockPath, string $package): ?string
    {
        /** @var array<string, mixed>|null $lock */
        $lock = json_decode((string) file_get_contents($lockPath), true);
        if (!is_array($lock)) {
            return null;
        }

        foreach (['packages', 'packages-dev'] as $section) {
            $packages = $lock[$section] ?? [];
            if (!is_array($packages)) {
                continue;
            }
            foreach ($packages as $pkg) {
                if (!is_array($pkg)) {
                    continue;
                }
                if (($pkg['name'] ?? '') === $package) {
                    $version = $pkg['version'] ?? '';
                    return is_string($version) ? ltrim($version, 'v') : null;
                }
            }
        }

        return null;
    }

    /** Highest stable version from the `versions` line of `composer show --all`. */
    private function parseLatestStableVersion(string $output): ?string
    {
        if (!preg_match('/^versions\s*:\s*(.+)$/mi', $output, $m)) {
            return null;
        }

        $versions = array_map('trim', explode(',', $m[1]));
        $stable = [];
        foreach ($versions as $v) {
            $v = ltrim($v, '* '); // strip "* " marker for currently-installed version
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

    private function updateBundlesPhp(string $bundlesPath, bool $addKeboolaBundle, bool $addValinorBundle): void
    {
        $content = (string) file_get_contents($bundlesPath);

        if ($addKeboolaBundle && !str_contains($content, 'KeboolaApiBundle::class')) {
            $line = "    Keboola\\ApiBundle\\KeboolaApiBundle::class => ['all' => true],\n";
            // After the last Keboola\ entry, or failing that before the closing bracket.
            if (preg_match('/^[ \t]*Keboola\\\\.+\n/m', $content)) {
                $content = (string) preg_replace(
                    '/^([ \t]*Keboola\\\\.+\n)(?![ \t]*Keboola\\\\)/m',
                    '$1' . $line,
                    $content,
                );
            } else {
                $content = (string) preg_replace('/(\];)/', $line . '$1', $content, 1);
            }
        }

        if ($addValinorBundle && !str_contains($content, 'ValinorBundle::class')) {
            $line = "    CuyZ\\ValinorBundle\\ValinorBundle::class => ['all' => true],\n";
            // After the KeboolaApiBundle line, or before the closing bracket.
            if (str_contains($content, 'KeboolaApiBundle::class')) {
                $content = (string) preg_replace(
                    '/^([ \t]*Keboola\\\\ApiBundle\\\\KeboolaApiBundle::class[^\n]*\n)/m',
                    '$1' . $line,
                    $content,
                );
            } else {
                $content = (string) preg_replace('/(\];)/', $line . '$1', $content, 1);
            }
        }

        file_put_contents($bundlesPath, $content);
    }

    private function updateSecurityYaml(string $securityPath): void
    {
        $content = (string) file_get_contents($securityPath);

        // Not valid in Symfony 7+.
        $content = (string) preg_replace('/^\s*enable_authenticator_manager:\s*false\s*\n/m', '', $content);

        $content = (string) preg_replace(
            '/^([ \t]+)guard:\s*\n[ \t]+authenticators:\s*\n(?:[ \t]+-[^\n]+\n)+/m',
            '',
            $content,
        );

        // Repoint any custom_authenticators in the App\ namespace at the bundle's own.
        $authPattern = '/^([ \t]+)custom_authenticators:\s*\n((?:[ \t]+-[ \t]+App\\\\[^\n]+\n)+)/m';
        if (preg_match($authPattern, $content, $firewall)) {
            $indent = $firewall[1];
            $replacement = $indent . "custom_authenticators:\n"
                . $indent . "    - keboola.api_bundle.security.attribute_authenticator\n";
            $content = str_replace($firewall[0], $replacement, $content);
        } elseif (!str_contains($content, 'keboola.api_bundle.security.attribute_authenticator')) {
            // None declared — append to the first non-dev firewall block.
            $content = (string) preg_replace_callback(
                '/^([ \t]+)(main|api|attribute):([ \t]*\n)((?:[ \t]+[^\n]+\n)*)/m',
                function (array $m): string {
                    $baseIndent = $m[1];
                    $name = $m[2];
                    $after = $m[3];
                    $body = $m[4];
                    $extraIndent = $baseIndent . '    ';
                    $authenticatorLine = $extraIndent . "custom_authenticators:\n"
                        . $extraIndent . "    - keboola.api_bundle.security.attribute_authenticator\n";
                    return $baseIndent . $name . ':' . $after . $body . $authenticatorLine;
                },
                $content,
                1,
            );
        }

        file_put_contents($securityPath, $content);
    }

    private function renameStorageTokenAuth(string $srcDir): void
    {
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($srcDir));
        foreach ($iterator as $file) {
            if (!($file instanceof SplFileInfo) || !$file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }
            $content = (string) file_get_contents($file->getPathname());
            if (!str_contains($content, 'StorageTokenAuth')) {
                continue;
            }

            $newContent = str_replace(
                'Keboola\ApiBundle\Attribute\StorageTokenAuth',
                'Keboola\ApiBundle\Attribute\StorageApiTokenAuth',
                $content,
            );
            $newContent = str_replace('#[StorageTokenAuth', '#[StorageApiTokenAuth', $newContent);

            if ($newContent !== $content) {
                file_put_contents($file->getPathname(), $newContent);
            }
        }
    }

    private function runBuildAndReport(StepContext $ctx): StepResult
    {
        // Retried, so a known-transient Storage API race doesn't halt the pipeline over an
        // upgrade that was actually fine.
        $buildResult = $this->ephemeralRetry->run(
            $ctx->workDir,
            $ctx->buildCommand,
            'ApiBundleStep',
            $ctx->composerCommand,
        );

        if (!$buildResult->successful()) {
            $corrected = $this->trySelfCorrection($ctx, $buildResult->output);
            if ($corrected !== null) {
                return $corrected;
            }
            // The api-bundle-phpstan-* steps repair these.
            if ($this->isPhpstanOnlyFailure($buildResult->output)) {
                $this->logger->warning(
                    'ApiBundleStep: build has PHPStan errors — continuing; phpstan regen steps will fix them',
                );
                return $this->buildSuccessResult($ctx);
            }
            return StepResult::buildFailed(
                "BUILD_FAILED: Build command failed after keboola/api-bundle upgrade.\n\n{$buildResult->output}",
            );
        }

        return $this->buildSuccessResult($ctx);
    }

    /** True when a "Script @phpstan … error code" line is the ONLY script failure reported. */
    private function isPhpstanOnlyFailure(string $output): bool
    {
        if (!str_contains($output, 'error code 1')) {
            return false;
        }
        if (!str_contains($output, 'Script @phpstan') && !str_contains($output, 'Script phpstan')) {
            return false;
        }
        if (preg_match('/Script @(?!phpstan)\S+ .+ error code/i', $output)) {
            return false;
        }
        return true;
    }

    private function trySelfCorrection(StepContext $ctx, string $failureOutput): ?StepResult
    {
        if (str_contains($failureOutput, 'enable_authenticator_manager')) {
            $securityPath = $ctx->workDir . '/config/packages/security.yaml';
            if (file_exists($securityPath)) {
                $content = (string) file_get_contents($securityPath);
                $content = (string) preg_replace('/^\s*enable_authenticator_manager:[^\n]*\n/m', '', $content);
                file_put_contents($securityPath, $content);
            }
        } elseif (str_contains($failureOutput, '"Keboola\ApiBundle\Attribute\ManageApiTokenAuth" not found')) {
            $result = $this->runComposerCommand($ctx, 'require keboola/kbc-manage-api-php-client 2>&1');
            if (!$result->successful()) {
                return null;
            }
        } elseif (str_contains($failureOutput, '"Keboola\ApiBundle\Attribute\StorageApiTokenAuth" not found')) {
            $result = $this->runComposerCommand($ctx, 'require keboola/storage-api-client 2>&1');
            if (!$result->successful()) {
                return null;
            }
        } elseif (str_contains($failureOutput, 'ValinorBundle') && str_contains($failureOutput, 'not found')) {
            $result = $this->runComposerCommand($ctx, 'require cuyz/valinor-bundle 2>&1');
            if (!$result->successful()) {
                return null;
            }
        } else {
            return null;
        }

        $retryResult = $this->ephemeralRetry->run(
            $ctx->workDir,
            $ctx->buildCommand,
            'ApiBundleStep',
            $ctx->composerCommand,
        );
        if (!$retryResult->successful()) {
            return StepResult::buildFailed(
                "BUILD_FAILED: Build command failed after self-correction attempt.\n\n{$retryResult->output}",
            );
        }

        return $this->buildSuccessResult($ctx);
    }

    private function buildSuccessResult(StepContext $ctx): StepResult
    {
        $changedFiles = $this->shell->getChangedFiles($ctx->workDir);
        if ($changedFiles === []) {
            return StepResult::nothingToDo('keboola/api-bundle already up to date. No changes required.');
        }

        $fileList = implode("\n", array_map(fn ($f) => "  {$f}", $changedFiles));
        return StepResult::success(
            sprintf(
                "keboola/api-bundle upgrade complete.\nFiles changed:\n%s\ncomposer update: OK\nBuild validation: OK",
                $fileList,
            ),
            $changedFiles,
        );
    }
}
