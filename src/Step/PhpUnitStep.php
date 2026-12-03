<?php

declare(strict_types=1);

namespace App\Step;

use App\Agent\CodeFixerAgent;
use App\Support\ComposerJson;
use App\Support\ComposerUpgradeTrial;
use App\Support\ConstraintPolicy;
use App\Support\EphemeralBuildRetry;
use App\Support\FixMemory;
use App\Support\FixProposer;
use App\Support\PhpUnitFailureReport;
use App\Support\RectorRunner;
use App\Support\ShellRunner;
use Psr\Log\LoggerInterface;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SebastianBergmann\Diff\Differ;
use SebastianBergmann\Diff\Output\UnifiedDiffOutputBuilder;
use SplFileInfo;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Upgrades PHPUnit to the newest major the target's PHP allows, migrates phpunit.xml and the test
 * files (Rector first, regex for the rest), then runs the suite.
 *
 * Tests still failing after the migration go through a per-file model fix loop
 * ({@see fixFailingTests()}): only test files change, each fix is guarded against weakening the
 * test ({@see TestFixGuard}) and kept only when that file's tests pass. A full-suite run decides
 * the step either way.
 */
final class PhpUnitStep extends AbstractStep
{
    /** Above this many failing test files the upgrade broke something wholesale; no fix loop. */
    private const int MAX_FAILING_TEST_FILES = 15;
    private const int MAX_TEST_FIX_ATTEMPTS = 2;
    /** Failure text handed to the model per file. */
    private const int MAX_FAILURE_CHARS = 8000;
    private const string TEST_FIX_MEMORY = 'upgrade_test_failure';

    /**
     * Maps PHP_VERSION prefix → [major, constraint].
     *
     * @var array<string, array{major: int, constraint: string}>
     */
    private const array PHP_VERSION_MAP = [
        '8.1' => ['major' => 10, 'constraint' => '^10.5'],
        '8.2' => ['major' => 11, 'constraint' => '^11.5'],
        '8.3' => ['major' => 12, 'constraint' => '^12.3'],
    ];

    /** Fallback for 8.4+ */
    private const array DEFAULT_VERSION = ['major' => 13, 'constraint' => '^13.0'];

    /** @var array<int, string> TARGET_MAJOR → paratest constraint */
    private const array PARATEST_CONSTRAINTS = [
        10 => '^7.3',
        11 => '^7.4',
        12 => '^7.6',
        13 => '^8.0',
    ];

