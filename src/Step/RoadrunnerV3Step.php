<?php

declare(strict_types=1);

namespace App\Step;

use App\Support\AppNamespace;
use App\Support\ComposerJson;
use App\Support\ConstraintPolicy;
use App\Support\EphemeralBuildRetry;
use App\Support\ShellRunner;
use App\Support\SymfonyVersionLine;
use App\Support\TargetVersions;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Moves an app already on RoadRunner from `runtime/roadrunner-symfony-nyholm` to RoadRunner v3,
 * the way keboola/symfony-skeleton#35 moved the skeleton. The package caps
 * `spiral/roadrunner-http` at 3.x while RoadRunner v3 needs 4.x, so php-upgrade's full update
 * otherwise downgrades RoadRunner as soon as a dependency moves to `roadrunner/api-dto`
 *
 * The runtime moves into the app: the skeleton's `src/Roadrunner/Runtime.php` and `Runner.php`
 * are copied with the skeleton's tests for them (`skeletonTestsToCopy()`), every reference to the
 * package's runtime class points at `App\Roadrunner\Runtime`,
 * and the package is replaced by the direct dependencies from `config/targets/php.yaml`. In each
 * `.rr*.yaml` that still named the old runtime, `http.middleware` is reversed, because v3 runs
 * it left to right; files the roadrunner step just copied from the skeleton are already in v3
 * order. The Dockerfile's RoadRunner image moves to the skeleton's tag, which php-upgrade leaves
 * alone across release lines so the binary never runs ahead of these packages.
 *
 * Deterministic, no LLM. A resolution or build failure puts every touched file back and reports
 * `NothingToDo`, so a later run retries once the dependency that blocked it has moved; a build
 * failing only on phpcs or phpstan is left to the `roadrunner-v3-*` check block.
 */
final class RoadrunnerV3Step extends AbstractStep
{
    private const string OLD_PACKAGE = 'runtime/roadrunner-symfony-nyholm';
    private const string OLD_RUNTIME = 'Runtime\RoadRunnerSymfonyNyholm\Runtime';
    private const string NEW_RUNTIME = 'App\Roadrunner\Runtime';
    private const array RUNTIME_FILES = ['src/Roadrunner/Runtime.php', 'src/Roadrunner/Runner.php'];
    private const array RUNTIME_TESTS = [
        'tests/Roadrunner/LogsHandlerFactoryTest.php',
        'tests/Roadrunner/RoadrunnerLogsHandlerTest.php',
        'tests/Roadrunner/RunnerTest.php',
    ];
    private const string RR_IMAGE_PATTERN = '/(ghcr\.io\/roadrunner-server\/roadrunner:)([\w.\-]+)/';

    public function __construct(
        ShellRunner $shell,
        #[Autowire(service: 'monolog.logger.agent')] LoggerInterface $logger,
        private readonly EphemeralBuildRetry $ephemeralRetry,
        private readonly TargetVersions $targetVersions,
    ) {
        parent::__construct($shell, $logger);
    }

