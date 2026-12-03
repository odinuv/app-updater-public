<?php

declare(strict_types=1);

namespace App\Step;

use App\Support\EphemeralBuildRetry;
use App\Support\PhpExtensionsDockerfile;
use App\Support\PhpImageTagResolver;
use App\Support\RectorRunner;
use App\Support\ShellRunner;
use App\Support\TargetVersions;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Throwable;

/**
 * Upgrades the PHP constraint in composer.json, the base image and RoadRunner version in the
 * Dockerfile, and any docker-compose*.yml. Needs --target-php-version. The Datadog tracer is
 * the datadog-tracer step's, which runs first so the tracer already supports the target PHP.
 *
 * An Apache Dockerfile is upgraded in place (`php:8.2-apache` → `php:8.4-apache`) rather than
 * deferred to the roadrunner step: that step keeps the app's PHP, so deferring left the two
 * waiting on each other. Whether the jump is viable is left to `composer update` and the build —
 * a too-big jump fails there, not on a guess made up front.
 *
 * The base image is pinned to the newest patch of the target minor on Docker Hub
 * (`php:8.2.35-apache` → `php:8.4.27-apache`), as the security pinning of the targets asks.
 * Matching only `X.Y-` used to miss a pin entirely, so the Dockerfile kept the old PHP and
 * composer then refused the new `php` constraint.
 *
 * A RoadRunner Dockerfile's extension installs are brought to the standard layout
 * ({@see PhpExtensionsDockerfile}) here too; that change alone needs no composer update.
 */
final class PhpUpgradeStep extends AbstractStep
{
    /** `FROM php:X.Y[.Z]-<variant>`: cli for RoadRunner apps, apache before the roadrunner step. */
    private const BASE_IMAGE_PATTERN = '/FROM\s+php:(\d+\.\d+)(?:\.\d+)?-(?:cli|apache|fpm)\b/';

    /** The base image's full tag version and variant (`php:8.2.35-apache` → `8.2.35`, `apache`). */
    private const IMAGE_TAG_PATTERN = '/FROM\s+php:(\d+\.\d+(?:\.\d+)?)-(cli|apache|fpm)\b/';

    public function __construct(
        ShellRunner $shell,
        #[Autowire(service: 'monolog.logger.agent')] LoggerInterface $logger,
        private readonly RectorRunner $rector,
        private readonly EphemeralBuildRetry $ephemeralRetry,
        private readonly PhpImageTagResolver $imageTags,
        private readonly TargetVersions $targets,
    ) {
        parent::__construct($shell, $logger);
    }

