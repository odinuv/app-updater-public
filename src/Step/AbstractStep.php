<?php

declare(strict_types=1);

namespace App\Step;

use App\Support\ComposerJson;
use App\Support\DockerfileValidator;
use App\Support\ShellResult;
use App\Support\ShellRunner;
use App\Support\StaleBaselinePruner;
use App\Support\SymfonyVersionLine;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

abstract class AbstractStep implements StepInterface
{
    /** @var list<string> Composer script names that invoke phpunit */
    protected const array PHPUNIT_SCRIPT_NAMES = ['phpunit', 'tests', 'test', 'paratest'];

    /** Files per phpstan run in {@see verifyChangedFilesWithPhpstan()}. */
    private const int VERIFY_BATCH_SIZE = 5;

    public function __construct(
        protected readonly ShellRunner $shell,
        #[Autowire(service: 'monolog.logger.agent')] protected readonly LoggerInterface $logger,
    ) {
    }

    protected function runComposerCommand(StepContext $ctx, string $args): ShellResult
    {
        return $this->shell->run($ctx->workDir, $ctx->composerCommand . ' ' . $args);
    }

    /**
     * Before a composer update that may move symfony/* across majors, pins Flex's
     * `extra.symfony.require` to the line framework-bundle can reach, when the update would
     * otherwise leave a mixed install ({@see SymfonyVersionLine}). A dry-run of the same update,
     * with any existing pin lifted, predicts the outcome: lifting it is what lets an old pin move
     * forward, so an existing pin is always re-set to the predicted line.
     *
     * No-op for a repo without symfony/flex (the pin is a Flex feature) or when the dry-run
     * fails — the real update then fails with the actual error.
     *
     * False, with composer.json restored and nothing pinned, when the pin would take locked
     * packages down a major ({@see SymfonyVersionLine::pinDowngrades()}): the line framework-bundle
     * can reach is held back by a cap the update can't lift, so the caller should not go ahead.
     */
    protected function pinSymfonyVersionLine(StepContext $ctx, string $updateArgs): bool
    {
        $composerPath = $ctx->workDir . '/composer.json';
        $composer = ComposerJson::read($composerPath);
        if ($composer->getRequirePackage('symfony/flex') === null
            && $composer->getRequireDevPackage('symfony/flex') === null
        ) {
            return true;
        }

        $originalJson = (string) file_get_contents($composerPath);
        $existingPin = $composer->getSymfonyRequire();
        if ($existingPin !== null) {
            $composer->setSymfonyRequire(null);
            $composer->write();
        }

        $dryRun = $this->runComposerCommand($ctx, "update {$updateArgs} --dry-run --no-interaction 2>&1");
        $lockPath = $ctx->workDir . '/composer.lock';
        $locked = file_exists($lockPath)
            ? SymfonyVersionLine::lockedVersions((string) file_get_contents($lockPath))
            : [];
        $predicted = SymfonyVersionLine::predictFromDryRun($locked, $dryRun->output);
        $pin = SymfonyVersionLine::pinFor($predicted);

        $needsPin = $existingPin !== null || SymfonyVersionLine::isMixed($predicted);
        if (!$dryRun->successful() || $pin === null || !$needsPin) {
            file_put_contents($composerPath, $originalJson);
            return true;
        }

        if (SymfonyVersionLine::pinDowngrades($locked, $pin)) {
            file_put_contents($composerPath, $originalJson);
            $this->logger->warning('not pinning extra.symfony.require: it would downgrade locked packages', [
                'pin' => $pin,
            ]);
            return false;
        }

        $composer->setSymfonyRequire($pin);
        $composer->write();
        $this->logger->info('pinned extra.symfony.require to framework-bundle\'s line', [
            'from' => $existingPin,
            'to'   => $pin,
        ]);
        return true;
    }

    /**
     * ` --with 'monolog/monolog:^<locked>'` for a `composer update` that may move transitive
     * dependencies, or '' when nothing locks monolog. Monolog majors belong to {@see MonologStep},
     * which migrates the app's handlers alongside the bump; any other update that lets composer
     * carry monolog 2 → 3 fatals cache:clear on those handlers,
     * with no step left to migrate them. MonologStep runs earlier, so it picks the move up on the next run.
     */
    protected function monologHoldArgs(StepContext $ctx): string
    {
        $lockPath = $ctx->workDir . '/composer.lock';
        $monolog = file_exists($lockPath)
            ? SymfonyVersionLine::lockedVersions((string) file_get_contents($lockPath))['monolog/monolog'] ?? null
            : null;

        return $monolog !== null
            ? ' --with ' . escapeshellarg('monolog/monolog:^' . ltrim($monolog, 'v'))
            : '';
    }

