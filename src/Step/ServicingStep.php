<?php

declare(strict_types=1);

namespace App\Step;

use App\Agent\CodeFixerAgent;
use App\Support\ShellRunner;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;
use Throwable;

/**
 * Updates the repo's "servicing" configuration — the Docker Compose service and CI workflow
 * that build and run this library — to the target PHP version, via a narrow LLM edit.
 *
 * `PhpUpgradeStep`'s regex patcher covers the application shape: a `PHP_VERSION:` arg or a
 * `php:X.Y-cli` tag in a compose file next to the Dockerfile. It cannot cover the
 * monorepo-subdir library, where the compose file sits at the git root outside workDir, the
 * service often carries no PHP version of its own (riding a shared `<<: *dev` anchor whose
 * default must stay put for every other library), and the CI workflow pins the service by name.
 * Those edits are structural and shape-dependent, hence the model.
 *
 * Git-root files are reported as workDir-relative paths so the normal commit flow stages them.
 * Every edit must parse as YAML and, for a compose file, keep the same set of top-level service
 * names — a guard against the model dropping or renaming a sibling library's service.
 */
final class ServicingStep extends AbstractStep
{
    public function __construct(
        ShellRunner $shell,
        #[Autowire(service: 'monolog.logger.agent')] LoggerInterface $logger,
        private readonly CodeFixerAgent $codeFixer,
    ) {
        parent::__construct($shell, $logger);
    }

    public function run(StepContext $ctx): StepResult
    {
        if ($ctx->targetPhpVersion === '') {
            return StepResult::prerequisiteFailed(
                'TARGET_PHP_VERSION is empty. Pass --target-php-version to use this step.',
            );
        }

        $rootResult = $this->shell->run($ctx->workDir, 'git rev-parse --show-toplevel');
        if (!$rootResult->successful()) {
            return StepResult::prerequisiteFailed('Not a git checkout; cannot locate servicing files.');
        }
        $root = trim($rootResult->output);
        if ($root === '' || !is_dir($root)) {
            return StepResult::prerequisiteFailed('Could not resolve the git root.');
        }

        $prefixResult = $this->shell->run($ctx->workDir, 'git rev-parse --show-prefix');
        $prefix = $prefixResult->successful() ? trim($prefixResult->output, "/ \t\n\r") : '';

        $relPaths = $this->findServicingRelPaths($root, $prefix);
        if ($relPaths === []) {
            return StepResult::nothingToDo('No docker-compose or workflow servicing files found.');
        }

        $changed = [];
        $composeChanged = false;
        foreach ($relPaths as $rel) {
            $abs = $root . '/' . $rel;
            $original = (string) file_get_contents($abs);

            // So the agent can tell whether a `build.args.PHP_VERSION` would be consumed at all:
            // a Dockerfile hardcoding `FROM php:8.2-…` has no such knob, and adding the arg
            // anyway is a dead no-op.
            $dockerfiles = $this->isComposeFile($rel)
                ? $this->collectComposeDockerfiles($abs, $original)
                : '';

            try {
                $updated = $this->codeFixer->updateServicingPhpVersion(
                    $rel,
                    $original,
                    $prefix,
                    $ctx->targetPhpVersion,
                    $dockerfiles,
                );
            } catch (Throwable $e) {
                $this->logger->warning('ServicingStep: LLM call failed for servicing file', [
                    'file'  => $rel,
                    'error' => $e->getMessage(),
                ]);
                continue;
            }

            if ($updated === '' || $updated === $original) {
                continue;
            }

            if (!$this->isAcceptableEdit($rel, $original, $updated)) {
                $this->logger->warning('ServicingStep: rejected unsafe servicing edit', ['file' => $rel]);
                continue;
            }

            file_put_contents($abs, $updated);
            $changed[] = $this->workDirRelativePath($prefix, $rel);
            $composeChanged = $composeChanged || $this->isComposeFile($rel);
            $this->logger->info('ServicingStep: updated servicing file', ['file' => $rel]);
        }

        if ($changed === []) {
            return StepResult::nothingToDo(sprintf(
                'Servicing config already targets PHP %s (or no safe edit was produced).',
                $ctx->targetPhpVersion,
            ));
        }

        // Rebuild so php-upgrade's composer update and every later test step run on the target
        // PHP, not the version the container booted with. A failure here is non-fatal — it
        // resurfaces loudly at php-upgrade as a platform mismatch.
        if ($composeChanged && $ctx->dockerRuntime !== null) {
            try {
                $ctx->dockerRuntime->rebuild();
            } catch (Throwable $e) {
                $this->logger->warning(
                    'ServicingStep: dev container rebuild failed; later steps may run on the old PHP',
                    ['error' => $e->getMessage()],
                );
            }
        }

        $fileList = implode("\n", array_map(static fn (string $f): string => "  {$f}", $changed));

        return StepResult::success(
            sprintf("Updated servicing config to PHP %s.\nFiles changed:\n%s", $ctx->targetPhpVersion, $fileList),
            $changed,
        );
    }

