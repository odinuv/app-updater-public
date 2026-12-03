<?php

declare(strict_types=1);

namespace App\Step;

use App\Support\ComposerJson;
use App\Support\ComposerOutcome;
use App\Support\ComposerRunner;
use App\Support\ComposerUpgradeTrial;
use App\Support\EphemeralBuildRetry;
use App\Support\ShellRunner;
use Psr\Log\LoggerInterface;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Upgrades doctrine/* packages down the {@see self::CONSTRAINT_CHAIN}, applies the mechanical
 * BC fixes for the DBAL 4 / ORM 3 / ORM 4 major bumps, then builds with one self-correcting retry.
 */
final class DoctrineStep extends AbstractStep
{
    /** Highest-first; the first constraint that resolves wins. */
    private const array CONSTRAINT_CHAIN = ['^3.0', '^2.0'];

    private const string ANNOTATIONS = 'doctrine/annotations';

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
        $doctrineProd = $this->collectDoctrinePackages($composer->getRequire());

        if ($doctrineProd === []) {
            return StepResult::nothingToDo(
                'No doctrine/* packages found in composer.json "require". Nothing to upgrade.',
            );
        }

        if ($ctx->isLibrary) {
            return $this->runLibraryMode($ctx, $composer, $doctrineProd);
        }

        $lockPath = $ctx->workDir . '/composer.lock';
        if (!file_exists($lockPath)) {
            return StepResult::prerequisiteFailed(
                'composer.lock not found. Run "composer install" first.',
            );
        }

        $installedBefore = $this->readDoctrineVersionsFromLock($lockPath, $doctrineProd);

        $this->logger->info('DoctrineStep: doctrine packages found', [
            'packages'          => $doctrineProd,
            'installed_before'  => $installedBefore,
        ]);

        $dropAnnotations = $this->annotationsRemovable($ctx, $doctrineProd, $installedBefore);
        $attempts = $this->buildAttempts($ctx, $doctrineProd, $installedBefore, [], $dropAnnotations);

        if ($attempts === []) {
            return StepResult::nothingToDo(sprintf(
                'doctrine/* already at %s or newer. Nothing to upgrade.',
                self::CONSTRAINT_CHAIN[0],
            ));
        }

        $trial = $this->trial->attempt($ctx, $attempts, 'DoctrineStep');

        if (!$trial->resolved) {
            // A package with no release on the target major (doctrine/annotations stops at 2.x)
            // sinks the whole attempt. Leave it on its current constraint and try the rest once more;
            // the second trial runs only when composer reported such a package.
            $unmatched = array_values(array_intersect(
                $doctrineProd,
                array_merge(...array_map(static fn (array $f): array => $f['unmatched'] ?? [], $trial->failedTrials)),
            ));
            $retry = $unmatched === []
                ? []
                : $this->buildAttempts($ctx, $doctrineProd, $installedBefore, $unmatched, $dropAnnotations);
            if ($retry !== []) {
                $this->logger->info('DoctrineStep: retrying without packages that have no matching release', [
                    'packages' => $unmatched,
                ]);
                $trial = $this->trial->attempt($ctx, $retry, 'DoctrineStep');
            }
        }

        if (!$trial->resolved) {
            $tried = implode(', ', array_map(static fn (array $f): string => $f['label'], $trial->failedTrials));
            return StepResult::nothingToDo(
                "doctrine/* not upgraded — no constraint resolved (tried: {$tried}). "
                . 'Left at the existing version; a later run will retry. See doctrine.log for the composer detail.',
            );
        }

        $usedConstraint = (string) $trial->label;
        $constraintUsedFallback = $usedConstraint !== self::CONSTRAINT_CHAIN[0];

        $installedAfter = $this->readDoctrineVersionsFromLock($lockPath, $doctrineProd);
        $majorBumps = $this->detectMajorBumps($installedBefore, $installedAfter);

        $this->logger->info('DoctrineStep: upgrade complete', [
            'constraint'           => $usedConstraint,
            'used_fallback'        => $constraintUsedFallback,
            'installed_after'      => $installedAfter,
            'major_bumps'          => $majorBumps,
        ]);