    /** The composer script that runs phpunit ("phpunit", "tests", …), derived from buildCommand. */
    protected function findPhpunitScriptName(StepContext $ctx): ?string
    {
        $composerPath = $ctx->workDir . '/composer.json';
        if (!file_exists($composerPath)) {
            return null;
        }
        $ciScriptName = $this->extractCiScriptName($ctx);
        if ($ciScriptName === null) {
            return null;
        }
        return $this->findPhpunitInScript(ComposerJson::read($composerPath), $ciScriptName);
    }

    /** @var array<string, string> workDir → git subdir prefix, memoised. */
    private array $subdirPrefixCache = [];

    /** workDir's path within its git repo — "libs/foo/" in a monorepo, "" at the repo root. */
    protected function repoSubdirPrefix(StepContext $ctx): string
    {
        if (!array_key_exists($ctx->workDir, $this->subdirPrefixCache)) {
            $res = $this->shell->run($ctx->workDir, 'git rev-parse --show-prefix');
            $this->subdirPrefixCache[$ctx->workDir] = $res->successful()
                ? str_replace('\\', '/', trim($res->output))
                : '';
        }
        return $this->subdirPrefixCache[$ctx->workDir];
    }

    /**
     * Normalises a tool-reported file path (phpcs/phpstan/phpunit output) to one relative to
     * workDir. The dev container mounts the repo ROOT at /code, so a monorepo library reports
     * /code/<subdir>/src/Foo.php — stripping only /code/ would double the subdir when the path
     * is joined back onto workDir.
     */
    protected function containerPathToRelative(StepContext $ctx, string $path): string
    {
        return self::relativizeReportedPath($path, $ctx->workDir, $this->repoSubdirPrefix($ctx));
    }

    /** Pure core of {@see containerPathToRelative}. */
    protected static function relativizeReportedPath(string $path, string $workDir, string $subdirPrefix): string
    {
        $path = str_replace('\\', '/', trim($path));
        $workDir = rtrim(str_replace('\\', '/', $workDir), '/');
        $subdirPrefix = trim(str_replace('\\', '/', $subdirPrefix), '/');
        $subdirPrefix = $subdirPrefix === '' ? '' : $subdirPrefix . '/';

        if ($workDir !== '' && str_starts_with($path, $workDir . '/')) {
            return substr($path, strlen($workDir) + 1);
        }

        if (str_starts_with($path, '/code/')) {
            $rel = substr($path, strlen('/code/'));
            if ($subdirPrefix !== '' && str_starts_with($rel, $subdirPrefix)) {
                $rel = substr($rel, strlen($subdirPrefix));
            }
            return $rel;
        }

        return ltrim($path, '/');
    }

    /**
     * Builds every named stage of the app's Dockerfile after the step changed it ({@see
     * DockerfileValidator}); a BuildFailed result when one doesn't build. Applications only: a
     * library's Dockerfile usually builds from the monorepo root, not workDir, so a workDir build
     * would fail for the wrong reason.
     */
    protected function validateDockerfile(StepContext $ctx, string $change): ?StepResult
    {
        if ($ctx->isLibrary || $ctx->dockerRuntime === null || !file_exists($ctx->workDir . '/Dockerfile')) {
            return null;
        }
        $error = DockerfileValidator::validate($this->shell, $ctx->workDir);

        return $error === null
            ? null
            : StepResult::buildFailed(
                sprintf("DOCKERFILE_INVALID: the Dockerfile no longer builds after %s.\n\n%s", $change, $error),
            );
    }

    /**
     * Keeps phpstan.neon.dist's baseline include in sync with whether a real baseline exists.
     * `--generate-baseline` writes NO file when there are zero errors, so an unconditional
     * include leaves a dangling reference that fails every later phpstan run with
     * "phpstan-baseline.neon is missing".
     */
    protected function syncBaselineInclude(StepContext $ctx, string $distNeonPath): void
    {
        StaleBaselinePruner::syncBaselineInclude($ctx->workDir, $distNeonPath);
    }

