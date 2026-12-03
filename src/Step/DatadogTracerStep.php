<?php

declare(strict_types=1);

namespace App\Step;

use App\Support\EphemeralBuildRetry;
use App\Support\ShellRunner;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;
use Throwable;

/**
 * Upgrades the Datadog PHP tracer (`ENV DD_PHP_TRACER_VERSION=…` in the Dockerfile)
 * to the skeleton's version, and keeps the tracer out of the test suite's way.
 *
 * Its own step so a tracer upgrade — which changes what production logs carry — is its own
 * commit, and so it runs before php-upgrade: an old tracer may not build on the target PHP.
 *
 * Tracer 1.x injects trace ids into every Monolog record's context, which breaks a test
 * asserting an exact log context through Monolog's `TestHandler`.
 */
final class DatadogTracerStep extends AbstractStep
{
    private const string VERSION_PATTERN = '/^((?:ARG|ENV)\s+DD_PHP_TRACER_VERSION=)([\d.]+)/m';

    private const string LOGS_INJECTION_VAR = 'DD_LOGS_INJECTION';

    /** @var list<string> */
    private const array COMPOSE_FILES = ['docker-compose.yml', 'docker-compose.yaml', 'compose.yml', 'compose.yaml'];

    public function __construct(
        ShellRunner $shell,
        #[Autowire(service: 'monolog.logger.agent')] LoggerInterface $logger,
        private readonly EphemeralBuildRetry $ephemeralRetry,
    ) {
        parent::__construct($shell, $logger);
    }

    public function run(StepContext $ctx): StepResult
    {
        $dockerfilePath = $ctx->workDir . '/Dockerfile';
        if (!file_exists($dockerfilePath)) {
            return StepResult::nothingToDo('No Dockerfile.');
        }
        $dockerfile = (string) file_get_contents($dockerfilePath);
        $current = $this->tracerVersion($dockerfile);
        if ($current === null) {
            return StepResult::nothingToDo('The Dockerfile installs no Datadog tracer.');
        }

        $target = $this->tracerVersion($ctx->skeletonDockerfileContent);
        $bumped = $target !== null && version_compare($target, $current, '>');
        if ($bumped) {
            file_put_contents($dockerfilePath, $this->withTracerVersion($dockerfile, (string) $target));
            $this->logger->info('DatadogTracerStep: upgraded tracer', ['from' => $current, 'to' => $target]);
            $invalid = $this->validateDockerfile($ctx, "the Datadog tracer {$target} upgrade");
            if ($invalid !== null) {
                return $invalid;
            }
        }

        $composeChanged = false;
        foreach (self::COMPOSE_FILES as $name) {
            $path = $ctx->workDir . '/' . $name;
            if (!file_exists($path)) {
                continue;
            }
            $yaml = (string) file_get_contents($path);
            $updated = $this->withLogsInjectionDisabled($yaml, $ctx->dockerRuntime?->service());
            if ($updated !== $yaml) {
                file_put_contents($path, $updated);
                $composeChanged = true;
                $this->logger->info('DatadogTracerStep: disabled tracer log injection in test services', [
                    'file' => $name,
                ]);
            }
        }

        if (!$bumped && !$composeChanged) {
            return StepResult::nothingToDo(sprintf(
                'Datadog tracer %s is current and log injection is already off in the test services.',
                $current,
            ));
        }

        // A new image for the tracer; a restarted container for the compose env, which a running
        // keepalive only picks up when it's recreated.
        if ($ctx->dockerRuntime !== null) {
            try {
                $ctx->dockerRuntime->rebuild();
            } catch (Throwable $e) {
                return StepResult::buildFailed(
                    "DOCKER_REBUILD_FAILED: dev container did not build after the Datadog tracer change.\n\n"
                    . $e->getMessage(),
                );
            }
        }

        $buildCmd = $ctx->dockerBuildCommand !== '' ? $ctx->dockerBuildCommand : $ctx->buildCommand;
        if ($buildCmd !== '') {
            $build = $this->ephemeralRetry->run($ctx->workDir, $buildCmd, 'DatadogTracerStep', $ctx->composerCommand);
            if (!$build->successful()) {
                return StepResult::buildFailed(
                    "BUILD_FAILED: Build failed after the Datadog tracer change.\n\n{$build->output}",
                );
            }
        }

        return StepResult::success(
            $bumped
                ? sprintf('Datadog tracer upgraded %s → %s.', $current, $target)
                : 'Disabled Datadog tracer log injection in the test services.',
            $this->shell->getChangedFiles($ctx->workDir),
        );
    }

    public function tracerVersion(string $dockerfile): ?string
    {
        return preg_match(self::VERSION_PATTERN, $dockerfile, $m) === 1 ? $m[2] : null;
    }

    public function withTracerVersion(string $dockerfile, string $version): string
    {
        return (string) preg_replace(self::VERSION_PATTERN, '${1}' . $version, $dockerfile, 1);
    }