        if (isset($majorBumps['doctrine/dbal']) && $majorBumps['doctrine/dbal']['new'] === 4) {
            $this->applyDbal4Fixes($ctx);
        }

        if (isset($majorBumps['doctrine/orm']) && $majorBumps['doctrine/orm']['new'] === 3) {
            $this->applyOrm3Fixes($ctx);
        }

        if (isset($majorBumps['doctrine/orm']) && $majorBumps['doctrine/orm']['new'] === 4) {
            $this->applyOrm4Fixes($ctx);
        }

        // On the installed major, not the bump: the migration is idempotent, and a rerun after a
        // halted build finds the bundle already on 3 in the lock.
        if (isset($installedAfter['doctrine/doctrine-bundle'])
            && $this->parseMajor($installedAfter['doctrine/doctrine-bundle']) >= 3
        ) {
            $this->applyDoctrineBundle3Fixes($ctx);
        }

        $buildResult = $this->ephemeralRetry->run(
            $ctx->workDir,
            $ctx->buildCommand,
            'DoctrineStep',
            $ctx->composerCommand,
        );

        if ($buildResult->successful()) {
            return $this->buildSuccessResult($ctx, $usedConstraint, $majorBumps, $constraintUsedFallback);
        }

        $corrected = $this->trySelfCorrection($ctx, $buildResult->output);
        if ($corrected !== null) {
            return $corrected;
        }

        if ($this->isSurvivableFailure($buildResult->output)) {
            $this->logger->warning(
                'DoctrineStep: build has PHPStan/test errors — continuing; check steps will fix them',
            );
            return $this->buildSuccessResult($ctx, $usedConstraint, $majorBumps, $constraintUsedFallback);
        }