    /**
     * Builds the command that runs the phpunit script in the SAME environment as the build, by
     * swapping the CI-script token in `buildCommand` for the phpunit one:
     * `docker compose run --rm dev composer ci` → `… composer phpunit`.
     *
     * A repo with a host `composerCommand` but a dockerised `buildCommand` would otherwise run
     * phpunit on the host, where the test database doesn't exist. Host-only and keepalive builds
     * rewrite to exactly what `composerCommand . ' ' . $script` produced, which is also the
     * fallback when the build command can't be rewritten.
     */
    protected function buildPhpunitCommand(StepContext $ctx, string $phpunitScript): string
    {
        $ciScriptName = $this->extractCiScriptName($ctx);
        if ($ciScriptName !== null && $ctx->buildCommand !== '') {
            // Anchored on the standalone `composer` word, so a same-named service token is safe.
            $pattern = '/(\bcomposer\s+)' . preg_quote($ciScriptName, '/') . '(\s|$)/';
            $replaced = preg_replace($pattern, '${1}' . $phpunitScript . '${2}', $ctx->buildCommand, 1);
            if (is_string($replaced) && preg_match($pattern, $ctx->buildCommand) === 1) {
                return rtrim($replaced);
            }
        }
        return $ctx->composerCommand . ' ' . $phpunitScript;
    }

    private function extractCiScriptName(StepContext $ctx): ?string
    {
        // Common case: buildCommand is composerCommand plus the CI script name (+ args).
        $prefix = $ctx->composerCommand . ' ';
        if (str_starts_with($ctx->buildCommand, $prefix)) {
            $suffix = substr($ctx->buildCommand, strlen($prefix));
            $name = explode(' ', trim($suffix))[0];
            if ($name !== '') {
                return $name;
            }
        }

        // The build may wrap composer differently from composerCommand (host installs, docker
        // CI). Take the token after the standalone `composer` word — "docker compose" won't
        // match, \b requires the boundary.
        if (preg_match('/\bcomposer\s+(\S+)/', $ctx->buildCommand, $m) === 1) {
            return $m[1];
        }

        // A bare service/target invocation with no literal `composer` token — "docker compose
        // run --rm ci", whose entrypoint is `composer ci`. The script name is the trailing
        // token, accepted only if it names a real composer script so flags can't yield a bogus one.
        $composerPath = $ctx->workDir . '/composer.json';
        if (file_exists($composerPath)) {
            $composer = ComposerJson::read($composerPath);
            $tokens = preg_split('/\s+/', trim($ctx->buildCommand)) ?: [];
            for ($i = count($tokens) - 1; $i >= 0; $i--) {
                $token = $tokens[$i];
                if ($token === '' || str_starts_with($token, '-')) {
                    continue;
                }
                if ($composer->getScript($token) !== null) {
                    return $token;
                }
            }
        }

        return null;
    }

    /**
     * Resolves the composer script that ultimately runs phpunit, following `@`-references —
     * build scripts nest (`ci` → `@build` → `@phpunit`), so recurse until one of
     * {@see self::PHPUNIT_SCRIPT_NAMES} is reached.
     *
     * No cycle guard: a cyclic script set would never run under composer itself.
     */
    private function findPhpunitInScript(ComposerJson $composer, string $scriptName): ?string
    {
        if (in_array($scriptName, self::PHPUNIT_SCRIPT_NAMES, true)) {
            return $scriptName;
        }

        $script = $composer->getScript($scriptName);
        $entries = is_array($script) ? $script : (is_string($script) ? [$script] : []);

        foreach ($entries as $entry) {
            if (!is_string($entry)) {
                continue;
            }
            // "@phpunit --coverage" → "phpunit", "@build" → "build".
            $name = explode(' ', trim(ltrim($entry, '@')))[0];
            if ($name === '') {
                continue;
            }
            if (in_array($name, self::PHPUNIT_SCRIPT_NAMES, true)) {
                return $name;
            }
            // $name must name a real script; "@composer validate" / "@putenv X=Y" resolve to null.
            if (str_starts_with($entry, '@') && $composer->getScript($name) !== null) {
                $found = $this->findPhpunitInScript($composer, $name);
                if ($found !== null) {
                    return $found;
                }
            }
        }
        return null;
    }