    public function run(StepContext $ctx): StepResult
    {
        if ($ctx->isLibrary) {
            return StepResult::prerequisiteFailed('IS_LIBRARY is true. RoadRunner only runs applications.');
        }

        $composerPath = $ctx->workDir . '/composer.json';
        $lockPath = $ctx->workDir . '/composer.lock';
        if (!file_exists($composerPath) || !file_exists($lockPath)) {
            return StepResult::prerequisiteFailed('composer.json or composer.lock not found in WORK_DIR.');
        }

        $composer = ComposerJson::read($composerPath);
        $ns = AppNamespace::ofComposerJson((string) file_get_contents($composerPath));
        $newRuntime = $ns->rewrite(self::NEW_RUNTIME);
        if ($composer->getRequirePackage(self::OLD_PACKAGE) === null) {
            return StepResult::nothingToDo(self::OLD_PACKAGE . ' is not required. Nothing to migrate.');
        }

        $runtimeFiles = [];
        foreach (self::RUNTIME_FILES as $rel) {
            $source = $ctx->skeletonPath . '/' . $rel;
            if ($ctx->skeletonPath === '' || !file_exists($source)) {
                return StepResult::prerequisiteFailed(sprintf(
                    'The skeleton has no %s. Pass a --skeleton-path checkout that includes '
                    . 'keboola/symfony-skeleton#35 (the in-app RoadRunner v3 runtime).',
                    $rel,
                ));
            }
            $runtimeFiles[$rel] = $ns->rewrite((string) file_get_contents($source));
        }

        /** @var array<string, string> $originals path => content before this step */
        $originals = [
            $composerPath => (string) file_get_contents($composerPath),
            $lockPath     => (string) file_get_contents($lockPath),
        ];
        /** @var list<string> $created */
        $created = [];

        $updateTargets = $this->rewriteComposerJson($composer, $originals[$lockPath]);
        $update = $this->runComposerCommand($ctx, sprintf(
            'update %s --with-all-dependencies --no-interaction 2>&1',
            implode(' ', array_map('escapeshellarg', $updateTargets)),
        ));
        if (!$update->successful()) {
            $this->restore($ctx, $originals, $created);
            return StepResult::nothingToDo(sprintf(
                "RoadRunner v3 packages did not resolve; reverted. A later run retries.\n\n%s",
                $this->tail($update->output),
            ));
        }

        foreach ($runtimeFiles as $rel => $content) {
            $path = $ctx->workDir . '/' . $rel;
            if (file_exists($path)) {
                $originals[$path] = (string) file_get_contents($path);
            } else {
                $created[] = $path;
                if (!is_dir(dirname($path))) {
                    mkdir(dirname($path), 0o755, true);
                }
            }
            file_put_contents($path, $content);
        }

        foreach (self::skeletonTestsToCopy($ctx->skeletonPath, $ctx->workDir, $ns) as $rel => $content) {
            $content = $ns->rewrite($content);
            $path = $ctx->workDir . '/' . $rel;
            $created[] = $path;
            if (!is_dir(dirname($path))) {
                mkdir(dirname($path), 0o755, true);
            }
            file_put_contents($path, $content);
        }

        $renamed = $this->filesNamingOldRuntime($ctx);
        $this->logger->info('RoadrunnerV3Step: pointing at ' . $newRuntime, ['files' => $renamed]);
        foreach ($renamed as $path) {
            $original = (string) file_get_contents($path);
            $originals[$path] = $original;
            $updated = self::replaceRuntimeClass($original, $ns);
            if (preg_match('/\.rr[\w.\-]*\.ya?ml$/', $path) === 1) {
                $updated = self::reverseHttpMiddleware($updated);
            }
            file_put_contents($path, $updated);
        }

        $dockerfilePath = $ctx->workDir . '/Dockerfile';
        $skeletonTag = preg_match(self::RR_IMAGE_PATTERN, $ctx->skeletonDockerfileContent, $m) === 1 ? $m[2] : null;
        if ($skeletonTag !== null && file_exists($dockerfilePath)) {
            $dockerfile = (string) file_get_contents($dockerfilePath);
            $updated = (string) preg_replace(self::RR_IMAGE_PATTERN, '${1}' . $skeletonTag, $dockerfile);
            // The skeleton's sync comment names the package v3 renamed.
            $updated = str_replace('spiral/roadrunner version', 'roadrunner/roadrunner version', $updated);
            if ($updated !== $dockerfile) {
                $originals[$dockerfilePath] = $dockerfile;
                file_put_contents($dockerfilePath, $updated);
                $invalid = $this->validateDockerfile($ctx, 'the RoadRunner v3 image bump');
                if ($invalid !== null) {
                    $this->restore($ctx, $originals, $created);
                    return $invalid;
                }
            }
        }

        if ($ctx->buildCommand !== '') {
            $build = $this->ephemeralRetry->run(
                $ctx->workDir,
                $ctx->buildCommand,
                'RoadrunnerV3Step',
                $ctx->composerCommand,
            );
            if (!$build->successful() && !$this->isCheckBlockRepairableFailure($build->output)) {
                $this->restore($ctx, $originals, $created);
                return StepResult::nothingToDo(sprintf(
                    "The build failed after the RoadRunner v3 migration; reverted.\n\n%s",
                    $this->tail($build->output),
                ));
            }
        }

        $changedFiles = $this->shell->getChangedFiles($ctx->workDir);

        return StepResult::success(
            sprintf(
                "Migrated from %s to RoadRunner v3 with the runtime in %s.\nFiles changed:\n  %s",
                self::OLD_PACKAGE,
                $newRuntime,
                implode("\n  ", $changedFiles),
            ),
            $changedFiles,
        );
    }