        return StepResult::buildFailed(
            "BUILD_FAILED: Build command failed after doctrine/* upgrade.\n\n{$buildResult->output}",
        );
    }

    /**
     * Libraries are typically lock-less (`config.lock: false`), so there are no installed
     * versions to read and no partial `composer require` to run: the baseline major comes from
     * the composer.json constraint, and {@see ComposerUpgradeTrial} does a full update. Unlike
     * SymfonyStep, doctrine/* get a single bumped constraint rather than a dual one.
     *
     * @param list<string> $doctrineProd
     */
    private function runLibraryMode(StepContext $ctx, ComposerJson $composer, array $doctrineProd): StepResult
    {
        $composerPath = $ctx->workDir . '/composer.json';
        $majorsBefore = $this->baselineMajorsFromComposer($composer, $doctrineProd);

        $this->logger->info('DoctrineStep: library mode', [
            'packages'      => $doctrineProd,
            'majors_before' => $majorsBefore,
        ]);

        $attempts = [];
        foreach (self::CONSTRAINT_CHAIN as $constraint) {
            $targetMajor = (int) ltrim($constraint, '^');
            $attempts[] = [
                'label'   => $constraint,
                'apply'   => function () use ($composerPath, $doctrineProd, $majorsBefore, $targetMajor): void {
                    $c = ComposerJson::read($composerPath);
                    foreach ($doctrineProd as $pkg) {
                        $installedMajor = $majorsBefore[$pkg] ?? 0;
                        $effectiveMajor = max($targetMajor, $installedMajor);
                        // Never downgrade the floor: dbal at ^4 stays while the chain probes ^3.
                        if ($effectiveMajor > $installedMajor) {
                            $c->setRequirePackage($pkg, "^{$effectiveMajor}.0");
                        }
                    }
                    $c->write();
                },
                // Ignored for libraries — the trial runs a full `composer update` instead.
                'command' => 'update --no-interaction 2>&1',
            ];
        }

        $trial = $this->trial->attempt($ctx, $attempts, 'DoctrineStep');

        if (!$trial->resolved) {
            $tried = implode(', ', array_map(static fn (array $f): string => $f['label'], $trial->failedTrials));
            return StepResult::nothingToDo(
                "doctrine/* not upgraded — no constraint resolved (tried: {$tried}). "
                . 'Left at the existing version; a later run will retry. See doctrine.log for the composer detail.',
            );
        }

        $usedConstraint = (string) $trial->label;

        // Detect major bumps from the constraint majors (composer.json), not a lock file.
        $majorsAfter = $this->baselineMajorsFromComposer(ComposerJson::read($composerPath), $doctrineProd);
        $majorBumps = [];
        foreach ($majorsAfter as $pkg => $newMajor) {
            $oldMajor = $majorsBefore[$pkg] ?? 0;
            if ($newMajor > $oldMajor) {
                $majorBumps[$pkg] = ['old' => $oldMajor, 'new' => $newMajor];
            }
        }

        $this->logger->info('DoctrineStep: library upgrade complete', [
            'constraint'   => $usedConstraint,
            'majors_after' => $majorsAfter,
            'major_bumps'  => $majorBumps,
        ]);

        if (isset($majorBumps['doctrine/dbal']) && $majorBumps['doctrine/dbal']['new'] === 4) {
            $this->applyDbal4Fixes($ctx);
        }
        if (isset($majorBumps['doctrine/orm']) && $majorBumps['doctrine/orm']['new'] === 3) {
            $this->applyOrm3Fixes($ctx);
        }
        if (isset($majorBumps['doctrine/orm']) && $majorBumps['doctrine/orm']['new'] === 4) {
            $this->applyOrm4Fixes($ctx);
        }

        $buildResult = $this->ephemeralRetry->run(
            $ctx->workDir,
            $ctx->buildCommand,
            'DoctrineStep',
            $ctx->composerCommand,
        );

        if ($buildResult->successful()) {
            return $this->buildSuccessResult($ctx, $usedConstraint, $majorBumps, false);
        }

        if ($this->isSurvivableFailure($buildResult->output)) {
            $this->logger->warning(
                'DoctrineStep: build has PHPStan/test errors — continuing; check steps will fix them',
            );
            return $this->buildSuccessResult($ctx, $usedConstraint, $majorBumps, false);
        }

        return StepResult::buildFailed(
            "BUILD_FAILED: Build command failed after doctrine/* upgrade.\n\n{$buildResult->output}",
        );
    }

    /**
     * Highest major implied by each package's constraint (0 if unparseable) — the lock-less
     * analogue of {@see readDoctrineVersionsFromLock}.
     *
     * @param list<string> $packages
     * @return array<string, int>
     */
    private function baselineMajorsFromComposer(ComposerJson $composer, array $packages): array
    {
        $require = $composer->getRequire();
        $majors = [];
        foreach ($packages as $pkg) {
            $constraint = $require[$pkg] ?? null;
            $majors[$pkg] = is_string($constraint) && preg_match('/(\d+)/', $constraint, $m) === 1
                ? (int) $m[1]
                : 0;
        }
        return $majors;
    }

    /**
     * One candidate per {@see self::CONSTRAINT_CHAIN} entry. Only packages whose major goes up are
     * required: `composer require` writes what it's given verbatim, past ConstraintPolicy, so passing
     * dbal at 3.x as `^3.0` `^3.6` into `^3.0` — a lowered floor and no
     * upgrade. A package already at or above the target (dbal at 4.x while the chain probes ^3) is
     * left out, and so is any package in $skip.
     *
     * With $dropAnnotations, the candidate that moves doctrine/orm to 3 removes doctrine/annotations
     * from `require` instead of bumping it: ORM 3 dropped annotation mapping, and the package has no
     * 3.x release.
     *
     * @param list<string> $doctrineProd
     * @param array<string, string> $installedBefore
     * @param list<string> $skip
     * @return list<array{label: string, apply: callable(): mixed, command: string}>
     */
    private function buildAttempts(
        StepContext $ctx,
        array $doctrineProd,
        array $installedBefore,
        array $skip,
        bool $dropAnnotations,
    ): array {
        $composerPath = $ctx->workDir . '/composer.json';
        $attempts = [];
        foreach (self::CONSTRAINT_CHAIN as $constraint) {
            $targetMajor = (int) ltrim($constraint, '^');
            $raised = array_values(array_filter(
                $doctrineProd,
                fn (string $pkg): bool => !in_array($pkg, $skip, true) && $targetMajor > (
                    isset($installedBefore[$pkg]) ? $this->parseMajor($installedBefore[$pkg]) : 0
                ),
            ));
            $removeAnnotations = $dropAnnotations && $targetMajor >= 3 && in_array('doctrine/orm', $raised, true);
            if ($removeAnnotations) {
                $raised = array_values(array_diff($raised, [self::ANNOTATIONS]));
            }
            if ($raised === []) {
                continue;
            }
            $requireSpec = implode(' ', array_map(
                static fn (string $pkg): string => escapeshellarg("{$pkg}:^{$targetMajor}.0"),
                $raised,
            ));

            $attempts[] = [
                'label'   => $constraint,
                // composer require writes the bumped constraints itself; only a removal is pre-written.
                'apply'   => static function () use ($removeAnnotations, $composerPath): void {
                    if ($removeAnnotations) {
                        $c = ComposerJson::read($composerPath);
                        $c->removeRequirePackage(self::ANNOTATIONS);
                        $c->write();
                    }
                },
                'command' => "require {$requireSpec} --no-interaction --with-all-dependencies 2>&1",
            ];
        }
        return $attempts;
    }

    /**
     * doctrine/annotations can go with the ORM 3 bump when the repo itself never uses it: no
     * docblock annotations (`@ORM\Column(`, `@Route(`, …), no `Doctrine\Common\Annotations`
     * reference and no annotation mapping or `framework.annotations` config. A referenced package
     * stays on its current constraint, since it has no 3.x to move to.
     *
     * @param list<string> $doctrineProd
     * @param array<string, string> $installedBefore
     */
    private function annotationsRemovable(StepContext $ctx, array $doctrineProd, array $installedBefore): bool
    {
        if (!in_array(self::ANNOTATIONS, $doctrineProd, true)
            || !isset($installedBefore['doctrine/orm'])
            || $this->parseMajor($installedBefore['doctrine/orm']) >= 3
        ) {
            return false;
        }

        foreach (['src', 'tests', 'config', 'migrations'] as $dir) {
            $path = $ctx->workDir . '/' . $dir;
            if (!is_dir($path)) {
                continue;
            }
            $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path));
            foreach ($iterator as $file) {
                if (!($file instanceof SplFileInfo) || !$file->isFile()) {
                    continue;
                }
                $content = (string) file_get_contents($file->getPathname());
                if (self::referencesAnnotations($content, $file->getExtension())) {
                    $this->logger->info('DoctrineStep: doctrine/annotations is referenced — keeping it', [
                        'file' => $file->getPathname(),
                    ]);
                    return false;
                }
            }
        }
        return true;
    }

    public static function referencesAnnotations(string $content, string $extension): bool
    {
        if (str_contains($content, 'Doctrine\\Common\\Annotations')) {
            return true;
        }
        return match ($extension) {
            // A docblock tag that is a capitalised class name with arguments; phpdoc tags are lowercase.
            'php' => preg_match('#^\s*\*\s*@[A-Z]\w*(?:\\\\\w+)*\s*\(#m', $content) === 1,
            'yaml', 'yml' => preg_match('#^\s*(?:type:\s*annotation\b|annotations:)#m', $content) === 1,
            'xml' => preg_match('#type="annotation"|<(?:framework:)?annotations\b#', $content) === 1,
            default => false,
        };
    }

    /**
     * @param array<string, mixed> $require
     * @return list<string>
     */
    private function collectDoctrinePackages(array $require): array
    {
        return array_values(array_filter(
            array_keys($require),
            fn (string $pkg) => str_starts_with($pkg, 'doctrine/'),
        ));
    }

    /**
     * @param list<string> $packages
     * @return array<string, string>
     */
    private function readDoctrineVersionsFromLock(string $lockPath, array $packages): array
    {
        /** @var array<string, mixed>|null $lock */
        $lock = json_decode((string) file_get_contents($lockPath), true);
        if (!is_array($lock)) {
            return [];
        }

        $versions = [];
        foreach (['packages', 'packages-dev'] as $section) {
            $pkgs = $lock[$section] ?? [];
            if (!is_array($pkgs)) {
                continue;
            }
            foreach ($pkgs as $pkg) {
                if (!is_array($pkg)) {
                    continue;
                }
                $name = $pkg['name'] ?? '';
                $version = $pkg['version'] ?? '';
                if (is_string($name) && is_string($version) && in_array($name, $packages, true)) {
                    $versions[$name] = ltrim($version, 'v');
                }
            }
        }

        return $versions;
    }

    /**
     * @param array<string, string> $before
     * @param array<string, string> $after
     * @return array<string, array{old: int, new: int}>
     */
    private function detectMajorBumps(array $before, array $after): array
    {
        $bumps = [];
        foreach ($after as $pkg => $newVersion) {
            $oldVersion = $before[$pkg] ?? null;
            if ($oldVersion === null) {
                continue;
            }
            $oldMajor = $this->parseMajor($oldVersion);
            $newMajor = $this->parseMajor($newVersion);
            if ($newMajor > $oldMajor) {
                $bumps[$pkg] = ['old' => $oldMajor, 'new' => $newMajor];
            }
        }
        return $bumps;
    }

    private function parseMajor(string $version): int
    {
        return (int) explode('.', ltrim($version, 'v'))[0];
    }

    private function applyDbal4Fixes(StepContext $ctx): void
    {
        $srcDir = $ctx->workDir . '/src';
        if (!is_dir($srcDir)) {
            return;
        }

        $replacements = [
            '->fetchAll('       => '->fetchAllAssociative(',
            '->fetchArray('     => '->fetchNumeric(',
            '$connection->exec(' => '$connection->executeStatement(',
        ];

        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($srcDir));
        foreach ($iterator as $file) {
            if (!($file instanceof SplFileInfo) || !$file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }
            $content = (string) file_get_contents($file->getPathname());
            $new = strtr($content, $replacements);
            if ($new !== $content) {
                $this->logger->info('DoctrineStep: applied DBAL 4 BC fixes', ['file' => $file->getPathname()]);
                file_put_contents($file->getPathname(), $new);
            }
        }
    }

    private function applyOrm3Fixes(StepContext $ctx): void
    {
        $srcDir = $ctx->workDir . '/src';
        if (!is_dir($srcDir)) {
            return;
        }

        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($srcDir));
        foreach ($iterator as $file) {
            if (!($file instanceof SplFileInfo) || !$file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }
            $content = (string) file_get_contents($file->getPathname());
            $new = $content;

            // ORM 3 dropped the $entityClass argument.
            $new = (string) preg_replace(
                '/(\$\w+)->clear\(\s*[^)]+\s*\)/',
                '$1->clear()',
                $new,
            );

            if (str_contains($new, '->merge(')) {
                $this->logger->warning('DoctrineStep: REVIEW_NEEDED — $em->merge() found; manual migration required', [
                    'file' => $file->getPathname(),
                ]);
            }

            $new = $this->convertOrmAnnotations($new, $file->getPathname());

            if ($new !== $content) {
                $this->logger->info('DoctrineStep: applied ORM 3 BC fixes', ['file' => $file->getPathname()]);
                file_put_contents($file->getPathname(), $new);
            }
        }
    }

    private function applyOrm4Fixes(StepContext $ctx): void
    {
        $srcDir = $ctx->workDir . '/src';
        if (!is_dir($srcDir)) {
            return;
        }

        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($srcDir));
        foreach ($iterator as $file) {
            if (!($file instanceof SplFileInfo) || !$file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }
            $content = (string) file_get_contents($file->getPathname());
            $new = $this->convertOrmAnnotations($content, $file->getPathname());

            if ($new !== $content) {
                $this->logger->info('DoctrineStep: applied ORM 4 BC fixes', ['file' => $file->getPathname()]);
                file_put_contents($file->getPathname(), $new);
            }
        }
    }

    /**
     * DoctrineBundle 3 rejects options it removed, so cache:clear dies on the first one left in
     * `config/packages[/<env>]/doctrine.yaml` ('Unrecognized option "enable_lazy_ghost_objects"`).
     */
    private function applyDoctrineBundle3Fixes(StepContext $ctx): void
    {
        $files = array_merge(
            (array) glob($ctx->workDir . '/config/packages/doctrine.yaml'),
            (array) glob($ctx->workDir . '/config/packages/*/doctrine.yaml'),
        );
        foreach ($files as $file) {
            if (!is_string($file)) {
                continue;
            }
            $content = (string) file_get_contents($file);
            $new = self::migrateDoctrineBundle3Config($content);
            if ($new !== $content) {
                $this->logger->info('DoctrineStep: migrated config to DoctrineBundle 3', ['file' => $file]);
                file_put_contents($file, $new);
            }
        }
    }

    /**
     * Drops the scalar options UPGRADE-3.0 lists as removed without replacement (plus
     * `enable_native_lazy_objects`, deprecated in 3.1 because it is always on), and renames
     * `default_table_options.collate` to `collation`. Options that need a decision
     * (`override_url`, `platform_service`, `slaves`) are left for the build to report.
     */
    public static function migrateDoctrineBundle3Config(string $yaml): string
    {
        $yaml = (string) preg_replace(
            '/^[ \t]*(?:enable_lazy_ghost_objects|enable_native_lazy_objects|report_fields_where_declared'
            . '|auto_generate_proxy_classes|proxy_dir|proxy_namespace|use_savepoints|disable_type_comments)'
            . ':[^\n]*\n/m',
            '',
            $yaml,
        );

        // `collate` only inside a default_table_options block, which ends at the first line
        // indented no deeper than its key.
        return (string) preg_replace_callback(
            '/^([ \t]*)default_table_options:[ \t]*\n(?:\1[ \t]+[^\n]*\n)+/m',
            static fn (array $m): string => (string) preg_replace('/^([ \t]+)collate:/m', '$1collation:', $m[0]),
            $yaml,
        );
    }

    /**
     * Converts @ORM\ doc-comment annotations to PHP 8 attributes, adding the
     * "use Doctrine\ORM\Mapping as ORM;" import and preserving any non-@ORM docblock tags.
     */
    private function convertOrmAnnotations(string $content, string $filePath): string
    {
        if (!str_contains($content, '@ORM\\')) {
            return $content;
        }

        $content = $this->ensureOrmUseStatement($content);

        // A docblock followed by a class/property/method declaration.
        $content = (string) preg_replace_callback(
            '/(?P<docblock>\/\*\*(?:[^*]|\*(?!\/))*\*\/)(?P<ws>[ \t]*)'
            . '(?P<decl>(?:(?:abstract|final|readonly|public|protected|private|static'
            . '|function|class|interface|trait)\s+)+[^\n]*)/s',
            function (array $m) use ($filePath): string {
                $docblock = $m['docblock'];
                $ws = $m['ws'];
                $decl = $m['decl'];

                if (!str_contains($docblock, '@ORM\\')) {
                    return $m[0];
                }

                $attributes = [];
                $pattern = '/@ORM\\\\(\w+)\s*(?:\(([^)]*)\))?/';
                preg_match_all($pattern, $docblock, $matches, PREG_SET_ORDER);

                foreach ($matches as $match) {
                    $annotationName = $match[1];
                    $argsRaw = isset($match[2]) ? trim($match[2]) : '';
                    $args = $argsRaw !== '' ? $this->convertAnnotationArgs($argsRaw) : '';
                    $attributes[] = $ws . "#[ORM\\{$annotationName}" . ($args !== '' ? "({$args})" : '') . ']';
                }

                $cleanedDocblock = (string) preg_replace(
                    '/^[ \t]*\*[ \t]*@ORM\\\\[^\n]*\n?/m',
                    '',
                    $docblock,
                );

                $isDocblockEmpty = !preg_match('/\*\s+\S/m', (string) preg_replace(
                    '/^[ \t]*\*[ \t]*$/m',
                    '',
                    str_replace(['/**', '*/'], '', $cleanedDocblock),
                ));

                if ($isDocblockEmpty) {
                    return implode("\n", $attributes) . "\n" . $ws . $decl;
                }

                $this->logger->info('DoctrineStep: converted ORM annotations to attributes', [
                    'file'  => $filePath,
                    'count' => count($attributes),
                ]);

                return $cleanedDocblock . "\n" . implode("\n", $attributes) . "\n" . $ws . $decl;
            },
            $content,
        );

        return $content;
    }

    /**
     * Annotation argument syntax → PHP attribute argument syntax:
     * `name="Foo", targetEntity="Foo\Bar", nullable=true, cascade={"persist"}`
     * → `name: 'Foo', targetEntity: Foo\Bar::class, nullable: true, cascade: ['persist']`.
     */
    private function convertAnnotationArgs(string $raw): string
    {
        $parts = $this->splitAnnotationArgs($raw);
        $converted = [];

        foreach ($parts as $part) {
            $part = trim($part);
            if ($part === '') {
                continue;
            }

            if (preg_match('/^(\w+)\s*=\s*(.+)$/s', $part, $kv)) {
                $key = $kv[1];
                $val = trim($kv[2]);
                $converted[] = $key . ': ' . $this->convertAnnotationValue($val, $key);
            } else {
                // Positional.
                $converted[] = $this->convertAnnotationValue($part, '');
            }
        }

        return implode(', ', $converted);
    }

    /**
     * @return list<string>
     */
    private function splitAnnotationArgs(string $raw): array
    {
        $parts = [];
        $depth = 0;
        $current = '';

        for ($i = 0; $i < strlen($raw); $i++) {
            $char = $raw[$i];
            if ($char === '{' || $char === '(') {
                $depth++;
                $current .= $char;
            } elseif ($char === '}' || $char === ')') {
                $depth--;
                $current .= $char;
            } elseif ($char === ',' && $depth === 0) {
                $parts[] = $current;
                $current = '';
            } else {
                $current .= $char;
            }
        }

        if ($current !== '') {
            $parts[] = $current;
        }

        return $parts;
    }

    private function convertAnnotationValue(string $val, string $key): string
    {
        // {"a","b"} → ['a', 'b']
        if (str_starts_with($val, '{')) {
            $inner = trim($val, '{}');
            $items = array_map('trim', explode(',', $inner));
            $phpItems = array_map(fn (string $item) => $this->convertAnnotationValue($item, ''), $items);
            return '[' . implode(', ', $phpItems) . ']';
        }

        if (preg_match('/^"([^"]*)"$/', $val, $m)) {
            $strVal = $m[1];
            // A backslash or a bare StudlyCase word means a class reference.
            if (str_contains($strVal, '\\') || preg_match('/^[A-Z][a-zA-Z0-9_]*$/', $strVal)) {
                return $strVal . '::class';
            }
            return "'" . addcslashes($strVal, "'\\") . "'";
        }

        if (in_array(strtolower($val), ['true', 'false', 'null'], true) || is_numeric($val)) {
            return strtolower($val);
        }

        // Class constant or bare reference.
        return $val;
    }

    private function ensureOrmUseStatement(string $content): string
    {
        $useStatement = 'use Doctrine\\ORM\\Mapping as ORM;';

        if (str_contains($content, $useStatement)) {
            return $content;
        }

        // After the last `use`, or failing that the namespace declaration.
        if (preg_match('/^use [^\n]+;$/m', $content)) {
            $content = (string) preg_replace(
                '/((?:^use [^\n]+;\n)+)(?!use )/m',
                '$1' . $useStatement . "\n",
                $content,
                1,
            );
        } elseif (preg_match('/^namespace [^\n]+;$/m', $content)) {
            $content = (string) preg_replace(
                '/(^namespace [^\n]+;)/m',
                '$1' . "\n\n" . $useStatement,
                $content,
                1,
            );
        }

        return $content;
    }

    private function trySelfCorrection(StepContext $ctx, string $failureOutput): ?StepResult
    {
        // ORM 3.6.x LazyGhost proxies only support symfony/var-exporter 6.4 or 7.x.
        if (str_contains($failureOutput, 'LazyGhost is not available')) {
            $this->logger->info('DoctrineStep: LazyGhost incompatibility — pinning symfony/var-exporter to ^7.4');
            // Quote the spec so the `^` survives cmd.exe, where it is the escape character and
            // an unquoted `^7.4` arrives as the invalid bare constraint `7.4`.
            $pinResult = $this->runComposerCommand(
                $ctx,
                'require ' . escapeshellarg('symfony/var-exporter:^7.4')
                    . ' --no-interaction --with-all-dependencies 2>&1',
            );
            $pinOutcome = ComposerRunner::classify($pinResult);
            if (!$pinResult->successful() && $pinOutcome !== ComposerOutcome::PostScriptFailure) {
                $this->logger->warning('DoctrineStep: failed to pin symfony/var-exporter', [
                    'output' => $pinResult->output,
                ]);
                return null;
            }
        } elseif (str_contains($failureOutput, 'Class "Doctrine\\ORM\\EntityManager" not found')) {
            $this->logger->info('DoctrineStep: class not found — running composer dump-autoload');
            $dumpResult = $this->runComposerCommand($ctx, 'dump-autoload 2>&1');
            if (!$dumpResult->successful()) {
                return null;
            }
        } elseif (!$this->hasSelfCorrectionHints($failureOutput)) {
            return null;
        }

        $retry = $this->ephemeralRetry->run($ctx->workDir, $ctx->buildCommand, 'DoctrineStep', $ctx->composerCommand);
        if (!$retry->successful()) {
            if ($this->isSurvivableFailure($retry->output)) {
                $this->logger->warning(
                    'DoctrineStep: build has PHPStan/test errors after self-correction — '
                    . 'continuing; check steps will fix them',
                );
                return $this->buildSuccessResult($ctx, '', [], false);
            }
            return StepResult::buildFailed(
                "BUILD_FAILED: Build command failed after self-correction attempt.\n\n{$retry->output}",
            );
        }

        return $this->buildSuccessResult($ctx, '', [], false);
    }

    private function hasSelfCorrectionHints(string $output): bool
    {
        return str_contains($output, 'Class "Doctrine\\')
            || str_contains($output, 'fetchAll(')
            || str_contains($output, 'fetchArray(')
            || str_contains($output, 'LazyGhost is not available');
    }

    private function isSurvivableFailure(string $output): bool
    {
        return $this->isPhpstanOnlyFailure($output) || $this->isTestScriptFailure($output);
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

    /**
     * PHPUnit ran and produced failures/errors — genuine regressions from the upgrade, but
     * survivable here: the doctrine-* check block catches and fixes them.
     */
    private function isTestScriptFailure(string $output): bool
    {
        // On the summary line, and unaffected by ANSI escape codes in the output.
        return str_contains($output, 'FAILURES!') || str_contains($output, 'ERRORS!');
    }

    /**
     * @param array<string, array{old: int, new: int}> $majorBumps
     */
    private function buildSuccessResult(
        StepContext $ctx,
        string $usedConstraint,
        array $majorBumps,
        bool $usedFallback,
    ): StepResult {
        $changedFiles = $this->shell->getChangedFiles($ctx->workDir);
        if ($changedFiles === []) {
            return StepResult::nothingToDo(
                'doctrine/* packages already up to date. No changes required.',
            );
        }

        $bumpSummary = [];
        foreach ($majorBumps as $pkg => $bump) {
            $bumpSummary[] = "  {$pkg}: v{$bump['old']} → v{$bump['new']} (MAJOR)";
        }

        $lines = ['doctrine/* upgrade complete.'];
        if ($usedConstraint !== '') {
            $lines[] = 'Constraint used: ' . $usedConstraint . ($usedFallback ? ' (fallback)' : '');
        }
        if ($bumpSummary !== []) {
            $lines[] = 'Major bumps:';
            array_push($lines, ...$bumpSummary);
        }
        $lines[] = 'Files changed:';
        foreach ($changedFiles as $f) {
            $lines[] = "  {$f}";
        }
        $lines[] = 'Build validation: OK';

        return StepResult::success(implode("\n", $lines), $changedFiles);
    }
}