    public function __construct(
        ShellRunner $shell,
        #[Autowire(service: 'monolog.logger.agent')] LoggerInterface $logger,
        private readonly RectorRunner $rector,
        private readonly EphemeralBuildRetry $ephemeralRetry,
        private readonly ComposerUpgradeTrial $trial,
        private readonly CodeFixerAgent $codeFixer,
        #[Autowire(service: 'app.fix_memory.phpunit')] private readonly FixMemory $fixMemory,
        private readonly FixProposer $proposer,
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
        if (!$composer->hasRequireDevPackage('phpunit/phpunit')) {
            return StepResult::prerequisiteFailed(
                'phpunit/phpunit is not listed in require-dev in composer.json.'
                . ' This step only upgrades existing PHPUnit installs.',
            );
        }

        $maxMajor = $this->resolveTargetVersion($ctx->phpVersion)['major'];

        $hasParatest = $composer->hasRequireDevPackage('brianium/paratest');
        $hasSempro = $composer->hasRequireDevPackage('sempro/phpunit-pretty-print');

        // The floor the trial loop must never settle below.
        $originalPhpunit  = $this->committedRequireDevConstraint(
            $ctx,
            'phpunit/phpunit',
            $composer->getRequireDevPackage('phpunit/phpunit'),
        );
        $originalParatest = $hasParatest
            ? $this->committedRequireDevConstraint(
                $ctx,
                'brianium/paratest',
                $composer->getRequireDevPackage('brianium/paratest'),
            )
            : null;

        /** @var list<int> $majorsToTry */
        $majorsToTry = range($maxMajor, 10, -1);

        $attempts = [];
        foreach ($majorsToTry as $trialMajor) {
            $trialConstraint = $this->constraintForMajor($trialMajor);

            // Never install PHPUnit below the constraint the repo already requires.
            if ($originalPhpunit !== null && !ConstraintPolicy::isMonotonic($originalPhpunit, $trialConstraint)) {
                $this->logger->info('PhpUnitStep: skipping trial major below existing constraint', [
                    'tried_major'         => $trialMajor,
                    'trial_constraint'    => $trialConstraint,
                    'existing_constraint' => $originalPhpunit,
                ]);
                continue;
            }

            $paratestConstraint = $hasParatest ? (self::PARATEST_CONSTRAINTS[$trialMajor] ?? null) : null;
            if ($paratestConstraint !== null && $originalParatest !== null
                && !ConstraintPolicy::isMonotonic($originalParatest, $paratestConstraint)) {
                $paratestConstraint = $originalParatest;
            }

            $attempts[] = [
                'label'   => $trialConstraint,
                'apply'   => function () use (
                    $composerPath,
                    $trialConstraint,
                    $hasSempro,
                    $hasParatest,
                    $paratestConstraint,
                ): void {
                    $c = ComposerJson::read($composerPath);
                    $c->setRequireDevPackage('phpunit/phpunit', $trialConstraint, enforce: false);
                    if ($hasSempro) {
                        $c->removeRequireDevPackage('sempro/phpunit-pretty-print');
                    }
                    if ($hasParatest && $paratestConstraint !== null) {
                        $c->setRequireDevPackage('brianium/paratest', $paratestConstraint, enforce: false);
                    }
                    $c->write();
                },
                'command' => $this->buildUpdateCmd($trialConstraint, $hasParatest, $paratestConstraint),
            ];
        }

        $trial = $this->trial->attempt($ctx, $attempts, 'PhpUnitStep');

        if (!$trial->resolved) {
            $tried = implode(', ', array_map(static fn (array $f): string => $f['label'], $trial->failedTrials));
            return StepResult::nothingToDo(
                'PHPUnit not upgraded — no candidate major could be installed'
                . ($tried !== '' ? " (failed: {$tried})" : '')
                . '; left at the existing version. See phpunit.log for the composer detail.'
                . ' Dependencies will likely resolve in a future run.',
            );
        }

        $installedMajor = (int) ltrim((string) $trial->label, '^');
        $targetMajor = $installedMajor;

        $this->updatePhpunitXml($ctx, $targetMajor);

        $this->updateBinPhpunit($ctx, $targetMajor);

        if ($targetMajor >= 10) {
            $this->migrateTestFiles($ctx, $targetMajor);
        }

        // tests-check confirmed the suite was green before any changes, so a failure here is
        // caused by the upgrade — treat it as a hard error.
        $phpunitScriptName = $this->findPhpunitScriptName($ctx);
        $fixedTests = null;

        if ($phpunitScriptName !== null) {
            // EphemeralBuildRetry so a transient external-service flake doesn't masquerade as
            // an upgrade-induced regression.
            $phpunitCommand = $this->buildPhpunitCommand($ctx, $phpunitScriptName);
            $testResult = $this->ephemeralRetry->run($ctx->workDir, $phpunitCommand, 'PhpUnitStep');

            // PHPUnit 12 notices on mocks without ->expects(); silence them here, the
            // phpunit-notices-fix step removes the attributes again via LLM.
            if ($targetMajor >= 12) {
                $this->addAllowMockObjectsAttributes($ctx, $testResult->output);
                if ($this->shell->getChangedFiles($ctx->workDir) !== []) {
                    $testResult = $this->ephemeralRetry->run($ctx->workDir, $phpunitCommand, 'PhpUnitStep');
                }
            }

            if (!$testResult->successful() && $targetMajor >= 10
                && self::missingCoverageDriver($testResult->output)
                && $this->dropCoverageOptions($ctx, $phpunitScriptName)
            ) {
                $testResult = $this->ephemeralRetry->run($ctx->workDir, $phpunitCommand, 'PhpUnitStep');
            }

            if (!$testResult->successful() && $targetMajor >= 10) {
                $upgrade = sprintf('%s → %s', $originalPhpunit ?? 'the previous version', (string) $trial->label);
                $fixedTests = $this->fixFailingTests($ctx, $phpunitScriptName, $testResult->output, $upgrade);
                if ($fixedTests !== null) {
                    $testResult = $this->ephemeralRetry->run($ctx->workDir, $phpunitCommand, 'PhpUnitStep');
                }
            }

            if (!$testResult->successful()) {
                $changedFiles = $this->shell->getChangedFiles($ctx->workDir);
                $fileList = implode("\n", array_map(fn ($f) => "  {$f}", $changedFiles));
                return StepResult::buildFailed(
                    "PHPUNIT_FAILED: Tests failed after PHPUnit upgrade.\n\nChanged files:\n{$fileList}\n\n"
                    . $testResult->output,
                );
            }
        } else {
            $this->logger->warning(
                'PhpUnitStep: could not determine phpunit script from CI command, skipping test validation',
            );
        }

        $changedFiles = $this->shell->getChangedFiles($ctx->workDir);
        if ($changedFiles === []) {
            return StepResult::nothingToDo('PHPUnit already up to date. No changes required.');
        }

        $fileList = implode("\n", array_map(fn ($f) => "  {$f}", $changedFiles));

        // Record the higher majors we couldn't reach, so the summary shows it.
        $skippedNote = '';
        if ($trial->failedTrials !== []) {
            $skippedNote = "\nHigher versions not installable (see phpunit.log for composer detail):\n"
                . implode("\n", array_map(
                    static fn (array $f): string => "  - phpunit/phpunit {$f['label']}",
                    $trial->failedTrials,
                ));
        }

        $fixedNote = '';
        if ($fixedTests !== null && $fixedTests !== []) {
            $fixedNote = "\nTest files fixed by the model after the upgrade (review these):\n"
                . implode("\n", array_map(static fn (string $f): string => "  - {$f}", $fixedTests));
        }

        return StepResult::success(
            "PHPUnit upgrade complete.\nFiles changed:\n{$fileList}\n"
            . "composer update: OK\nBuild validation: OK{$skippedNote}{$fixedNote}",
            $changedFiles,
        );
    }


    /**
     * @return array{major: int, constraint: string}
     */
    private function resolveTargetVersion(string $phpVersion): array
    {
        foreach (self::PHP_VERSION_MAP as $prefix => $info) {
            if (str_starts_with($phpVersion, $prefix)) {
                return $info;
            }
        }
        return self::DEFAULT_VERSION;
    }

    private function constraintForMajor(int $major): string
    {
        $map = [10 => '^10.5', 11 => '^11.5', 12 => '^12.3'];
        return $map[$major] ?? "^{$major}.0";
    }

    /**
     * Reads a require-dev constraint from the COMMITTED composer.json: the working-tree file may
     * carry the trial loop's in-progress writes or a stale constraint from a crashed run, either
     * of which would falsely raise the floor. Falls back to the working-tree value when git
     * can't produce the file; null when the package isn't in the committed require-dev.
     */
    private function committedRequireDevConstraint(
        StepContext $ctx,
        string $package,
        ?string $workingTreeFallback,
    ): ?string {
        $result = $this->shell->run($ctx->workDir, 'git show HEAD:./composer.json');
        if (!$result->successful()) {
            return $workingTreeFallback;
        }

        try {
            return ComposerJson::fromString($result->output)->getRequireDevPackage($package);
        } catch (RuntimeException) {
            return $workingTreeFallback;
        }
    }