    /**
     * Runs phpstan with JSON output for a single file, with the baseline swapped out in memory
     * (no .bak file to go stale if the process is killed). An empty list means "no errors";
     * null means the output couldn't be parsed and the caller should assume a regression.
     *
     * @return list<array{line: int, message: string, identifier: string}>|null
     */
    protected function getPhpstanJsonErrorsForFile(StepContext $ctx, string $relativePath): ?array
    {
        return $this->getPhpstanJsonErrorsForFiles($ctx, [$relativePath])[$relativePath] ?? null;
    }

    /**
     * {@see getPhpstanJsonErrorsForFile()} for several files in one phpstan run, keyed by the
     * given paths. Null when the output couldn't be parsed.
     *
     * @param non-empty-list<string> $relativePaths
     * @return array<string, list<array{line: int, message: string, identifier: string}>>|null
     */
    protected function getPhpstanJsonErrorsForFiles(StepContext $ctx, array $relativePaths): ?array
    {
        $baselinePath = $ctx->workDir . '/phpstan-baseline.neon';
        $baselineExists = file_exists($baselinePath);
        $originalBaselineContent = $baselineExists ? (string) file_get_contents($baselinePath) : null;

        if ($baselineExists) {
            file_put_contents($baselinePath, "parameters:\n    ignoreErrors: []\n");
        }

        try {
            $result = $this->shell->run($ctx->workDir, $this->buildPhpstanCommand($ctx, $relativePaths));
        } finally {
            if ($baselineExists && $originalBaselineContent !== null) {
                file_put_contents($baselinePath, $originalBaselineContent);
            }
        }

        $output = $result->output;

        // Composer may append "Script phpstan … returned with error code N" with no newline
        // separator, making the concatenated string invalid JSON.
        $output = (string) preg_replace('/Script phpstan[^\n]*/i', '', $output);

        $jsonStart = strpos($output, '{"totals"');
        if ($jsonStart === false) {
            return null;
        }

        // Loose shape on purpose: the is_int/is_string guards below are the real validation,
        // and a precise shape here would make phpstan call them redundant.
        /** @var array{files?: array<string, array{messages?: list<array<string, mixed>>}>}|null $data */
        $data = json_decode(substr($output, $jsonStart), true);
        if (!is_array($data)) {
            return null;
        }

        // Valid JSON, file absent from it — no errors. [] rather than null, so the caller can
        // tell that apart from a parse failure.
        $byPath = array_fill_keys($relativePaths, []);
        foreach ($relativePaths as $relativePath) {
            $normalised = str_replace('\\', '/', $relativePath);
            foreach ($data['files'] ?? [] as $filePath => $fileData) {
                if (!str_ends_with(str_replace('\\', '/', $filePath), $normalised)) {
                    continue;
                }
                foreach ($fileData['messages'] ?? [] as $msg) {
                    $byPath[$relativePath][] = [
                        'line' => is_int($msg['line'] ?? null) ? $msg['line'] : 0,
                        'message' => is_string($msg['message'] ?? null) ? $msg['message'] : '',
                        'identifier' => is_string($msg['identifier'] ?? null) ? $msg['identifier'] : '',
                    ];
                }
                break;
            }
        }

        return $byPath;
    }

    /**
     * The single-file phpstan invocation. The path is escaped: it arrives from
     * phpstan-baseline.neon (or a tool's reported output) and is data, not a command fragment,
     * so it must reach phpstan as exactly one argument — the same treatment the phpcs, phpunit
     * and `git checkout` calls in this class already give their paths.
     */
    protected function buildSingleFilePhpstanCommand(StepContext $ctx, string $relativePath): string
    {
        return $this->buildPhpstanCommand($ctx, [$relativePath]);
    }

    /** @param non-empty-list<string> $relativePaths */
    private function buildPhpstanCommand(StepContext $ctx, array $relativePaths): string
    {
        return sprintf(
            '%s phpstan -- --error-format=json --no-progress %s 2>&1',
            $ctx->composerCommand,
            implode(' ', array_map('escapeshellarg', $relativePaths)),
        );
    }