    public function run(StepContext $ctx): StepResult
    {

        if ($ctx->targetPhpVersion === '') {
            return StepResult::prerequisiteFailed(
                'TARGET_PHP_VERSION is empty. Pass --target-php-version (e.g. "8.4") to use this step.',
            );
        }

        $composerPath = $ctx->workDir . '/composer.json';
        if (!file_exists($composerPath)) {
            return StepResult::prerequisiteFailed('composer.json not found in WORK_DIR.');
        }

        $composerContent = (string) file_get_contents($composerPath);
        $currentPhpConstraint = $this->readPhpConstraintFromComposer($composerContent);

        $dockerfilePath = $ctx->workDir . '/Dockerfile';
        $dockerfileExists = file_exists($dockerfilePath);
        $dockerfileContent = $dockerfileExists ? (string) file_get_contents($dockerfilePath) : '';

        $isRoadRunner = $dockerfileExists && $this->isRoadRunnerDockerfile($dockerfileContent);

        $currentDockerfilePhpVersion = $dockerfileExists
            ? $this->extractVersionFromDockerfile($dockerfileContent, self::BASE_IMAGE_PATTERN)
            : null;

        $currentRrVersion = ($dockerfileExists && $isRoadRunner)
            ? $this->extractVersionFromDockerfile(
                $dockerfileContent,
                '/FROM\s+ghcr\.io\/roadrunner-server\/roadrunner:([\d.]+)\s+AS\s+roadrunner/i',
            )
            : null;

        $extensionsNeedWork = $isRoadRunner && !$ctx->isLibrary
            && $this->normalizeExtensions($dockerfileContent) !== $dockerfileContent;

        $skeletonPhpVersion = $ctx->skeletonDockerfileContent !== ''
            ? $this->extractVersionFromDockerfile(
                $ctx->skeletonDockerfileContent,
                '/FROM\s+php:(\d+\.\d+)-cli\b/',
            )
            : null;

        $skeletonRrVersion = $ctx->skeletonDockerfileContent !== ''
            ? $this->extractVersionFromDockerfile(
                $ctx->skeletonDockerfileContent,
                '/FROM\s+ghcr\.io\/roadrunner-server\/roadrunner:([\d.]+)\s+AS\s+roadrunner/i',
            )
            : null;

        $this->logger->info('PhpUpgradeStep: gathered state', [
            'targetPhpVersion'         => $ctx->targetPhpVersion,
            'currentPhpConstraint'     => $currentPhpConstraint,
            'currentDockerfilePhp'     => $currentDockerfilePhpVersion,
            'currentRrVersion'         => $currentRrVersion,
            'extensionsNeedWork'       => $extensionsNeedWork,
            'isRoadRunner'             => $isRoadRunner,
            'skeletonPhpVersion'       => $skeletonPhpVersion,
            'skeletonRrVersion'        => $skeletonRrVersion,
        ]);

        $targetConstraint = '^' . $ctx->targetPhpVersion;

        $phpComposerNeedsUpdate = ($currentPhpConstraint !== $targetConstraint);

        // The base image is always pinned to the newest patch of the target minor (`8.4.27`), the
        // form security asks for, so a Dockerfile already on 8.4 still moves up to a newer patch.
        // Without a lookup result the bare minor is written on a minor change, and an existing pin
        // on the target minor is left as it is.
        $currentImageVersion = null;
        $imageVariant = null;
        if ($dockerfileExists && !$ctx->isLibrary
            && preg_match(self::IMAGE_TAG_PATTERN, $dockerfileContent, $tagMatch) === 1
        ) {
            [$currentImageVersion, $imageVariant] = [$tagMatch[1], $tagMatch[2]];
        }
        $latestPatch = $imageVariant !== null
            ? $this->imageTags->latestPatch($ctx->targetPhpVersion, $imageVariant)
            : null;
        $imageVersion = $latestPatch ?? $ctx->targetPhpVersion;

        $phpDockerfileNeedsUpdate = $dockerfileExists
            && ($currentDockerfilePhpVersion !== $ctx->targetPhpVersion
                || ($latestPatch !== null && $currentImageVersion !== $latestPatch));

        $rrNeedsUpdate = $isRoadRunner
            && $skeletonRrVersion !== null
            && $currentRrVersion !== null
            && self::sameRoadRunnerLine($currentRrVersion, $skeletonRrVersion);

        if (!$phpComposerNeedsUpdate
            && !$phpDockerfileNeedsUpdate
            && !$rrNeedsUpdate
            && !$extensionsNeedWork
        ) {
            return StepResult::nothingToDo(
                sprintf(
                    'PHP already at %s in composer.json and Dockerfile. Nothing to upgrade.',
                    $ctx->targetPhpVersion,
                ),
            );
        }

        if ($phpComposerNeedsUpdate) {
            $this->updateComposerPhpConstraint($composerPath, $composerContent, $targetConstraint);
            $this->logger->info('PhpUpgradeStep: updated composer.json php constraint', [
                'from' => $currentPhpConstraint,
                'to'   => $targetConstraint,
            ]);
        }

        $dockerfileBaseChanged = false;
        $dockerfileNeedsWork = $phpDockerfileNeedsUpdate || $rrNeedsUpdate || $extensionsNeedWork;
        if ($dockerfileExists && $dockerfileNeedsWork) {
            $newDockerfileContent = $dockerfileContent;

            if (!$ctx->isLibrary) {
                if ($phpDockerfileNeedsUpdate && $currentDockerfilePhpVersion !== null) {
                    $newDockerfileContent = $this->replaceDockerfilePhpVersion(
                        $newDockerfileContent,
                        $currentDockerfilePhpVersion,
                        $imageVersion,
                    );
                }

                if ($rrNeedsUpdate) {
                    $newDockerfileContent = str_replace(
                        "roadrunner-server/roadrunner:{$currentRrVersion}",
                        "roadrunner-server/roadrunner:{$skeletonRrVersion}",
                        $newDockerfileContent,
                    );
                }

                if ($extensionsNeedWork) {
                    $newDockerfileContent = $this->normalizeExtensions($newDockerfileContent);
                }
            } else {
                // A library's Dockerfile carries no base image to swap.
                if ($phpDockerfileNeedsUpdate && $currentDockerfilePhpVersion !== null) {
                    $newDockerfileContent = $this->replaceLibraryPhpVersionLines(
                        $newDockerfileContent,
                        $currentDockerfilePhpVersion,
                        $ctx->targetPhpVersion,
                    );
                }
            }

            if ($newDockerfileContent !== $dockerfileContent) {
                file_put_contents($dockerfilePath, $newDockerfileContent);
                $this->logger->info('PhpUpgradeStep: updated Dockerfile');
                $dockerfileBaseChanged = $phpDockerfileNeedsUpdate && !$ctx->isLibrary;
                $invalid = $this->validateDockerfile($ctx, "the PHP {$ctx->targetPhpVersion} upgrade");
                if ($invalid !== null) {
                    return $invalid;
                }
            }
        }

        if ($phpDockerfileNeedsUpdate && $currentDockerfilePhpVersion !== null) {
            $this->updateDockerComposeFiles(
                $ctx->workDir,
                $currentDockerfilePhpVersion,
                $ctx->targetPhpVersion,
                $imageVersion,
            );
        }

        // A Dockerfile hardcoding `FROM php:X.Y-…` gives the servicing step nothing to bump, so it
        // didn't rebuild; without a rebuild here, composer update would resolve on the old PHP.
        if ($dockerfileBaseChanged && $ctx->dockerRuntime !== null) {
            try {
                $ctx->dockerRuntime->rebuild();
            } catch (Throwable $e) {
                return StepResult::buildFailed(
                    "DOCKER_REBUILD_FAILED: dev container did not build on PHP {$ctx->targetPhpVersion}.\n\n"
                    . $e->getMessage(),
                );
            }
        }

        // Only the RoadRunner tag or the extension installer moved: nothing composer resolves
        // against changed, and validateDockerfile() has already built the image.
        if (!$phpComposerNeedsUpdate && !$phpDockerfileNeedsUpdate) {
            $changedFiles = $this->shell->getChangedFiles($ctx->workDir);
            return StepResult::success(
                sprintf(
                    "PHP already at %s; Dockerfile aligned, composer update skipped.\nFiles changed:\n%s",
                    $ctx->targetPhpVersion,
                    implode("\n", array_map(fn (string $f) => "  {$f}", $changedFiles)),
                ),
                $changedFiles,
            );
        }

        $updateArgs = '--prefer-dist' . $this->monologHoldArgs($ctx);

        // The new PHP can unlock a Symfony major for the standalone components while a bundle
        // still caps framework-bundle; keep them on one line rather than let Flex mix them. When
        // that line would be a downgrade nothing is pinned, and the repo keeps the mix it runs today.
        $beforePin = (string) file_get_contents($composerPath);
        $this->pinSymfonyVersionLine($ctx, $updateArgs);
        $this->dropUnresolvableSymfonyPin($ctx, $composerPath, $beforePin, $updateArgs);

        $updateResult = $this->runComposerCommand($ctx, "update {$updateArgs} --no-interaction 2>&1");

        if (!$updateResult->successful()) {
            return StepResult::buildFailed(
                "COMPOSER_UPDATE_FAILED: composer update failed after PHP version change.\n\n{$updateResult->output}",
            );
        }

        // Deterministic syntax-level migrations (readonly, constructor promotion, first-class
        // callable); the rest falls through to the follow-up phpstan-fix steps' LLM loop.
        $this->runRectorLevelSetPass($ctx);

        $buildCmd = $ctx->dockerBuildCommand !== '' ? $ctx->dockerBuildCommand : $ctx->buildCommand;

        if ($buildCmd !== '') {
            $buildResult = $this->ephemeralRetry->run(
                $ctx->workDir,
                $buildCmd,
                'PhpUpgradeStep',
                $ctx->composerCommand,
            );

            if (!$buildResult->successful()) {
                if ($this->isCheckBlockRepairableFailure($buildResult->output)) {
                    $this->logger->warning(
                        'PhpUpgradeStep: build failed only on phpcs/phpstan — continuing; the '
                        . 'php-upgrade-coding-standard and php-upgrade-phpstan-* steps fix them',
                    );
                } else {
                    return StepResult::buildFailed(
                        "DOCKER_BUILD_FAILED: Build command failed after PHP version upgrade.\n\n"
                        . $buildResult->output,
                    );
                }
            }
        }

        $changedFiles = $this->shell->getChangedFiles($ctx->workDir);

        $fileList = $changedFiles !== []
            ? implode("\n", array_map(fn (string $f) => "  {$f}", $changedFiles))
            : '  (none)';

        return StepResult::success(
            sprintf(
                "PHP upgrade to %s complete.\nFiles changed:\n%s\ncomposer update: OK\nBuild validation: OK",
                $ctx->targetPhpVersion,
                $fileList,
            ),
            $changedFiles,
        );
    }