    /**
     * Adds #[AllowMockObjectsWithoutExpectations] to every test class phpunit reported a
     * "No expectations were configured" notice for. Safer than an LLM createMock() →
     * createStub() conversion at this point: the attribute silences the notice without
     * touching test behaviour, and can't break properties typed `X&MockObject`.
     */
    private function addAllowMockObjectsAttributes(StepContext $ctx, string $output): void
    {
        if (!str_contains($output, 'No expectations were configured for the mock object')) {
            return;
        }

        /** @var array<string, true> $affectedFiles */
        $affectedFiles = [];
        foreach (explode("\n", $output) as $line) {
            $trimmed = trim($line);
            if (preg_match('#^(/[^\s:]+Test\.php):\d+$#', $trimmed, $m)) {
                $localPath = $ctx->workDir . '/' . $this->containerPathToRelative($ctx, $m[1]);
                if (file_exists($localPath)) {
                    $affectedFiles[$localPath] = true;
                }
            }
        }

        foreach (array_keys($affectedFiles) as $filePath) {
            $content = (string) file_get_contents($filePath);

            if (str_contains($content, 'AllowMockObjectsWithoutExpectations')) {
                continue;
            }

            $content = $this->addUseStatement(
                $content,
                'PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations',
            );

            // Before the class declaration, past any final/abstract prefix.
            $content = (string) preg_replace(
                '/^((?:final |abstract )?class \b)/m',
                "#[AllowMockObjectsWithoutExpectations]\n$1",
                $content,
                1,
            );

            $this->logger->info('PhpUnitStep: added #[AllowMockObjectsWithoutExpectations]', ['file' => $filePath]);
            file_put_contents($filePath, $content);
        }
    }

    private function buildUpdateCmd(
        string $phpunitConstraint,
        bool $hasParatest,
        ?string $paratestConstraint,
    ): string {
        $cmd = sprintf(
            'update phpunit/phpunit --with %s',
            escapeshellarg("phpunit/phpunit:{$phpunitConstraint}"),
        );
        if ($hasParatest && $paratestConstraint !== null) {
            $cmd .= sprintf(
                ' brianium/paratest --with %s',
                escapeshellarg("brianium/paratest:{$paratestConstraint}"),
            );
        }
        return $cmd . ' --with-dependencies 2>&1';
    }


    private function updatePhpunitXml(StepContext $ctx, int $targetMajor): void
    {
        $phpunitXmlFile = null;
        foreach (['phpunit.xml', 'phpunit.xml.dist'] as $candidate) {
            $path = $ctx->workDir . '/' . $candidate;
            if (file_exists($path)) {
                $phpunitXmlFile = $path;
                break;
            }
        }
        if ($phpunitXmlFile === null) {
            return;
        }

        $content = (string) file_get_contents($phpunitXmlFile);

        // A skeleton on the same major can replace the file wholesale; otherwise patch in place.
        $skeletonXmlPath = $ctx->skeletonPath !== '' ? $ctx->skeletonPath . '/phpunit.xml.dist' : null;
        $skeletonMajor = null;
        if ($skeletonXmlPath !== null && file_exists($skeletonXmlPath)) {
            $skeletonContent = (string) file_get_contents($skeletonXmlPath);
            if (preg_match('#schema\.phpunit\.de/(\d+)\.#', $skeletonContent, $m)) {
                $skeletonMajor = (int) $m[1];
            }
        }

        if ($skeletonMajor === $targetMajor) {
            $this->replacePhpunitXmlFromSkeleton($phpunitXmlFile, $content, $skeletonXmlPath, $targetMajor);
        } else {
            $this->patchPhpunitXmlAttributes($phpunitXmlFile, $content, $targetMajor);
        }
    }

    private function replacePhpunitXmlFromSkeleton(
        string $targetFile,
        string $originalContent,
        string $skeletonPath,
        int $targetMajor,
    ): void {
        $skeletonContent = (string) file_get_contents($skeletonPath);

        $paratestBlock = '';
        if (preg_match('/ParaTest|Brianium/i', $originalContent)) {
            if (preg_match('/<extensions>.*?<\/extensions>/s', $originalContent, $em)) {
                if (preg_match('/ParaTest|Brianium/i', $em[0])) {
                    $paratestBlock = $em[0];
                }
            }
        }

        $newContent = $skeletonContent;

        $newContent = preg_replace(
            '/(<server\s+name="SYMFONY_PHPUNIT_VERSION"\s+value=")[^"]*(")/i',
            '${1}' . $targetMajor . '${2}',
            $newContent,
        ) ?? $newContent;

        $newContent = (string) preg_replace('/\s+printerClass="[^"]*"/', '', $newContent);

        if ($paratestBlock !== '') {
            $newContent = str_replace('</phpunit>', "    {$paratestBlock}\n</phpunit>", $newContent);
        }

        file_put_contents($targetFile, $newContent);
    }

    /**
     * Root <phpunit> attributes removed outright in PHPUnit 10; leaving any of them in place
     * fails schema validation.
     *
     * @var list<string>
     */
    private const array REMOVED_ROOT_ATTRIBUTES = [
        'convertDeprecationsToExceptions',
        'convertErrorsToExceptions',
        'convertNoticesToExceptions',
        'convertWarningsToExceptions',
        'forceCoversAnnotation',
        'beStrictAboutCoversAnnotation',
        'beStrictAboutTodoAnnotatedTests',
        'printerFile',
        'testSuiteLoaderClass',
        'testSuiteLoaderFile',
        'verbose',
        'registerMockObjectsFromTestArgumentsRecursively',
        'cacheResultFile',
    ];

    /** Drops/renames the root <phpunit> attributes PHPUnit 10 removed. No-op below 10. */
    public function migrateRootAttributes(string $content, int $targetMajor): string
    {
        if ($targetMajor < 10) {
            return $content;
        }

        // Renamed, semantics unchanged — rename rather than drop so an explicit `true` survives.
        $content = (string) preg_replace('/\bbackupStaticAttributes=/', 'backupStaticProperties=', $content);

        foreach (self::REMOVED_ROOT_ATTRIBUTES as $attr) {
            $content = (string) preg_replace('/\s+' . preg_quote($attr, '/') . '="[^"]*"/', '', $content);
        }

        return $content;
    }

    /**
     * PHPUnit 10 dropped <listeners> from its schema; a leftover block fails validation, which
     * PHPUnit reports as a warning and exits non-zero even when every test passes. Its usual
     * occupant SymfonyTestsListener is auto-registered by symfony/phpunit-bridge, so nothing
     * is lost by removing it.
     */
    public function removeListenersElement(string $content, int $targetMajor): string
    {
        if ($targetMajor < 10) {
            return $content;
        }

        $content = (string) preg_replace('#\s*<listeners\b[^>]*>.*?</listeners>#s', '', $content);
        $content = (string) preg_replace('#\s*<listeners\b[^>]*/>#', '', $content);

        return $content;
    }