    /**
     * Adds `DD_LOGS_INJECTION: 0` to each test service's `environment` — as the block's last
     * entry, in its map or `- KEY=value` list form — or a new `environment` block at the end of
     * a service that has none. Text-level, so the file's formatting and comments survive; the
     * YAML parse only picks the services and double-checks the result, which is discarded
     * (original returned) if it no longer parses or misses a service. $keepaliveService, the one
     * the pipeline runs the tests in, counts as a test service even when it publishes ports.
     */
    public function withLogsInjectionDisabled(string $yaml, ?string $keepaliveService = null): string
    {
        try {
            $parsed = Yaml::parse($yaml);
        } catch (ParseException) {
            return $yaml;
        }
        $services = is_array($parsed) && is_array($parsed['services'] ?? null) ? $parsed['services'] : [];

        $targets = [];
        foreach ($services as $name => $service) {
            if (is_string($name) && is_array($service)
                && ($this->isTestService($service) || $name === $keepaliveService)
                && !$this->declaresLogsInjection($service['environment'] ?? null)
            ) {
                $targets[$name] = $service['environment'] ?? null;
            }
        }
        if ($targets === []) {
            return $yaml;
        }

        $lines = preg_split('/\R/', $yaml) ?: [];
        // Bottom-up, so inserting into one service doesn't shift the lines of those above it.
        foreach (array_reverse($targets, true) as $name => $environment) {
            $lines = $this->insertIntoService($lines, $name, $environment);
        }
        $updated = implode("\n", $lines);

        try {
            $check = Yaml::parse($updated);
        } catch (ParseException) {
            return $yaml;
        }
        $checkServices = is_array($check) && is_array($check['services'] ?? null) ? $check['services'] : [];
        foreach (array_keys($targets) as $name) {
            $service = $checkServices[$name] ?? null;
            if (!is_array($service) || !$this->declaresLogsInjection($service['environment'] ?? null)) {
                return $yaml;
            }
        }
        return $updated;
    }

    /** @param array<mixed> $service */
    private function isTestService(array $service): bool
    {
        return isset($service['build']) && !isset($service['ports']);
    }

    private function declaresLogsInjection(mixed $environment): bool
    {
        if (!is_array($environment)) {
            return false;
        }
        if (array_key_exists(self::LOGS_INJECTION_VAR, $environment)) {
            return true;
        }
        foreach ($environment as $entry) {
            if (is_string($entry) && preg_match('/^' . self::LOGS_INJECTION_VAR . '(=|$)/', $entry) === 1) {
                return true;
            }
        }
        return false;
    }

    /**
     * @param list<string> $lines
     * @return list<string>
     */
    private function insertIntoService(array $lines, string $name, mixed $environment): array
    {
        $servicesLine = $this->findKeyLine($lines, 'services', 0, count($lines), '');
        if ($servicesLine === null) {
            return $lines;
        }
        $servicesEnd = $this->blockEnd($lines, $servicesLine, '');
        $serviceIndent = $this->firstChildIndent($lines, $servicesLine, $servicesEnd);
        $start = $serviceIndent === null
            ? null
            : $this->findKeyLine($lines, $name, $servicesLine + 1, $servicesEnd, $serviceIndent);
        if ($serviceIndent === null || $start === null) {
            return $lines;
        }
        $end = $this->blockEnd($lines, $start, $serviceIndent);

        $childIndent = $this->firstChildIndent($lines, $start, $end) ?? $serviceIndent . '  ';
        $envLine = $this->findKeyLine($lines, 'environment', $start + 1, $end, $childIndent);
        if ($envLine === null) {
            $unit = substr($childIndent, strlen($serviceIndent));
            array_splice($lines, $end, 0, [
                $childIndent . 'environment:',
                $childIndent . $unit . self::LOGS_INJECTION_VAR . ': 0',
            ]);
            return $lines;
        }

        $envIndent = $this->indentOf($lines[$envLine]);
        $envEnd = $this->blockEnd($lines, $envLine, $envIndent);
        $entryIndent = $this->firstChildIndent($lines, $envLine, $envEnd)
            ?? $envIndent . substr($envIndent, strlen($serviceIndent));
        $isList = is_array($environment) && array_is_list($environment) && $environment !== [];
        $entry = $isList
            ? $entryIndent . '- ' . self::LOGS_INJECTION_VAR . '=0'
            : $entryIndent . self::LOGS_INJECTION_VAR . ': 0';
        array_splice($lines, $envEnd, 0, [$entry]);
        return $lines;
    }

    /**
     * First line in [$from, $to) that is exactly `$key:` at exactly $indent.
     *
     * @param list<string> $lines
     */
    private function findKeyLine(array $lines, string $key, int $from, int $to, string $indent): ?int
    {
        $pattern = '/^' . preg_quote($indent, '/') . preg_quote($key, '/') . ':\s*(#.*)?$/';
        for ($i = $from; $i < $to; $i++) {
            if (preg_match($pattern, $lines[$i]) === 1) {
                return $i;
            }
        }
        return null;
    }

    /**
     * Index just past the last non-blank line nested under the line at $start.
     *
     * @param list<string> $lines
     */
    private function blockEnd(array $lines, int $start, string $indent): int
    {
        $end = $start + 1;
        for ($i = $start + 1, $n = count($lines); $i < $n; $i++) {
            if (trim($lines[$i]) === '') {
                continue;
            }
            if (strlen($this->indentOf($lines[$i])) <= strlen($indent)) {
                break;
            }
            $end = $i + 1;
        }
        return $end;
    }

    /** @param list<string> $lines */
    private function firstChildIndent(array $lines, int $start, int $end): ?string
    {
        for ($i = $start + 1; $i < $end; $i++) {
            if (trim($lines[$i]) !== '' && !str_starts_with(ltrim($lines[$i]), '#')) {
                return $this->indentOf($lines[$i]);
            }
        }
        return null;
    }

    private function indentOf(string $line): string
    {
        return (string) substr($line, 0, strlen($line) - strlen(ltrim($line, ' ')));
    }
}