    /**
     * Servicing files at the git root: the Compose file(s) plus the workflow(s) that mention
     * this library. Returns paths relative to the git root.
     *
     * @return list<string>
     */
    public function findServicingRelPaths(string $root, string $prefix): array
    {
        $rels = [];

        foreach (['docker-compose.yml', 'docker-compose.yaml', 'compose.yml', 'compose.yaml'] as $name) {
            if (file_exists($root . '/' . $name)) {
                $rels[] = $name;
            }
        }

        foreach ($this->findRelevantWorkflows($root, $prefix) as $abs) {
            $rels[] = '.github/workflows/' . basename($abs);
        }

        return $rels;
    }

    /**
     * Workflow files whose name or content mentions the library's directory — the lib CI
     * workflow (`lib-blitzschmiede.yml`) is the one pinning the build's PHP. [] when nothing matches,
     * so we never rewrite every workflow in the monorepo.
     *
     * @return list<string>
     */
    private function findRelevantWorkflows(string $root, string $prefix): array
    {
        $dir = $root . '/.github/workflows';
        if (!is_dir($dir) || $prefix === '') {
            return [];
        }

        $all = array_merge((array) glob($dir . '/*.yml'), (array) glob($dir . '/*.yaml'));
        /** @var list<string> $all */
        $all = array_values(array_filter($all, 'is_string'));

        $needle = basename($prefix);

        return array_values(array_filter(
            $all,
            static fn (string $wf): bool => str_contains(basename($wf), $needle)
                || str_contains((string) file_get_contents($wf), $needle),
        ));
    }

    /**
     * Valid YAML, and for a Compose file the same set of top-level service names — so the model
     * can't drop or rename a sibling library's service in the shared file.
     */
    public function isAcceptableEdit(string $relPath, string $original, string $updated): bool
    {
        try {
            $parsedNew = Yaml::parse($updated);
        } catch (ParseException) {
            return false;
        }

        if (!$this->isComposeFile($relPath)) {
            return true;
        }

        try {
            $parsedOld = Yaml::parse($original);
        } catch (ParseException) {
            // Original didn't parse, so there is nothing to compare against.
            return true;
        }

        return $this->serviceNames($parsedOld) === $this->serviceNames($parsedNew);
    }

    private function isComposeFile(string $relPath): bool
    {
        $base = basename($relPath);
        return str_starts_with($base, 'docker-compose.') || str_starts_with($base, 'compose.');
    }

    /**
     * The Dockerfile(s) the compose services build from, as a labelled concatenation, or '' when
     * none are found. A service's build config resolves to `<compose-dir>/<context>/<dockerfile>`,
     * defaulting to `.` and `Dockerfile`.
     */
    public function collectComposeDockerfiles(string $composeAbsPath, string $composeContent): string
    {
        try {
            $parsed = Yaml::parse($composeContent);
        } catch (ParseException) {
            return '';
        }
        if (!is_array($parsed) || !isset($parsed['services']) || !is_array($parsed['services'])) {
            return '';
        }

        $composeDir = dirname($composeAbsPath);
        $seen = [];
        $sections = [];

        foreach ($parsed['services'] as $service) {
            if (!is_array($service) || !isset($service['build'])) {
                continue;
            }
            $build = $service['build'];
            if (is_string($build)) {
                $context = $build;
                $dockerfile = 'Dockerfile';
            } elseif (is_array($build)) {
                $context = is_string($build['context'] ?? null) ? $build['context'] : '.';
                $dockerfile = is_string($build['dockerfile'] ?? null) ? $build['dockerfile'] : 'Dockerfile';
            } else {
                continue;
            }

            $canonical = realpath($composeDir . '/' . $context . '/' . $dockerfile);
            if ($canonical === false || isset($seen[$canonical])) {
                continue;
            }
            $seen[$canonical] = true;

            $content = @file_get_contents($canonical);
            if (!is_string($content) || $content === '') {
                continue;
            }

            $display = trim($context . '/' . $dockerfile, '/');
            $sections[] = sprintf("=== %s ===\n%s", $display, $content);
        }

        return implode("\n\n", $sections);
    }

    /**
     * Sorted top-level service names from a parsed compose document, or null when there is no
     * services map (so two "no services" docs compare equal).
     *
     * @return list<string>|null
     */
    private function serviceNames(mixed $parsed): ?array
    {
        if (!is_array($parsed) || !isset($parsed['services']) || !is_array($parsed['services'])) {
            return null;
        }
        $names = array_map('strval', array_keys($parsed['services']));
        sort($names);
        return $names;
    }

    /**
     * A git-root-relative servicing path made relative to workDir, so the commit flow can
     * `git add` it: unchanged at the repo root, `../../<rel>` from `libs/blitzschmiede`.
     */
    public function workDirRelativePath(string $prefix, string $rootRelPath): string
    {
        $prefix = trim($prefix, '/');
        if ($prefix === '') {
            return $rootRelPath;
        }
        $depth = substr_count($prefix, '/') + 1;
        return str_repeat('../', $depth) . $rootRelPath;
    }
}