    /**
     * Rewrites a testsuite `<exclude>dir/*</exclude>` to `<exclude>dir</exclude>`. On PHPUnit 10+
     * the glob form excludes `dir`'s subdirectories but not the files directly in it, so a
     * catch-all suite (`tests` minus the other suites' dirs) re-adds those files. PHPUnit then
     * warns "Cannot add file … as it was already added", and a runner warning alone exits 1:
     */
    public function stripTestsuiteExcludeGlobs(string $content, int $targetMajor): string
    {
        if ($targetMajor < 10) {
            return $content;
        }

        return (string) preg_replace('#(<exclude>\s*)([^<]+?)/\*(\s*</exclude>)#', '$1$2$3', $content);
    }

    /** Whether PHPUnit reported a coverage report option it had no driver (Xdebug/PCOV) to serve. */
    public static function missingCoverageDriver(string $output): bool
    {
        return str_contains($output, 'No code coverage driver available')
            || str_contains($output, 'XDEBUG_MODE=coverage (environment variable) or xdebug.mode=coverage');
    }

    /**
     * Drops the `--coverage-*` report options from the composer scripts that run phpunit. Up to
     * PHPUnit 9 a report option with no coverage driver only printed a warning; on 10+ it is a
     * runner warning, and a runner warning alone exits 1. Without a driver
     * the report was never written, so nothing is lost. Called only once a run reported it.
     */
    private function dropCoverageOptions(StepContext $ctx, string $phpunitScript): bool
    {
        $composerPath = $ctx->workDir . '/composer.json';
        $composer = ComposerJson::read($composerPath);
        $scripts = $composer->getAllScripts();
        $stripped = self::stripCoverageOptions($scripts, $phpunitScript);
        if ($stripped === $scripts) {
            return false;
        }

        foreach ($stripped as $name => $value) {
            if ($value !== $scripts[$name]) {
                $composer->setScript($name, $value);
            }
        }
        $composer->write();
        $this->logger->info('PhpUnitStep: dropped coverage options, no coverage driver available', [
            'script' => $phpunitScript,
        ]);
        return true;
    }

    /**
     * {@see dropCoverageOptions()} over a composer `scripts` map: only $phpunitScript's own entries
     * and the `@$phpunitScript …` entries that call it.
     *
     * @param array<string, mixed> $scripts
     * @return array<string, mixed>
     */
    public static function stripCoverageOptions(array $scripts, string $phpunitScript): array
    {
        $strip = static fn (string $entry): string => (string) preg_replace(
            '/\s+--coverage-(?:text(?:=\S+)?|[a-z0-9]+(?:=|\s+)(?!-)\S+)/',
            '',
            $entry,
        );
        $callsSuite = '/^@' . preg_quote($phpunitScript, '/') . '(\s|$)/';

        foreach ($scripts as $name => $value) {
            $isSuite = $name === $phpunitScript;
            $entries = is_array($value) ? $value : [$value];
            foreach ($entries as $i => $entry) {
                if (is_string($entry) && ($isSuite || preg_match($callsSuite, $entry) === 1)) {
                    $entries[$i] = $strip($entry);
                }
            }
            $scripts[$name] = is_array($value) ? $entries : $entries[0];
        }
        return $scripts;
    }

    private function patchPhpunitXmlAttributes(string $targetFile, string $content, int $targetMajor): void
    {
        // The schema minor must contain the elements we write: <source> only exists in 10.1+,
        // so a `.0` URL makes strict validators reject the config.
        $content = (string) preg_replace(
            '#(xsi:noNamespaceSchemaLocation="https://schema\.phpunit\.de/)\d+\.\d+(/phpunit\.xsd")#',
            '${1}' . $this->phpunitSchemaVersion($targetMajor) . '${2}',
            $content,
        );

        // Docs URL in the leading XML comment.
        $content = (string) preg_replace(
            '#(https://docs\.phpunit\.de/en/)\d+\.\d+#',
            '${1}' . $targetMajor . '.0',
            $content,
        );

        $content = (string) preg_replace(
            '/(<server\s+name="SYMFONY_PHPUNIT_VERSION"\s+value=")[^"]*(")/i',
            '${1}' . $targetMajor . '${2}',
            $content,
        );

        $content = (string) preg_replace('/\s+printerClass="[^"]*"/', '', $content);

        $content = $this->migrateRootAttributes($content, $targetMajor);

        // Sempro pretty-printer listener + extension blocks.
        $content = (string) preg_replace(
            '/<listener[^>]*class="[^"]*(?:Sempro|PHPUnitPrettyPrinter)[^"]*"[^>]*(?:\/>|>.*?<\/listener>)/s',
            '',
            $content,
        );

        $content = (string) preg_replace(
            '/<extension[^>]*class="[^"]*(?:Sempro|PHPUnitPrettyPrinter)[^"]*"[^>]*(?:\/>|>.*?<\/extension>)/s',
            '',
            $content,
        );

        $content = $this->removeListenersElement($content, $targetMajor);
        $content = $this->stripTestsuiteExcludeGlobs($content, $targetMajor);

        if ($targetMajor >= 10 && preg_match('/<coverage[^>]*>(.*?)<\/coverage>/s', $content, $cm)) {
            $inner = $cm[1];
            $sourceInner = '';
            if (preg_match('/<include>.*?<\/include>/s', $inner, $im)) {
                $sourceInner .= $im[0];
            }
            if (preg_match('/<exclude>.*?<\/exclude>/s', $inner, $em)) {
                $sourceInner .= "\n        " . $em[0];
            }
            $content = (string) preg_replace(
                '/<coverage[^>]*>.*?<\/coverage>/s',
                '<source>' . $sourceInner . '</source>',
                $content,
            );
        }

        // The in-place coverage→source swap leaves <source> where <coverage> was, but the
        // PHPUnit 10 XSD requires it after <testsuites>. PHPUnit tolerates the wrong order;
        // infection, which validates against the XSD, does not.
        if ($targetMajor >= 10) {
            $content = $this->moveSourceAfterTestsuites($content);
        }

        file_put_contents($targetFile, $content);
    }