    /**
     * Undoes the `extra.symfony.require` pin when the update no longer resolves under it. The pin is
     * predicted from an unpinned dry-run, where a component a root constraint holds back can stay a
     * major behind: `monolog/monolog ^2.9` kept monolog-bridge on 6.4 there,
     * while the `^7.4` pin then demanded bridge 7.4 and monolog 3. Moving that line is the Symfony
     * step's job, not the PHP upgrade's, so the repo keeps the line it runs today.
     */
    private function dropUnresolvableSymfonyPin(
        StepContext $ctx,
        string $composerPath,
        string $beforePin,
        string $updateArgs,
    ): void {
        if ((string) file_get_contents($composerPath) === $beforePin) {
            return;
        }
        $check = $this->runComposerCommand($ctx, "update {$updateArgs} --dry-run --no-interaction 2>&1");
        if ($check->successful()) {
            return;
        }
        file_put_contents($composerPath, $beforePin);
        $this->logger->warning(
            'PhpUpgradeStep: dropped the extra.symfony.require pin, the update does not resolve under it',
        );
    }

    /**
     * Whether a RoadRunner image bump stays on one release line (2025.1.15 → 2025.1.19). Moving to
     * another line (2025.x → 3.x) needs PHP packages this step doesn't touch, so RoadrunnerV3Step
     * owns it; bumping the binary alone would run it against the old worker packages.
     */
    public static function sameRoadRunnerLine(string $current, string $target): bool
    {
        return $current !== $target && explode('.', $current)[0] === explode('.', $target)[0];
    }