    /**
     * The skeleton's tests for the runtime and logs handler, [relativePath => content], for an app
     * with a `tests/` dir. They are written against the v3 dependencies this step installs, so
     * they come here rather than with the files the roadrunner step copies. A test the app already
     * has is its own and stays.
     *
     * A test comes only when the class it covers is the skeleton's own, as the app has it now: the
     * runtime this step just copied, or a handler the roadrunner step copied.
     *
     * @return array<string, string>
     */
    public static function skeletonTestsToCopy(
        string $skeletonPath,
        string $workDir,
        AppNamespace $ns = new AppNamespace(),
    ): array {
        if ($skeletonPath === '' || !is_dir($workDir . '/tests')) {
            return [];
        }
        $tests = [];
        foreach (self::RUNTIME_TESTS as $rel) {
            if (!file_exists($skeletonPath . '/' . $rel) || file_exists($workDir . '/' . $rel)) {
                continue;
            }
            $subject = 'src/' . substr($rel, strlen('tests/'), -strlen('Test.php')) . '.php';
            if (!self::matchesSkeleton($skeletonPath . '/' . $subject, $workDir . '/' . $subject, $ns)) {
                continue;
            }
            $tests[$rel] = (string) file_get_contents($skeletonPath . '/' . $rel);
        }

        return $tests;
    }

    private static function matchesSkeleton(string $skeletonFile, string $appFile, AppNamespace $ns): bool
    {
        if (!file_exists($skeletonFile) || !file_exists($appFile)) {
            return false;
        }
        $normalize = static fn (string $c): string => str_replace("\r\n", "\n", $c);

        return $normalize((string) file_get_contents($appFile))
            === $normalize($ns->rewrite((string) file_get_contents($skeletonFile)));
    }

    /**
     * Points `Runtime\RoadRunnerSymfonyNyholm\Runtime` at `App\Roadrunner\Runtime`, in its plain
     * and its backslash-escaped (double-quoted YAML) spelling. A file in `App\Roadrunner` — the
     * skeleton's LogsHandlerFactory — gets its now-redundant import dropped instead.
     */
    public static function replaceRuntimeClass(string $content, AppNamespace $ns = new AppNamespace()): string
    {
        $newRuntime = $ns->rewrite(self::NEW_RUNTIME);
        $escaped = str_replace('\\', '\\\\', self::OLD_RUNTIME);
        $content = str_replace(
            [$escaped, self::OLD_RUNTIME],
            [str_replace('\\', '\\\\', $newRuntime), $newRuntime],
            $content,
        );

        $runtimeNamespace = preg_quote(substr($newRuntime, 0, (int) strrpos($newRuntime, '\\')), '/');
        if (preg_match('/^namespace\s+' . $runtimeNamespace . '\s*;/m', $content) === 1) {
            $content = (string) preg_replace(
                '/^use\s+' . preg_quote($newRuntime, '/') . '\s*;\R/m',
                '',
                $content,
            );
        }

        return $content;
    }