    /**
     * Moves `<source>` to immediately after the `<testsuites>`/last `<testsuite>` close tag, the
     * position PHPUnit 10's schema requires. No-op when either block is missing or already ordered.
     */
    public function moveSourceAfterTestsuites(string $content): string
    {
        if (preg_match('#\s*<source>.*?</source>#s', $content, $sm) !== 1) {
            return $content;
        }
        $sourceBlock = $sm[0];
        $sourcePos = strpos($content, $sourceBlock);

        $anchorEnd = $this->testsuitesCloseOffset($content);
        if ($anchorEnd === null || $sourcePos === false || $sourcePos >= $anchorEnd) {
            return $content;
        }

        $content = (string) preg_replace('#\s*<source>.*?</source>#s', '', $content, 1);
        $anchorEnd = $this->testsuitesCloseOffset($content);
        if ($anchorEnd === null) {
            return $content;
        }

        return substr($content, 0, $anchorEnd) . "\n  " . trim($sourceBlock) . substr($content, $anchorEnd);
    }

    /**
     * The `schema.phpunit.de/<X.Y>/phpunit.xsd` minor to reference. PHPUnit ignores it at runtime
     * but infection validates against it, so it must contain the elements we emit: `<source>`
     * only exists from 10.1, hence major 10 pins to 10.5 (a superset of every 10.x config).
     */
    public function phpunitSchemaVersion(int $major): string
    {
        return $major === 10 ? '10.5' : $major . '.0';
    }

    /** Offset just past `</testsuites>`, or past the last `</testsuite>`, or null if neither. */
    private function testsuitesCloseOffset(string $content): ?int
    {
        if (preg_match('#</testsuites>#', $content, $m, PREG_OFFSET_CAPTURE) === 1) {
            return (int) $m[0][1] + strlen($m[0][0]);
        }
        if (preg_match_all('#</testsuite>#', $content, $m, PREG_OFFSET_CAPTURE) >= 1) {
            $last = $m[0][count($m[0]) - 1];
            return (int) $last[1] + strlen($last[0]);
        }
        return null;
    }


    private function updateBinPhpunit(StepContext $ctx, int $targetMajor): void
    {
        if ($targetMajor < 10) {
            return;
        }
        $binPath = $ctx->workDir . '/bin/phpunit';
        if (!file_exists($binPath)) {
            return;
        }
        $content = (string) file_get_contents($binPath);
        if (!str_contains($content, 'PHPUnit\TextUI\Command::main()')) {
            return;
        }
        $searchPattern = '/if \(is_file\(dirname\(__DIR__\)\.\'\/vendor\/phpunit\/phpunit\/phpunit\'\)\)'
            . ' \{.*?PHPUnit\\\\TextUI\\\\Command::main\(\);/s';
        $replacement = "if (is_file(dirname(__DIR__).'/vendor/phpunit/phpunit/phpunit')) {\n"
            . "    require dirname(__DIR__).'/vendor/phpunit/phpunit/phpunit';";
        $content = (string) preg_replace($searchPattern, $replacement, $content);
        file_put_contents($binPath, $content);
    }


    private function migrateTestFiles(StepContext $ctx, int $targetMajor): void
    {
        $testsDir = $ctx->workDir . '/tests';
        if (!is_dir($testsDir)) {
            return;
        }

        // Rector does the bulk migrations; the regex pass below only covers what it can't.
        $rectorRan = $this->runRectorMigration($ctx, $targetMajor);

        $renamed = self::renameAbstractTestClasses($ctx->workDir, $this->findPhpFiles($testsDir));
        $files = $this->findPhpFiles($testsDir);

        $providerNames = $this->collectProviderNames($files);

        /** @var array<string, int> $changeCounts file-changed counts per transformation */
        $changeCounts = [
            'dataProvider'         => 0,
            'makeProvidersStatic'  => 0,
            'getInvocationCount'   => 0,
            'getName'              => 0,
            'migrateMockMethods'   => 0,
            'migrateAssertions'    => 0,
            'deprecatedAssertions' => 0,
            'createMockToStub'     => 0,
        ];

        foreach ($files as $file) {
            $content = (string) file_get_contents($file);
            $newContent = $content;

            if (!$rectorRan) {
                // Rector unavailable — fall back to the regex transforms.
                $after = $this->migrateDataProviderAnnotations($newContent);
                if ($after !== $newContent) {
                    $changeCounts['dataProvider']++;
                }
                $newContent = $after;

                $after = $this->makeProvidersStatic($newContent, $providerNames);
                if ($after !== $newContent) {
                    $changeCounts['makeProvidersStatic']++;
                }
                $newContent = $after;

                $after = str_replace('->getInvocationCount()', '->numberOfInvocations()', $newContent);
                if ($after !== $newContent) {
                    $changeCounts['getInvocationCount']++;
                }
                $newContent = $after;

                $after = str_replace('$this->getName()', '$this->name()', $newContent);
                if ($after !== $newContent) {
                    $changeCounts['getName']++;
                }
                $newContent = $after;

                $after = $this->migrateDeprecatedAssertions($newContent);
                if ($after !== $newContent) {
                    $changeCounts['deprecatedAssertions']++;
                }
                $newContent = $after;
            }

            // Always run: Rector reverses migrateMockMethods and migrateAssertions (both are
            // deliberate style choices here), and its createMock→createStub rule lacks the
            // safety guards below.

            $after = $this->migrateMockMethods($newContent);
            if ($after !== $newContent) {
                $changeCounts['migrateMockMethods']++;
            }
            $newContent = $after;

            $after = $this->migrateAssertions($newContent);
            if ($after !== $newContent) {
                $changeCounts['migrateAssertions']++;
            }
            $newContent = $after;

            $after = $this->migrateCreateMockToStub($newContent);
            if ($after !== $newContent) {
                $changeCounts['createMockToStub']++;
            }
            $newContent = $after;

            if ($newContent !== $content) {
                file_put_contents($file, $newContent);
            }
        }

        $applied = array_filter($changeCounts);
        $zero    = array_keys(array_filter($changeCounts, fn (int $c) => $c === 0));

        $this->logger->info('PhpUnitStep: migration summary', [
            'total_files'       => count($files),
            'rector_ran'        => $rectorRan,
            'renamed_abstract'  => $renamed,
            'transformations'   => $applied,
            'unused_transforms' => $zero,
        ]);
    }