    private function isRoadRunnerDockerfile(string $content): bool
    {
        return str_contains($content, 'roadrunner-server/roadrunner')
            || str_contains($content, 'CMD ["rr"');
    }

    /** Pulls a version out of Dockerfile content; the regex must have exactly one group. */
    private function extractVersionFromDockerfile(string $content, string $pattern): ?string
    {
        if (!preg_match($pattern, $content, $matches)) {
            return null;
        }
        return $matches[1] !== '' ? $matches[1] : null;
    }


    private function readPhpConstraintFromComposer(string $composerContent): ?string
    {
        /** @var array<string, mixed>|null $data */
        $data = json_decode($composerContent, true);
        if (!is_array($data)) {
            return null;
        }
        $require = $data['require'] ?? [];
        if (!is_array($require)) {
            return null;
        }
        $value = $require['php'] ?? null;
        return is_string($value) ? $value : null;
    }

    private function updateComposerPhpConstraint(
        string $composerPath,
        string $composerContent,
        string $targetConstraint,
    ): void {
        /** @var array<string, mixed>|null $data */
        $data = json_decode($composerContent, true);
        if (!is_array($data)) {
            return;
        }

        if (isset($data['require']) && is_array($data['require'])) {
            /** @var array<string, mixed> $require */
            $require = $data['require'];
            $require['php'] = $targetConstraint;
            $data['require'] = $require;
        }

        file_put_contents(
            $composerPath,
            json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n",
        );
    }


    private function replaceDockerfilePhpVersion(
        string $content,
        string $currentVersion,
        string $targetVersion,
    ): string {
        return (string) preg_replace(
            '/^(FROM\s+php:)' . preg_quote($currentVersion, '/') . '(?:\.\d+)?(-(?:cli|apache|fpm)\b)/m',
            '${1}' . $targetVersion . '${2}',
            $content,
        );
    }

    private function replaceLibraryPhpVersionLines(
        string $content,
        string $currentVersion,
        string $targetVersion,
    ): string {
        return (string) preg_replace(
            '/^((?:ARG|ENV)\s+PHP_VERSION=)' . preg_quote($currentVersion, '/') . '\b/m',
            '${1}' . $targetVersion,
            $content,
        );
    }

    /** The Dockerfile with its extension installs in the standard layout ({@see PhpExtensionsDockerfile}). */
    private function normalizeExtensions(string $dockerfile): string
    {
        return PhpExtensionsDockerfile::normalize(
            $dockerfile,
            $this->targets->phpExtensionInstallerVersion(),
            $this->targets->phpBaseExtensions(),
        );
    }


