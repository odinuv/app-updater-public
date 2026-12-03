<?php

declare(strict_types=1);

namespace App\Tests\Step;

use App\Step\PhpstanStep;
use App\Step\StepContext;
use App\Step\StepStatus;
use App\Support\ShellRunner;
use App\Support\TargetVersions;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class PhpstanStepTest extends TestCase
{
    private string $tmpDir = '';

    protected function tearDown(): void
    {
        if ($this->tmpDir !== '' && is_dir($this->tmpDir)) {
            $this->rrmdir($this->tmpDir);
        }
        parent::tearDown();
    }

    private function rrmdir(string $dir): void
    {
        foreach ((array) scandir($dir) as $entry) {
            if ($entry === '.' || $entry === '..' || !is_string($entry)) {
                continue;
            }
            $path = $dir . '/' . $entry;
            is_dir($path) ? $this->rrmdir($path) : @unlink($path);
        }
        @rmdir($dir);
    }

    private function step(): PhpstanStep
    {
        return new PhpstanStep(
            new ShellRunner(new NullLogger()),
            new NullLogger(),
            new TargetVersions(dirname(__DIR__, 2)),
        );
    }

    private function ctxFor(string $dir, string $skeletonPath = ''): StepContext
    {
        return new StepContext($dir, 'composer', 'composer ci', '8.4', isLibrary: true, skeletonPath: $skeletonPath);
    }

    private function ctxForLibrary(bool $isLibrary): StepContext
    {
        return new StepContext('/code', 'composer', 'composer ci', '8.4', isLibrary: $isLibrary);
    }

    private function makeDir(): string
    {
        $this->tmpDir = sys_get_temp_dir() . '/pst-' . bin2hex(random_bytes(6));
        mkdir($this->tmpDir, 0777, true);
        return $this->tmpDir;
    }

    public function testUsesEnvScriptWhenEnvNeonPresent(): void
    {
        $dir = $this->makeDir();
        file_put_contents($dir . '/phpstan.neon.dist', "parameters:\n");
        file_put_contents($dir . '/phpstan-dev.neon', "includes:\n    - phpstan.neon.dist\n");

        $script = $this->step()->resolvePhpstanScript($this->ctxFor($dir));

        self::assertStringContainsString('-c phpstan-${APP_ENV}.neon', $script);
    }

    public function testUsesPlainScriptWhenNoEnvNeon(): void
    {
        $dir = $this->makeDir();
        file_put_contents($dir . '/phpstan.neon.dist', "parameters:\n");
        // A generated baseline must NOT count as an env-specific config.
        file_put_contents($dir . '/phpstan-baseline.neon', "parameters:\n");

        $script = $this->step()->resolvePhpstanScript($this->ctxFor($dir));

        self::assertStringNotContainsString('-c ', $script);
        self::assertStringContainsString('phpstan analyse', $script);
    }

    public function testLibraryUsesFullUpdateCommand(): void
    {
        // A lock-less library (config.lock: false) cannot run a partial `composer update
        // <pkg>` — composer refuses without a lock file. Libraries get a full update.
        $cmd = $this->step()->buildPhpstanUpdateCommand(
            $this->ctxForLibrary(true),
            ['phpstan/phpstan', 'phpstan/phpstan-phpunit'],
        );

        self::assertSame('update --no-interaction 2>&1', $cmd);
    }

    public function testApplicationUsesPartialUpdateCommand(): void
    {
        $cmd = $this->step()->buildPhpstanUpdateCommand(
            $this->ctxForLibrary(false),
            ['phpstan/phpstan', 'phpstan/phpstan-phpunit'],
        );

        self::assertStringContainsString('phpstan/phpstan', $cmd);
        self::assertStringContainsString('phpstan/phpstan-phpunit', $cmd);
        self::assertStringContainsString('--with-dependencies', $cmd);
    }

    public function testSyncProceedsWithoutMergeWhenNoSkeleton(): void
    {
        $dir = $this->makeDir();
        $original = "parameters:\n    level: max\n";
        file_put_contents($dir . '/phpstan.neon.dist', $original);

        // No skeleton path: the repo's own phpstan.neon.dist is canonical — proceed (null),
        // leaving it untouched, rather than failing the prerequisite.
        $result = $this->step()->syncNeonConfig($this->ctxFor($dir, skeletonPath: ''));

        self::assertNull($result);
        self::assertSame($original, file_get_contents($dir . '/phpstan.neon.dist'));
    }

    public function testSyncPrerequisiteFailsWhenTargetHasNoDist(): void
    {
        $dir = $this->makeDir();

        $result = $this->step()->syncNeonConfig($this->ctxFor($dir, skeletonPath: ''));

        self::assertNotNull($result);
        self::assertSame(StepStatus::PrerequisiteFailed, $result->status);
    }

    public function testSyncMergesWhenSkeletonPresent(): void
    {
        $dir = $this->makeDir();
        $skeleton = $dir . '/skeleton';
        mkdir($skeleton, 0777, true);
        file_put_contents($dir . '/phpstan.neon.dist', "parameters:\n    level: max\n");
        file_put_contents($skeleton . '/phpstan.neon.dist', "parameters:\n    level: 6\n");

        $result = $this->step()->syncNeonConfig($this->ctxFor($dir, skeletonPath: $skeleton));

        self::assertNull($result);
        // The skeleton wins where both set a parameter.
        self::assertStringContainsString('6', (string) file_get_contents($dir . '/phpstan.neon.dist'));
    }

    public function testRenamesPhpstanSymfonyKeysToCamelCase(): void
    {
        $neon = <<<'NEON'
            includes:
                - phpstan.neon.dist

            parameters:
                symfony:
                    container_xml_path: var/cache/dev/App_KernelDevDebugContainer.xml
                    console_application_loader: tests/console-application.php
            NEON;

        $out = $this->step()->renameSymfonyConfigKeys($neon);

        self::assertStringContainsString('containerXmlPath: var/cache/dev/App_KernelDevDebugContainer.xml', $out);
        self::assertStringContainsString('consoleApplicationLoader: tests/console-application.php', $out);
        self::assertStringNotContainsString('container_xml_path', $out);
        self::assertStringNotContainsString('console_application_loader', $out);
        // Untouched lines preserved.
        self::assertStringContainsString('- phpstan.neon.dist', $out);
    }

    public function testRenameSymfonyKeysLeavesCamelCaseAndOtherContentUntouched(): void
    {
        $neon = "parameters:\n    symfony:\n        containerXmlPath: x\n    level: max\n";
        self::assertSame($neon, $this->step()->renameSymfonyConfigKeys($neon));
    }

    public function testSyncAddsExtensionIncludesForRequireDevPhpstanExtensions(): void
    {
        $dir = $this->makeDir();
        file_put_contents($dir . '/phpstan.neon.dist', "parameters:\n    level: max\n");
        file_put_contents(
            $dir . '/composer.json',
            "{\n    \"require-dev\": {\n"
            . "        \"phpstan/phpstan\": \"^2.1\",\n"
            . "        \"phpstan/phpstan-phpunit\": \"^2.0\",\n"
            . "        \"phpstan/phpstan-symfony\": \"^2.0\"\n"
            . "    }\n}\n",
        );

        $result = $this->step()->syncNeonConfig($this->ctxFor($dir, skeletonPath: ''));

        self::assertNull($result);
        $written = (string) file_get_contents($dir . '/phpstan.neon.dist');
        self::assertStringContainsString('vendor/phpstan/phpstan-phpunit/extension.neon', $written);
        self::assertStringContainsString('vendor/phpstan/phpstan-symfony/extension.neon', $written);
        // The core phpstan/phpstan ships no extension.neon — must not be included.
        self::assertStringNotContainsString('vendor/phpstan/phpstan/extension.neon', $written);
    }

    public function testSyncSkipsRulesOnlyPhpstanPackageWithNoExtensionNeon(): void
    {
        $dir = $this->makeDir();
        file_put_contents($dir . '/phpstan.neon.dist', "parameters:\n    level: max\n");
        file_put_contents(
            $dir . '/composer.json',
            "{\n    \"require-dev\": {\n"
            . "        \"phpstan/phpstan\": \"^2.1\",\n"
            . "        \"phpstan/phpstan-doctrine\": \"^2.0\",\n"
            . "        \"phpstan/phpstan-strict-rules\": \"^2.0\"\n"
            . "    }\n}\n",
        );
        // Real packaging: doctrine ships extension.neon; strict-rules ships ONLY rules.neon and
        // has no extension.neon (the exact shape that made the analyser abort with
        // "extension.neon is missing or is not readable").
        mkdir($dir . '/vendor/phpstan/phpstan-doctrine', 0777, true);
        file_put_contents($dir . '/vendor/phpstan/phpstan-doctrine/extension.neon', "\n");
        mkdir($dir . '/vendor/phpstan/phpstan-strict-rules', 0777, true);
        file_put_contents($dir . '/vendor/phpstan/phpstan-strict-rules/rules.neon', "\n");

        $result = $this->step()->syncNeonConfig($this->ctxFor($dir, skeletonPath: ''));

        self::assertNull($result);
        $written = (string) file_get_contents($dir . '/phpstan.neon.dist');
        // The type-inference extension is enabled.
        self::assertStringContainsString('vendor/phpstan/phpstan-doctrine/extension.neon', $written);
        // The rules-only package must not be referenced at all — neither the nonexistent
        // extension.neon (fatal) nor a force-enabled rules.neon (unwanted opt-in).
        self::assertStringNotContainsString('phpstan-strict-rules', $written);
    }

    public function testSyncStripsPhpstan2RemovedParamsWhenNoSkeleton(): void
    {
        $dir = $this->makeDir();
        file_put_contents(
            $dir . '/phpstan.neon.dist',
            "parameters:\n    level: max\n    checkMissingIterableValueType: false\n    paths:\n        - src\n",
        );

        $result = $this->step()->syncNeonConfig($this->ctxFor($dir, skeletonPath: ''));

        self::assertNull($result);
        $written = (string) file_get_contents($dir . '/phpstan.neon.dist');
        self::assertStringNotContainsString('checkMissingIterableValueType', $written);
        // Untouched parameters survive.
        self::assertStringContainsString('level: max', $written);
        self::assertStringContainsString('src', $written);
    }

    public function testSyncDropsExcludePathsThatNoLongerExist(): void
    {
        $dir = $this->makeDir();
        mkdir($dir . '/tests/stubs', 0777, true);
        file_put_contents(
            $dir . '/phpstan.neon.dist',
            "parameters:\n    level: max\n    excludePaths:\n"
            . "        - tests/DoctrineMigrations/Version20230323150450Test.php\n"
            . "        - tests/stubs\n"
            . "        - tests/*/Fixtures/*\n"
            . "        - tests/Generated (?)\n",
        );
        file_put_contents(
            $dir . '/phpstan-dev.neon',
            "parameters:\n    excludePaths:\n        analyse:\n            - src/Gone.php\n"
            . "        analyseAndScan:\n            - tests/stubs\n",
        );

        $result = $this->step()->syncNeonConfig($this->ctxFor($dir, skeletonPath: ''));

        self::assertNull($result);
        $dist = (string) file_get_contents($dir . '/phpstan.neon.dist');
        self::assertStringNotContainsString('Version20230323150450Test', $dist);
        // An existing path, a pattern and an entry PHPStan already treats as optional all stay.
        self::assertStringContainsString('tests/stubs', $dist);
        self::assertStringContainsString('tests/*/Fixtures/*', $dist);
        // NEON parses `path (?)` as an entity and re-encodes it without the space.
        self::assertStringContainsString('tests/Generated(?)', $dist);

        $env = (string) file_get_contents($dir . '/phpstan-dev.neon');
        self::assertStringNotContainsString('src/Gone.php', $env);
        self::assertStringContainsString('tests/stubs', $env);
    }

    public function testKeepsRepoStubWhenTheDuplicateIsAnotherRepoFile(): void
    {
        $dir = $this->makeDir();
        file_put_contents($dir . '/phpstan.neon.dist', "parameters:\n    stubFiles:\n        - stubs/A.stub\n");
        $untouched = (string) file_get_contents($dir . '/phpstan.neon.dist');
        $output = "  Line   stubs/A.stub\n ------ ----\n  5      Class Foo declared multiple times:\n"
            . "         - src/Foo.php:7\n         🪪  class.duplicate (non-ignorable)\n";

        $this->step()->removeStubsDuplicatedByExtensions($this->ctxFor($dir), $output);

        self::assertSame($untouched, file_get_contents($dir . '/phpstan.neon.dist'));
    }

    public function testSyncMovesSpecificIgnoresOutOfEveryConfigWhenNoSkeleton(): void
    {
        // keboola/job-queue's output-mapping config: a blanket category ignore next to path-pinned
        // workarounds a dependency bump had made obsolete.
        $dir = $this->makeDir();
        $ignores = <<<'NEON'
    ignoreErrors:
        - identifier: missingType.iterableValue
        -
            identifier: method.nonObject
            path: src/ConfigDefinition.php

NEON;
        file_put_contents($dir . '/phpstan.neon.dist', "parameters:\n    level: max\n" . $ignores);
        file_put_contents($dir . '/phpstan-dev.neon', "parameters:\n" . $ignores);
        $untouchedEnv = "# kept verbatim\nincludes:\n    - phpstan.neon.dist\n";
        file_put_contents($dir . '/phpstan-test.neon', $untouchedEnv);

        $result = $this->step()->syncNeonConfig($this->ctxFor($dir, skeletonPath: ''));

        self::assertNull($result);
        foreach (['phpstan.neon.dist', 'phpstan-dev.neon'] as $file) {
            $written = (string) file_get_contents($dir . '/' . $file);
            self::assertStringContainsString('missingType.iterableValue', $written, $file);
            self::assertStringNotContainsString('method.nonObject', $written, $file);
        }
        // A config with nothing to move is not round-tripped, so its comments survive.
        self::assertSame($untouchedEnv, file_get_contents($dir . '/phpstan-test.neon'));
    }
}