    /**
     * Reverses the inline `middleware: [...]` list in the top-level `http:` section: RoadRunner
     * v3 runs it left to right, v2025 ran it right to left.
     */
    public static function reverseHttpMiddleware(string $yaml): string
    {
        $lines = preg_split('/(?<=\n)/', $yaml) ?: [];
        $inHttp = false;
        foreach ($lines as $i => $line) {
            if (preg_match('/^\S/', $line) === 1) {
                $inHttp = preg_match('/^http\s*:/', $line) === 1;
                continue;
            }
            if (!$inHttp) {
                continue;
            }
            $lines[$i] = (string) preg_replace_callback(
                '/^(\s+middleware:\s*\[)([^\]]*)(\])/',
                static function (array $m): string {
                    $items = array_map('trim', explode(',', $m[2]));
                    return $m[1] . implode(', ', array_reverse($items)) . $m[3];
                },
                $line,
            );
        }

        return implode('', $lines);
    }

    /**
     * Swaps the package for the php.yaml dependencies and returns what `composer update` must
     * touch. psr-http-message-bridge follows the locked Symfony minor rather than a fixed major,
     * and not the app's own constraint, which may predate ConstraintPolicy.
     *
     * @return list<string>
     */
    private function rewriteComposerJson(ComposerJson $composer, string $lockJson): array
    {
        $composer->removeRequirePackage(self::OLD_PACKAGE);

        $packages = $this->targetVersions->roadrunnerV3Packages();
        $kernel = SymfonyVersionLine::lockedVersions($lockJson)['symfony/http-kernel'] ?? '';
        if (preg_match('/^v?(\d+)\.(\d+)/', $kernel, $m) === 1) {
            $packages['symfony/psr-http-message-bridge'] = "^{$m[1]}.{$m[2]}";
        }

        foreach ($packages as $package => $constraint) {
            $current = $composer->getRequirePackage($package);
            // A floor the app already set higher stays; the policy forbids lowering it.
            if ($current === null || $this->raisesFloor($current, $constraint)) {
                $composer->setRequirePackage($package, $constraint);
            }
        }
        $composer->sortRequireIfConfigured();
        $composer->write();

        $this->logger->info('RoadrunnerV3Step: composer.json rewritten', ['packages' => $packages]);

        return [self::OLD_PACKAGE, 'spiral/*', 'roadrunner/*', 'roadrunner-php/*', ...array_keys($packages)];
    }

    private function raisesFloor(string $current, string $proposed): bool
    {
        return $current !== $proposed && ConstraintPolicy::isMonotonic($current, $proposed);
    }

    /**
     * Tracked files outside vendor/ that name the old runtime class: the `.rr*.yaml` env, the
     * LogsHandlerFactory check, its test, a `.env` default.
     *
     * @return list<string>
     */
    private function filesNamingOldRuntime(StepContext $ctx): array
    {
        $listing = $this->shell->run($ctx->workDir, 'git ls-files -z');
        $paths = [];
        foreach (explode("\0", $listing->output) as $rel) {
            if ($rel === '' || str_starts_with($rel, 'vendor/')) {
                continue;
            }
            $path = $ctx->workDir . '/' . $rel;
            if (!is_file($path)) {
                continue;
            }
            // Either spelling of the class, plain or backslash-escaped.
            if (str_contains((string) file_get_contents($path), 'RoadRunnerSymfonyNyholm')) {
                $paths[] = $path;
            }
        }

        return $paths;
    }

    /**
     * @param array<string, string> $originals
     * @param list<string>          $created
     */
    private function restore(StepContext $ctx, array $originals, array $created): void
    {
        foreach ($originals as $path => $content) {
            file_put_contents($path, $content);
        }
        foreach ($created as $path) {
            @unlink($path);
        }
        $this->runComposerCommand($ctx, 'install --no-interaction 2>&1');
    }

    private function tail(string $output): string
    {
        $lines = preg_split('/\R/', rtrim($output)) ?: [];
        return implode("\n", array_slice($lines, -40));
    }
}