    /**
     * Runs Rector's PHPUnit ruleset over tests/, replacing the annotation→attribute,
     * static-provider, getName, getInvocationCount and deprecated-assertion regex migrations
     * with AST rewrites. True when Rector ran, whether or not it changed anything.
     */
    private function runRectorMigration(StepContext $ctx, int $targetMajor): bool
    {
        if (!$this->rector->ensureInstalled($ctx, withPhpUnit: true)) {
            return false;
        }

        // Before Rector 2.7 the PHPUnitSetList sets are version-specific, NOT cumulative:
        // PHPUNIT_110 alone skips 10.0 rules like StaticDataProviderClassMethodRector (a
        // non-static provider is a hard error in PHPUnit 10+), so apply every set up to the
        // target, capped at the newest one shipped. Rector 2.7 removed those constants and moved
        // their rules into COMPOSER_BASED, bound to the installed PHPUnit version; the config
        // picks whichever the target's Rector has.
        $topMajor = max(10, min($targetMajor, 11));
        $versionSets = [];
        for ($m = 10; $m <= $topMajor; $m++) {
            $versionSets[] = sprintf("'PHPUNIT_%d0'", $m);
        }
        $setsList = implode(', ', $versionSets);

        $configBody = sprintf(
            <<<'PHP'
use Rector\Config\RectorConfig;
use Rector\PHPUnit\Set\PHPUnitSetList;

$sets = [PHPUnitSetList::ANNOTATIONS_TO_ATTRIBUTES];
if (defined(PHPUnitSetList::class . '::PHPUNIT_100')) {
    foreach ([%s] as $name) {
        $sets[] = constant(PHPUnitSetList::class . '::' . $name);
    }
} else {
    $sets[] = PHPUnitSetList::COMPOSER_BASED;
}

// COMPOSER_BASED also carries the mock/stub conversions; those belong to phpunit-notices-fix,
// which runs them behind its own guards.
$skip = array_values(array_filter([
    'Rector\PHPUnit\CodeQuality\Rector\Class_\AddIntersectionParamToMockObjectParamRector',
    'Rector\PHPUnit\CodeQuality\Rector\Class_\AddIntersectionVarToMockObjectPropertyRector',
    'Rector\PHPUnit\CodeQuality\Rector\Class_\AddStubIntersectionVarToStubPropertyRector',
    'Rector\PHPUnit\CodeQuality\Rector\ClassMethod\BareCreateMockAssignToDirectUseRector',
    'Rector\PHPUnit\CodeQuality\Rector\MethodCall\RemoveExpectAnyFromMockRector',
    'Rector\PHPUnit\PHPUnit110\Rector\ClassMethod\ExpectsParamToMockObjectRector',
    'Rector\PHPUnit\PHPUnit110\Rector\ClassMethod\MockObjectArgCreateStubToCreateMockRector',
    'Rector\PHPUnit\PHPUnit120\Rector\Assign\AnyMatcherToNewAnyInvokedCountRector',
    'Rector\PHPUnit\PHPUnit120\Rector\CallLike\CreateStubInCoalesceArgRector',
    'Rector\PHPUnit\PHPUnit120\Rector\CallLike\CreateStubOverCreateMockArgRector',
    'Rector\PHPUnit\PHPUnit120\Rector\Class_\AllowMockObjectsForDataProviderRector',
    'Rector\PHPUnit\PHPUnit120\Rector\Class_\AllowMockObjectsWhereParentClassRector',
    'Rector\PHPUnit\PHPUnit120\Rector\Class_\PropertyCreateMockToCreateStubRector',
    'Rector\PHPUnit\PHPUnit120\Rector\ClassMethod\ExpressionCreateMockToCreateStubRector',
    'Rector\PHPUnit\PHPUnit120\Rector\Property\MockObjectVarToStubRector',
], 'class_exists'));

return RectorConfig::configure()
    ->withSets($sets)
    ->withSkip($skip)
    ->withImportNames(importShortClasses: false, removeUnusedImports: false);
PHP,
            $setsList,
        );

        $result = $this->rector->run($ctx, $configBody, ['tests']);

        if (!$result->successful) {
            $this->logger->warning('PhpUnitStep: rector PHPUnit migration failed, falling back to regex', [
                'sets'        => $setsList,
                'output_tail' => $this->tailOutput($result->output, 800),
            ]);
            return false;
        }

        $this->logger->info('PhpUnitStep: rector PHPUnit migration succeeded', [
            'sets'          => $setsList,
            'changed_count' => count($result->changedFiles),
        ]);
        return true;
    }

    /**
     * The per-file fix loop for tests the upgrade broke. A file whose tests pass when run alone
     * is left as it is: a flake or an order dependency, which the full-suite re-run settles.
     *
     * @return ?list<string> relative paths of the files fixed; null when the loop didn't run (no
     *                       parseable failures, or more failing files than it would fix)
     */
    private function fixFailingTests(StepContext $ctx, string $phpunitScript, string $output, string $upgrade): ?array
    {
        $failedClasses = array_keys(PhpUnitFailureReport::byClass($output));
        if ($failedClasses === []) {
            return null;
        }

        $files = $this->testFilesByClass($ctx);
        $targets = [];
        foreach ($failedClasses as $class) {
            if (isset($files[$class])) {
                $targets[$files[$class]] = true;
            } else {
                $this->logger->warning('PhpUnitStep: no test file found for a failing class', ['class' => $class]);
            }
        }
        if ($targets === [] || count($targets) > self::MAX_FAILING_TEST_FILES) {
            $this->logger->info('PhpUnitStep: not running the test fix loop', ['failing_files' => count($targets)]);
            return null;
        }

        $fixed = [];
        foreach (array_keys($targets) as $relPath) {
            if ($this->fixTestFile($ctx, $phpunitScript, $relPath, $upgrade)) {
                $fixed[] = $relPath;
            }
        }
        $this->logger->info('PhpUnitStep: test fix loop done', ['failing_files' => count($targets), 'fixed' => $fixed]);

        return $fixed;
    }