    private function updateDockerComposeFiles(
        string $workDir,
        string $currentVersion,
        string $targetVersion,
        string $imageVersion,
    ): void {
        $patterns = ['docker-compose*.yml', 'docker-compose*.yaml'];
        $files = [];

        foreach ($patterns as $glob) {
            $found = glob($workDir . '/' . $glob);
            if (is_array($found)) {
                $files = array_merge($files, $found);
            }
        }

        foreach ($files as $filePath) {
            if (!is_file($filePath)) {
                continue;
            }

            $content = (string) file_get_contents($filePath);
            $original = $content;

            // PHP_VERSION: "X.Y", PHP_VERSION=X.Y, and inline php:X.Y-<variant> image references.
            $content = (string) preg_replace(
                '/^(\s*PHP_VERSION:\s*["\']?)' . preg_quote($currentVersion, '/') . '(["\']?\s*)$/m',
                '${1}' . $targetVersion . '${2}',
                $content,
            );

            $content = (string) preg_replace(
                '/^(\s*PHP_VERSION=)' . preg_quote($currentVersion, '/') . '(\s*)$/m',
                '${1}' . $targetVersion . '${2}',
                $content,
            );

            $content = (string) preg_replace(
                '/\bphp:' . preg_quote($currentVersion, '/') . '(?:\.\d+)?(-(?:cli|apache|fpm))\b/',
                'php:' . $imageVersion . '${1}',
                $content,
            );

            if ($content !== $original) {
                file_put_contents($filePath, $content);
                $this->logger->info('PhpUpgradeStep: updated docker-compose file', ['file' => $filePath]);
            }
        }
    }


    /**
     * Rector's PHP LevelSet for the target version over src/ and tests/, with each changed file
     * verified by phpstan error count and reverted via `git checkout` on a regression.
     */
    private function runRectorLevelSetPass(StepContext $ctx): void
    {
        if (!$this->rector->ensureInstalled($ctx)) {
            $this->logger->info('PhpUpgradeStep: rector unavailable, skipping LevelSet pass');
            return;
        }

        $setConstant = $this->resolveLevelSetConstant($ctx->targetPhpVersion);
        if ($setConstant === null) {
            $this->logger->info('PhpUpgradeStep: no LevelSetList constant for target PHP version', [
                'targetPhpVersion' => $ctx->targetPhpVersion,
            ]);
            return;
        }

        $paths = [];
        foreach (['src', 'tests'] as $dir) {
            if (is_dir($ctx->workDir . '/' . $dir)) {
                $paths[] = $dir;
            }
        }
        if ($paths === []) {
            return;
        }

        $configBody = sprintf(
            <<<'PHP'
use Rector\Config\RectorConfig;
use Rector\Set\ValueObject\LevelSetList;

return RectorConfig::configure()
    ->withSets([LevelSetList::%s])
    ->withImportNames(importShortClasses: false, removeUnusedImports: false);
PHP,
            $setConstant,
        );

        $result = $this->rector->run($ctx, $configBody, $paths);
        if (!$result->successful) {
            $this->logger->warning('PhpUpgradeStep: rector LevelSet pass failed', [
                'set_constant' => $setConstant,
                'output_tail'  => $this->tailRectorOutput($result->output),
            ]);
            return;
        }

        $changedPhpFiles = $this->findChangedPhpSourceFiles($ctx);
        if ($changedPhpFiles === []) {
            $this->logger->info('PhpUpgradeStep: rector LevelSet pass made no PHP file changes', [
                'set_constant' => $setConstant,
            ]);
            return;
        }

        $reverted = $this->verifyChangedFilesWithPhpstan($ctx, $changedPhpFiles);

        $this->logger->info('PhpUpgradeStep: rector LevelSet pass complete', [
            'set_constant'   => $setConstant,
            'files_changed'  => count($changedPhpFiles),
            'files_reverted' => $reverted,
        ]);
    }

    private function resolveLevelSetConstant(string $targetPhpVersion): ?string
    {
        if (!preg_match('/^(\d+)\.(\d+)/', $targetPhpVersion, $m)) {
            return null;
        }
        // e.g. UP_TO_PHP_84 for PHP 8.4.
        return sprintf('UP_TO_PHP_%d%d', (int) $m[1], (int) $m[2]);
    }

    /**
     * @return list<string>
     */
    private function findChangedPhpSourceFiles(StepContext $ctx): array
    {
        $all = $this->shell->getChangedFiles($ctx->workDir);
        $out = [];
        foreach ($all as $f) {
            if (str_ends_with($f, '.php') && (str_starts_with($f, 'src/') || str_starts_with($f, 'tests/'))) {
                $out[] = $f;
            }
        }
        return $out;
    }

    private function tailRectorOutput(string $output): string
    {
        return strlen($output) <= 800 ? $output : '...' . substr($output, -800);
    }
}
