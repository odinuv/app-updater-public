<?php

declare(strict_types=1);

namespace App\Step;

use App\Support\ComposerJson;
use App\Support\ComposerUpgradeTrial;
use App\Support\EphemeralBuildRetry;
use App\Support\ShellRunner;
use App\Support\SymfonyVersionLine;
use Psr\Log\LoggerInterface;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Upgrades a direct `monolog/monolog` dependency to its latest major, and on the 2 → 3 move
 * migrates the code that implements Monolog's record API. A transitive monolog 2 is adopted as a
 * direct requirement when the app's own code implements that API ({@see adoptionFloor()}).
 *
 * Its own step, before `symfony`, because a root `monolog/monolog ^2` caps the whole Symfony
 * line: `symfony/monolog-bridge` 7.x needs monolog 3, so Symfony upgrade
 * resolved without moving anything. `update-remaining` would bump it too, but only at the end
 * and batched with every other straggler.
 *
 * Monolog 3 passes a `LogRecord` object where 2 passed an array. The migration is deterministic
 * and limited to files that reference `Monolog\`:
 *  - the record-taking methods of handlers, processors and formatters are retyped
 *    (`write(array $record)` → `write(LogRecord $record)`, a processor's `: array` →
 *    `: LogRecord`) — the old signature fails as incompatible the moment the class loads;
 *  - in src/, record keys become properties (`$record['message']` → `$record->message`,
 *    `['level']` → `->level->value`), which also makes `extra` writes persist;
 *  - closures typed `array $record` (TestHandler callbacks) are retyped. Their array reads keep
 *    working through LogRecord's BC `ArrayAccess`, which returns `level` as the int it was, so
 *    assertions comparing it to `Logger::WARNING` keep their meaning.
 * `Logger::DEBUG`-style constants still exist in Monolog 3 and are left alone.
 *
 * A build that still fails beyond PHPStan (which the check block fixes) puts composer.json, the
 * lock, vendor and the migrated files back and reports `NothingToDo` with the failure: custom
 * Monolog code this can't migrate needs a person, and shouldn't cost the rest of the run.
 */
final class MonologStep extends AbstractStep
{
    private const string PACKAGE = 'monolog/monolog';

    /** Methods whose record parameter Monolog 3 types as LogRecord. */
    private const array RECORD_METHODS = ['write', 'handle', 'isHandling', 'format', 'processRecord', '__invoke'];

    /** Methods that also return the record (processors). */
    private const array RECORD_RETURNING_METHODS = ['processRecord', '__invoke'];

    /** Monolog 2 record keys and their LogRecord equivalents. */
    private const array RECORD_KEYS = [
        'message'    => '->message',
        'context'    => '->context',
        'channel'    => '->channel',
        'datetime'   => '->datetime',
        'extra'      => '->extra',
        'formatted'  => '->formatted',
        'level'      => '->level->value',
        'level_name' => '->level->getName()',
    ];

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
        $composerPath = $ctx->workDir . '/composer.json';
        if (!file_exists($composerPath)) {
            return StepResult::prerequisiteFailed('composer.json not found in WORK_DIR.');
        }

        $composer = ComposerJson::read($composerPath);
        $isDev = false;
        $currentConstraint = $composer->getRequirePackage(self::PACKAGE);
        if ($currentConstraint === null) {
            $currentConstraint = $composer->getRequireDevPackage(self::PACKAGE);
            $isDev = $currentConstraint !== null;
        }
        $notDirect = 'monolog/monolog is not a direct dependency; the package that brings it in owns its version.';
        $lockPath = $ctx->workDir . '/composer.lock';
        if (!file_exists($lockPath)) {
            if ($currentConstraint === null) {
                return StepResult::nothingToDo($notDirect);
            }
            return StepResult::prerequisiteFailed('composer.lock not found. Run "composer install" first.');
        }
        $composerBefore = (string) file_get_contents($composerPath);
        $lockBefore = (string) file_get_contents($lockPath);
        $lockedBefore = SymfonyVersionLine::lockedVersions($lockBefore)[self::PACKAGE] ?? null;
        if ($lockedBefore === null) {
            if ($currentConstraint === null) {
                return StepResult::nothingToDo($notDirect);
            }
            return StepResult::prerequisiteFailed(
                'monolog/monolog is not present in composer.lock. Run "composer install" first.',
            );
        }

        $adopted = false;
        if ($currentConstraint === null) {
            $currentConstraint = $this->adoptionFloor($ctx->workDir, $lockedBefore);
            if ($currentConstraint === null) {
                return StepResult::nothingToDo($notDirect);
            }
            $adopted = true;
        }

        $showResult = $this->runComposerCommand($ctx, 'show monolog/monolog --all 2>&1');
        $latest = $this->parseLatestStableVersion($showResult->output);
        if ($latest === null) {
            return StepResult::nothingToDo(
                "Could not determine the latest stable monolog/monolog; left unchanged.\n\n{$showResult->output}",
            );
        }

        $constraints = $this->trial->descendingMajorConstraints($latest, $currentConstraint);
        if ($constraints === []) {
            return StepResult::nothingToDo("monolog/monolog already at the latest major ({$latest}).");
        }

        $attempts = [];
        foreach ($constraints as $constraint) {
            $attempts[] = [
                'label'   => $constraint,
                'apply'   => function () use ($composerPath, $constraint, $isDev): void {
                    $c = ComposerJson::read($composerPath);
                    if ($isDev) {
                        $c->setRequireDevPackage(self::PACKAGE, $constraint);
                    } else {
                        $c->setRequirePackage(self::PACKAGE, $constraint);
                    }
                    $c->write();
                },
                'command' => sprintf(
                    'require%s %s --with-all-dependencies --no-interaction 2>&1',
                    $isDev ? ' --dev' : '',
                    escapeshellarg(self::PACKAGE . ':' . $constraint),
                ),
            ];
        }

        $trial = $this->trial->attempt($ctx, $attempts, 'MonologStep');
        if (!$trial->resolved) {
            $tried = implode(', ', array_map(static fn (array $f): string => $f['label'], $trial->failedTrials));
            return StepResult::nothingToDo(
                "monolog/monolog not upgraded — no candidate constraint resolved (tried: {$tried}). "
                . 'Left unchanged; a later run retries. See monolog.log for the composer detail.',
            );
        }

        $lockedAfter = SymfonyVersionLine::lockedVersions((string) file_get_contents($lockPath))[self::PACKAGE]
            ?? $lockedBefore;
        $migrated = [];
        if ($this->major($lockedBefore) < 3 && $this->major($lockedAfter) >= 3) {
            $migrated = $this->migrateFiles($ctx->workDir);
        }

        $this->logger->info('MonologStep: upgraded', [
            'from'     => $lockedBefore,
            'to'       => $lockedAfter,
            'migrated' => array_keys($migrated),
        ]);

        $build = $this->ephemeralRetry->run($ctx->workDir, $ctx->buildCommand, 'MonologStep', $ctx->composerCommand);
        if (!$build->successful() && !$this->isPhpstanOnlyFailure($build->output)) {
            file_put_contents($composerPath, $composerBefore);
            file_put_contents($lockPath, $lockBefore);
            foreach ($migrated as $path => $original) {
                file_put_contents($path, $original);
            }
            $this->runComposerCommand($ctx, 'install --no-interaction 2>&1');

            return StepResult::nothingToDo(sprintf(
                'monolog/monolog %s → %s resolved, but the build failed after the upgrade; reverted. '
                . "Custom Monolog code likely needs a manual migration to the Monolog 3 API.\n\n%s",
                $lockedBefore,
                $lockedAfter,
                $this->tail($build->output),
            ));
        }

        $changedFiles = $this->shell->getChangedFiles($ctx->workDir);

        return StepResult::success(
            sprintf(
                'monolog/monolog upgraded %s → %s.%s%s',
                $lockedBefore,
                $lockedAfter,
                $adopted ? "\nAdded as a direct dependency: the app's own code implements Monolog's record API." : '',
                $migrated === [] ? '' : "\nMigrated to the Monolog 3 record API:\n  "
                    . implode("\n  ", array_map(
                        fn (string $p): string => $this->relative($ctx->workDir, $p),
                        array_keys($migrated),
                    )),
            ),
            $changedFiles,
        );
    }

    /**
     * The floor to treat a transitive monolog/monolog as required at — `^{locked major}.0` — when
     * it is locked below 3 and the app's own code implements the record API the 2 → 3 move breaks
     * (handlers, processors, formatters, record-typed test callbacks). Null otherwise: the package
     * that brings monolog in then owns its version.
     *
     * Without this, the first later `--with-all-dependencies` update that lets composer pick
     * monolog 3 fatals the app at class load, with no step left to migrate it.
     */
    public function adoptionFloor(string $workDir, string $lockedVersion): ?string
    {
        $major = $this->major($lockedVersion);
        if ($major >= 3) {
            return null;
        }
        foreach ($this->phpFiles($workDir) as [$path, $inSrc]) {
            $original = (string) file_get_contents($path);
            if ($this->migrateRecordApi($original, $inSrc) !== $original) {
                return sprintf('^%d.0', $major);
            }
        }
        return null;
    }

    /**
     * Rewrites every PHP file under src/ and tests/ that references Monolog.
     *
     * @return array<string, string> path => original content, for each file changed
     */
    private function migrateFiles(string $workDir): array
    {
        $originals = [];
        foreach ($this->phpFiles($workDir) as [$path, $inSrc]) {
            $original = (string) file_get_contents($path);
            $updated = $this->migrateRecordApi($original, $inSrc);
            if ($updated !== $original) {
                file_put_contents($path, $updated);
                $originals[$path] = $original;
            }
        }

        return $originals;
    }

    /**
     * PHP files under src/ and tests/, each with whether it is under src/.
     *
     * @return iterable<array{string, bool}>
     */
    private function phpFiles(string $workDir): iterable
    {
        foreach (['src', 'tests'] as $dir) {
            $root = $workDir . '/' . $dir;
            if (!is_dir($root)) {
                continue;
            }
            /** @var SplFileInfo $file */
            foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root)) as $file) {
                if ($file->isFile() && $file->getExtension() === 'php') {
                    yield [$file->getPathname(), $dir === 'src'];
                }
            }
        }
    }

    /**
     * Monolog 2 → 3 record-API rewrite of one file; the content unchanged when it doesn't
     * reference Monolog. $toProperties converts record keys to LogRecord properties.
     */
    public function migrateRecordApi(string $content, bool $toProperties): string
    {
        if (!str_contains($content, 'Monolog\\')) {
            return $content;
        }

        $methods = implode('|', self::RECORD_METHODS);
        $returning = implode('|', self::RECORD_RETURNING_METHODS);
        $variables = [];

        // A processor returns the record: `(array $record): array` → `(LogRecord $record): LogRecord`.
        $content = (string) preg_replace_callback(
            '/(function\s+(?:' . $returning . ')\s*\(\s*)array(\s+\$(\w+)\s*\)\s*:\s*)array\b/',
            static function (array $m) use (&$variables): string {
                $variables[$m[3]] = true;
                return $m[1] . 'LogRecord' . $m[2] . 'LogRecord';
            },
            $content,
        );
        $content = (string) preg_replace_callback(
            '/(function\s+(?:' . $methods . ')\s*\(\s*)array(\s+\$(\w+)\b)/',
            static function (array $m) use (&$variables): string {
                $variables[$m[3]] = true;
                return $m[1] . 'LogRecord' . $m[2];
            },
            $content,
        );
        // Closures handed a record, e.g. TestHandler::hasRecordThatPasses() callbacks.
        $content = (string) preg_replace(
            '/\b(function|fn)(\s*\(\s*)array(\s+\$record\b)/',
            '$1$2LogRecord$3',
            $content,
        );

        if ($toProperties) {
            foreach (array_keys($variables) as $variable) {
                foreach (self::RECORD_KEYS as $key => $property) {
                    $content = (string) preg_replace(
                        '/\$' . preg_quote($variable, '/') . '\[\s*([\'"])' . $key . '\1\s*\]/',
                        '$' . $variable . $property,
                        $content,
                    );
                }
            }
        }

        return str_contains($content, 'LogRecord') ? $this->ensureLogRecordImport($content) : $content;
    }

    private function ensureLogRecordImport(string $content): string
    {
        if (preg_match('/^use\s+Monolog\\\\LogRecord\s*;/m', $content) === 1) {
            return $content;
        }
        // In sorted position among the top-level class imports — the keboola standard's
        // alphabetically-sorted-uses sniff fails the build on an appended one (
        // `Monolog\LogRecord` after `RoadRunner\Logger\Logger`), and MonologStep reverts the whole
        // upgrade on a build failure. Else after the namespace declaration.
        if (preg_match_all('/^use\s+(?!function\s|const\s)([^;\n]+);\n/m', $content, $m, PREG_OFFSET_CAPTURE) > 0) {
            foreach ($m[1] as $i => [$name]) {
                $imported = (string) preg_replace('/\s+as\s+\w+$/i', '', trim($name));
                if (self::compareImports('Monolog\\LogRecord', $imported) < 0) {
                    $at = $m[0][$i][1];
                    return substr($content, 0, $at) . "use Monolog\\LogRecord;\n" . substr($content, $at);
                }
            }
            [$statement, $offset] = $m[0][count($m[0]) - 1];
            $at = $offset + strlen($statement);
            return substr($content, 0, $at) . "use Monolog\\LogRecord;\n" . substr($content, $at);
        }
        if (preg_match('/^namespace\s+[^;]+;\n/m', $content, $ns, PREG_OFFSET_CAPTURE) === 1) {
            $at = $ns[0][1] + strlen($ns[0][0]);
            return substr($content, 0, $at) . "\nuse Monolog\\LogRecord;\n" . substr($content, $at);
        }

        return $content;
    }

    /**
     * Slevomat's AlphabeticallySortedUses order (its default, case-insensitive): segment by
     * segment, a name that is a prefix of the other first.
     */
    private static function compareImports(string $a, string $b): int
    {
        $aParts = explode('\\', ltrim($a, '\\'));
        $bParts = explode('\\', ltrim($b, '\\'));
        $common = min(count($aParts), count($bParts));
        for ($i = 0; $i < $common; $i++) {
            $cmp = strcasecmp($aParts[$i], $bParts[$i]);
            if ($cmp !== 0) {
                return $cmp;
            }
        }
        return count($aParts) <=> count($bParts);
    }

    private function major(string $version): int
    {
        return (int) explode('.', ltrim($version, 'v'))[0];
    }

    private function relative(string $workDir, string $path): string
    {
        $prefix = rtrim(str_replace('\\', '/', $workDir), '/') . '/';
        $path = str_replace('\\', '/', $path);
        return str_starts_with($path, $prefix) ? substr($path, strlen($prefix)) : $path;
    }

    private function tail(string $output): string
    {
        $lines = preg_split('/\R/', rtrim($output)) ?: [];
        return implode("\n", array_slice($lines, -40));
    }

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

    /** Highest stable version from the `versions` line of `composer show --all`. */
    private function parseLatestStableVersion(string $output): ?string
    {
        if (!preg_match('/^versions\s*:\s*(.+)$/mi', $output, $m)) {
            return null;
        }

        $stable = [];
        foreach (array_map('trim', explode(',', $m[1])) as $v) {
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
}