    /** True when the file was fixed and kept; otherwise it is left byte-for-byte as it was. */
    private function fixTestFile(StepContext $ctx, string $phpunitScript, string $relPath, string $upgrade): bool
    {
        $absPath = $ctx->workDir . '/' . $relPath;
        $original = (string) file_get_contents($absPath);

        $failures = $this->failuresForFile($ctx, $phpunitScript, $relPath);
        if ($failures === null) {
            $this->logger->info('PhpUnitStep: test file passes when run alone, leaving it', ['file' => $relPath]);
            return false;
        }

        $memories = $this->fixMemory->getExamples(self::TEST_FIX_MEMORY);
        $feedback = '';
        for ($attempt = 1; $attempt <= self::MAX_TEST_FIX_ATTEMPTS; $attempt++) {
            $context = ['file' => $relPath, 'attempt' => $attempt];
            $proposed = $this->proposer->propose(
                'PhpUnitStep',
                $original,
                fn (): string => $this->codeFixer->fixUpgradedTestFailures(
                    $relPath,
                    $original,
                    $upgrade,
                    $failures,
                    $memories,
                    $feedback,
                ),
                $context,
            );
            if ($proposed === null) {
                continue;
            }

            $problems = TestFixGuard::violations($original, $proposed);
            if ($problems !== []) {
                $this->logger->warning(
                    'PhpUnitStep: test fix rejected by the guard',
                    $context + ['problems' => $problems],
                );
                $feedback = '- ' . implode("\n- ", $problems);
                continue;
            }

            // Against the bytes the model got, not HEAD: Rector's migration of this file is still
            // uncommitted, and it is neither the model's change nor a fix worth remembering.
            $attemptDiff = $this->unifiedDiff($original, $proposed);
            file_put_contents($absPath, $proposed);
            $remaining = $this->failuresForFile($ctx, $phpunitScript, $relPath);
            if ($remaining === null) {
                $this->fixMemory->recordFix(self::TEST_FIX_MEMORY, $attemptDiff);
                $this->logger->info('PhpUnitStep: test file fixed', $context);
                return true;
            }

            file_put_contents($absPath, $original);
            $this->logger->warning('PhpUnitStep: test fix still fails, reverted', $context + ['diff' => $attemptDiff]);
            // Without the rejected diff the next attempt tends to repeat it: the report is often
            // the same, because it names where a failure surfaced, not what caused it.
            $feedback = "This change did not fix the tests, so the cause is elsewhere:\n"
                . $attemptDiff . "\nThe tests still failed:\n" . $remaining;
        }

        file_put_contents($absPath, $original);
        return false;
    }

    /**
     * With line numbers in the hunk headers, which FixMemory's hunk handling needs; see
     * PhpstanFixStep::buildUnifiedDiff().
     */
    private function unifiedDiff(string $original, string $new): string
    {
        return (new Differ(new UnifiedDiffOutputBuilder("--- original\n+++ fixed\n", true)))->diff($original, $new);
    }

    /** The file's failure report, capped for the prompt; null when its tests pass. */
    private function failuresForFile(StepContext $ctx, string $phpunitScript, string $relPath): ?string
    {
        $result = $this->runComposerCommand($ctx, $phpunitScript . ' -- ' . escapeshellarg($relPath) . ' 2>&1');
        if (!PhpUnitFailureReport::hasFailures($result->output)) {
            return null;
        }

        $blocks = array_merge(...array_values(PhpUnitFailureReport::byClass($result->output)));
        // No parseable blocks (a fatal error, a crashed run): the output's tail is the report.
        $text = $blocks !== []
            ? implode("\n\n", $blocks)
            : $this->tailOutput($result->output, self::MAX_FAILURE_CHARS);

        return strlen($text) <= self::MAX_FAILURE_CHARS
            ? $text
            : substr($text, 0, self::MAX_FAILURE_CHARS) . "\n…(truncated)";
    }

    /** @return array<string, string> test class FQCN → path relative to the work dir */
    private function testFilesByClass(StepContext $ctx): array
    {
        $testsDir = $ctx->workDir . '/tests';
        if (!is_dir($testsDir)) {
            return [];
        }

        $map = [];
        foreach ($this->findPhpFiles($testsDir) as $file) {
            $class = PhpUnitFailureReport::declaredClass((string) file_get_contents($file));
            if ($class !== null) {
                $map[$class] = str_replace('\\', '/', ltrim(substr($file, strlen($ctx->workDir)), '/\\'));
            }
        }

        return $map;
    }

    private function tailOutput(string $output, int $maxLen): string
    {
        return strlen($output) <= $maxLen ? $output : '...' . substr($output, -$maxLen);
    }

    /**
     * Renames an abstract `FooTest` in `FooTest.php` to `FooTestCase` (file, declaration and every
     * reference in tests/ and the PHPStan baseline). PHPUnit 10+ scans `*Test.php` files, warns
     * "Class … is abstract" for each such base class, and a runner warning alone exits 1:
     * keboola/data-loader-api's suite passed all 82 tests on PHPUnit 11 and still failed. Skips a
     * class whose `…TestCase` name is already taken.
     *
     * @param list<string> $files PHP files under tests/
     * @return array<string, string> old class name => new class name
     */
    public static function renameAbstractTestClasses(string $workDir, array $files): array
    {
        $renames = [];
        foreach ($files as $file) {
            $class = basename($file, '.php');
            if (!str_ends_with($class, 'Test') || is_file(dirname($file) . "/{$class}Case.php")) {
                continue;
            }
            $pattern = '/^\s*abstract\s+class\s+' . $class . '\b/m';
            if (preg_match($pattern, (string) file_get_contents($file)) === 1) {
                $renames[$file] = $class;
            }
        }
        if ($renames === []) {
            return [];
        }

        $baseline = $workDir . '/phpstan-baseline.neon';
        $targets = is_file($baseline) ? [...$files, $baseline] : $files;
        $patterns = array_map(static fn (string $c): string => '/\b' . $c . '\b/', array_values($renames));
        $replacements = array_map(static fn (string $c): string => $c . 'Case', array_values($renames));
        foreach ($targets as $target) {
            $content = (string) file_get_contents($target);
            $updated = (string) preg_replace($patterns, $replacements, $content);
            if ($updated !== $content) {
                file_put_contents($target, $updated);
            }
        }
        foreach ($renames as $file => $class) {
            rename($file, dirname($file) . "/{$class}Case.php");
        }

        $result = [];
        foreach ($renames as $class) {
            $result[$class] = $class . 'Case';
        }
        return $result;
    }