    /**
     * Total phpcs error+warning count for a single file. Null means "we don't know" (unparseable
     * output), NOT "no violations" — the caller should fall back to a binary `successful()` check.
     */
    protected function getPhpcsViolationCountForFile(StepContext $ctx, string $relativePath): ?int
    {
        $result = $this->shell->run(
            $ctx->workDir,
            sprintf(
                '%s exec phpcs -- --report=json --extensions=php %s 2>&1',
                $ctx->composerCommand,
                escapeshellarg($relativePath),
            ),
        );

        // `Script phpcs … returned with error code N` can follow the JSON with no newline.
        $output = (string) preg_replace('/Script phpcs[^\n]*/i', '', $result->output);

        $jsonStart = strpos($output, '{"totals"');
        if ($jsonStart === false) {
            return null;
        }

        // Loose shape on purpose — see getPhpstanJsonErrorsForFile.
        /** @var array<string, mixed>|null $data */
        $data = json_decode(substr($output, $jsonStart), true);
        if (!is_array($data) || !isset($data['totals']) || !is_array($data['totals'])) {
            return null;
        }

        $errors = is_int($data['totals']['errors'] ?? null) ? $data['totals']['errors'] : 0;
        $warnings = is_int($data['totals']['warnings'] ?? null) ? $data['totals']['warnings'] : 0;

        return $errors + $warnings;
    }

    /**
     * Compares pre- and post-edit phpstan error counts per file and reverts the regressions.
     * Pre-content comes from `git checkout HEAD -- <file>`, so the caller must not have
     * committed anything touching these files earlier in the same step.
     *
     * Files go through phpstan VERIFY_BATCH_SIZE at a time: one run on the HEAD versions, one on
     * the edited ones.
     *
     * @param list<string> $changedFiles Relative paths
     * @return int Files reverted
     */
    protected function verifyChangedFilesWithPhpstan(StepContext $ctx, array $changedFiles): int
    {
        $reverted = 0;
        $existing = array_values(array_filter(
            $changedFiles,
            fn (string $rel) => file_exists($ctx->workDir . '/' . $rel),
        ));
        foreach (array_chunk($existing, self::VERIFY_BATCH_SIZE) as $batch) {
            $postBytes = [];
            foreach ($batch as $rel) {
                $absPath = $ctx->workDir . '/' . $rel;
                $bytes = (string) file_get_contents($absPath);
                // Untracked / newly-created file — no HEAD content to verify against.
                if ($this->shell->run($ctx->workDir, 'git checkout HEAD -- ' . escapeshellarg($rel))->successful()) {
                    $postBytes[$rel] = $bytes;
                }
            }
            if ($postBytes === []) {
                continue;
            }
            $tracked = array_keys($postBytes);

            $preErrors = $this->getPhpstanJsonErrorsForFiles($ctx, $tracked);
            foreach ($postBytes as $rel => $bytes) {
                file_put_contents($ctx->workDir . '/' . $rel, $bytes);
            }
            $postErrors = $this->getPhpstanJsonErrorsForFiles($ctx, $tracked);

            foreach ($tracked as $rel) {
                $preCount = isset($preErrors[$rel]) ? count($preErrors[$rel]) : null;
                if ($postErrors !== null) {
                    $postCount = count($postErrors[$rel] ?? []);
                } else {
                    $single = count($tracked) > 1 ? $this->getPhpstanJsonErrorsForFile($ctx, $rel) : null;
                    $postCount = $single === null ? null : count($single);
                }

                $regressed = $postCount === null || ($preCount !== null && $postCount > $preCount);
                if (!$regressed) {
                    continue;
                }

                $this->shell->run($ctx->workDir, 'git checkout HEAD -- ' . escapeshellarg($rel));
                $this->logger->warning('AbstractStep: edit raised phpstan errors, reverting file', [
                    'file'       => $rel,
                    'pre_count'  => $preCount,
                    'post_count' => $postCount,
                ]);
                $reverted++;
            }
        }
        return $reverted;
    }

    /**
     * True when the build failed only on phpcs or phpstan, which the step's `<module>-*` check
     * block repairs — php-upgrade's Rector LevelSet pass commonly leaves a long line or a new
     * typed error, and halting there would be premature. Tests and infection failures stay fatal.
     *
     * `composer ci` stops at the first failing script and names it as "… handling the <event>
     * event returned with error code N", so the event names the failing check.
     */
    protected function isCheckBlockRepairableFailure(string $output): bool
    {
        if (preg_match('/handling the (?:tests|infection) event returned with error/i', $output)) {
            return false;
        }
        return preg_match('/handling the (?:phpcs|phpstan) event returned with error/i', $output) === 1;
    }
}