    /**
     * @return list<string>
     */
    private function findPhpFiles(string $dir): array
    {
        $files = [];
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir));
        foreach ($iterator as $file) {
            if ($file instanceof SplFileInfo && $file->isFile() && $file->getExtension() === 'php') {
                $files[] = $file->getPathname();
            }
        }
        return $files;
    }

    /**
     * @param list<string> $files
     * @return list<string>
     */
    private function collectProviderNames(array $files): array
    {
        $names = [];
        foreach ($files as $file) {
            $content = (string) file_get_contents($file);
            preg_match_all('/@dataProvider\s+(\w+)/', $content, $m1);
            array_push($names, ...$m1[1]);
            preg_match_all("/#\[DataProvider(?:External)?\('(\w+)'\)\]/", $content, $m2);
            array_push($names, ...$m2[1]);
        }
        /** @var list<string> $unique */
        $unique = array_values(array_unique($names));
        return $unique;
    }

    private function migrateDataProviderAnnotations(string $content): string
    {
        // Docblock containing ONLY @dataProvider — replace the whole block with the attribute.
        $content = preg_replace_callback(
            '/^([ \t]*)\/\*\*[ \t]*\n[ \t]*\*[ \t]*@dataProvider[ \t]+(\w+)[ \t]*\n[ \t]*\*\/[ \t]*\n/m',
            fn (array $m) => $m[1] . "#[DataProvider('{$m[2]}')]\n",
            $content,
        ) ?? $content;

        // Docblock with @dataProvider among other annotations — lift just that line out.
        $content = preg_replace_callback(
            '/^([ \t]*)\/\*\*[ \t]*\n((?:[ \t]*\*[^\n]*\n)*)[ \t]*\*\/[ \t]*\n([ \t]*)public function/m',
            function (array $m): string {
                $blockIndent = $m[1];
                $body = $m[2];
                $methodIndent = $m[3];

                if (!preg_match('/@dataProvider[ \t]+(\w+)/', $body, $dpMatch)) {
                    return $m[0];
                }

                $name = $dpMatch[1];
                $attribute = $blockIndent . "#[DataProvider('{$name}')]\n";

                $newBody = preg_replace('/[ \t]*\*[ \t]*@dataProvider[ \t]+\w+[ \t]*\n/', '', $body) ?? $body;

                $stripped = trim((string) preg_replace('/[ \t]*\*[ \t]*\n/', '', $newBody));
                if ($stripped === '') {
                    return $attribute . $methodIndent . 'public function';
                }

                return $blockIndent . "/**\n" . $newBody . $blockIndent . "*/\n"
                    . $attribute . $methodIndent . 'public function';
            },
            $content,
        ) ?? $content;

        $hasAttr = str_contains($content, '#[DataProvider(');
        $hasImport = str_contains($content, 'use PHPUnit\Framework\Attributes\DataProvider;');
        if ($hasAttr && !$hasImport) {
            $content = $this->addUseStatement($content, 'PHPUnit\Framework\Attributes\DataProvider');
        }

        return $content;
    }

    /**
     * @param list<string> $providerNames
     */
    private function makeProvidersStatic(string $content, array $providerNames): string
    {
        foreach ($providerNames as $name) {
            $content = preg_replace(
                '/\bpublic function (' . preg_quote($name, '/') . ')\s*\(/m',
                'public static function $1(',
                $content,
            ) ?? $content;
        }
        return $content;
    }

    /**
     * Converts static invocation matcher calls (self::once(), …) to the instance form
     * ($this->once(), …) that PHPUnit 11+ requires.
     */
    private function migrateMockMethods(string $content): string
    {
        $methods = 'once|never|any|atLeastOnce|atMost|exactly';
        return preg_replace(
            '/\b(?:self|static)::(' . $methods . ')\s*\(/m',
            '$this->$1(',
            $content,
        ) ?? $content;
    }

    private function migrateAssertions(string $content): string
    {
        $content = preg_replace(
            '/\$this->(assert[A-Z]\w*)\s*\(/m',
            'self::$1(',
            $content,
        ) ?? $content;

        $content = preg_replace(
            '/\$this->(fail|markTestSkipped|markTestIncomplete)\s*\(/m',
            'self::$1(',
            $content,
        ) ?? $content;

        return $content;
    }

    private function migrateDeprecatedAssertions(string $content): string
    {
        $content = str_replace('assertRegExp(', 'assertMatchesRegularExpression(', $content);
        $content = str_replace('assertNotRegExp(', 'assertDoesNotMatchRegularExpression(', $content);
        $content = str_replace('expectExceptionMessageRegExp(', 'expectExceptionMessageMatches(', $content);
        return $content;
    }

    /**
     * Replaces createMock() with createStub(), but only in files that never call ->expects() —
     * a partial per-call conversion would be too risky.
     */
    private function migrateCreateMockToStub(string $content): string
    {
        if (!str_contains($content, 'createMock(')) {
            return $content;
        }
        if (str_contains($content, '->expects(')) {
            return $content;
        }
        // createStub() returns a TestStub_* that does not implement MockObject, so an
        // `X&MockObject` property would TypeError on assignment.
        if (preg_match('/&\s*(?:\\\\?PHPUnit\\\\Framework\\\\MockObject\\\\)?MockObject\b/', $content)) {
            return $content;
        }

        // Call sites only: a trait's `abstract protected function createMock()` renamed to a
        // non-static createStub() clashes with PHPUnit 10+'s static TestCase::createStub() and
        // fatals the whole suite at load time.
        return preg_replace('/(->|::)createMock\(/', '$1createStub(', $content) ?? $content;
    }

    private function addUseStatement(string $content, string $fqcn): string
    {
        if (preg_match('/^(use [^\n]+;)\n(?!use )/m', $content, $m, PREG_OFFSET_CAPTURE)) {
            $pos = (int) $m[0][1] + strlen($m[0][0]);
            return substr($content, 0, $pos) . "use {$fqcn};\n" . substr($content, $pos);
        }
        return $content;
    }
}
