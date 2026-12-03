<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Log\RunReport;
use App\Support\EphemeralBuildRetry;
use App\Support\ShellRunner;
use App\Support\StaleBaselinePruner;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use ReflectionMethod;

final class EphemeralBuildRetryTest extends TestCase
{
    private string $tmpDir = '';

    private ?StaleBaselinePruner $pruner = null;

    protected function tearDown(): void
    {
        if ($this->tmpDir !== '' && is_dir($this->tmpDir)) {
            $this->rrmdir($this->tmpDir);
        }
        parent::tearDown();
    }

    private function retry(): EphemeralBuildRetry
    {
        $projectDir = dirname(__DIR__, 2); // app-updater root, so config/ephemeral_test_errors.php loads
        $shell = new ShellRunner(new NullLogger());
        $this->pruner = new StaleBaselinePruner($shell);
        return new EphemeralBuildRetry($shell, new NullLogger(), $projectDir, new RunReport(), $this->pruner);
    }

    private function invoke(EphemeralBuildRetry $obj, string $method, mixed ...$args): mixed
    {
        return (new ReflectionMethod(EphemeralBuildRetry::class, $method))->invoke($obj, ...$args);
    }

    private function makeWorkDirWithLog(string $relPath, string $content): string
    {
        $this->tmpDir = sys_get_temp_dir() . '/ebr-test-' . bin2hex(random_bytes(6));
        $full = $this->tmpDir . '/' . $relPath;
        mkdir(dirname($full), 0777, true);
        file_put_contents($full, $content);
        return $this->tmpDir;
    }

    private function makeSameDriveWorkDir(string $relPath, string $content): string
    {
        $this->tmpDir = dirname(__DIR__, 2) . '/var/test-tmp/ebr-' . bin2hex(random_bytes(6));
        mkdir($this->tmpDir, 0777, true);
        file_put_contents($this->tmpDir . '/' . $relPath, $content);
        return $this->tmpDir;
    }

    private function rrmdir(string $dir): void
    {
        $items = scandir($dir) ?: [];
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $dir . '/' . $item;
            is_dir($path) ? $this->rrmdir($path) : @unlink($path);
        }
        @rmdir($dir);
    }

    public function testMatchesKnownEphemeralString(): void
    {
        $hit = (bool) $this->invoke(
            $this->retry(),
            'matchesAnyPattern',
            'boom: Failed to get workspace credentials at Client.php',
        );
        self::assertTrue($hit);
    }

    public function testOnlyIgnoredFailuresPassTheGate(): void
    {
        $retry = $this->retry(); // real config/ignored_tests.php
        $ignored = 'App\Tests\Controller\Variables\CreateVariableActionFunctionalTest::testCreateVariable';

        self::assertTrue($this->invoke($retry, 'onlyIgnoredTestsFailed', [$ignored]));
        self::assertFalse($this->invoke($retry, 'onlyIgnoredTestsFailed', [$ignored, 'App\Tests\FooTest::testBar']));
        // Exit 1 with no parsed failures (a phpcs error, a crash) is never ignored.
        self::assertFalse($this->invoke($retry, 'onlyIgnoredTestsFailed', []));
    }

    public function testIgnoredFailureParsesFromPhpunitOutput(): void
    {
        $output = "There was 1 failure:\n\n"
            . "1) App\\Tests\\Controller\\Variables\\CreateVariableActionFunctionalTest::testCreateVariable\n"
            . "Failed asserting that actual size 0 matches expected size 1.\n\nFAILURES!\n";
        $retry = $this->retry();

        $failed = $this->invoke($retry, 'parseFailedTests', $output);

        self::assertTrue($this->invoke($retry, 'onlyIgnoredTestsFailed', $failed));
    }

    public function testPhpunitErrorKeepsAnIgnoredFailureFromPassingTheGate(): void
    {
        // PHPUnit 11 reports an invalid data provider under its own "PHPUnit error" heading.
        $output = "There was 1 PHPUnit error:\n\n"
            . "1) App\\Tests\\FooTest::testBar\n"
            . "The data provider specified for App\\Tests\\FooTest::testBar is invalid\n\n--\n\n"
            . "There was 1 failure:\n\n"
            . "1) App\\Tests\\Controller\\Variables\\CreateVariableActionFunctionalTest::testCreateVariable\n"
            . "Failed asserting that actual size 0 matches expected size 1.\n\nFAILURES!\n";
        $retry = $this->retry();

        $failed = $this->invoke($retry, 'parseFailedTests', $output);

        self::assertIsArray($failed);
        self::assertContains('App\Tests\FooTest::testBar', $failed);
        self::assertFalse($this->invoke($retry, 'onlyIgnoredTestsFailed', $failed));
    }

    public function testDoesNotMatchUnrelatedString(): void
    {
        $hit = (bool) $this->invoke($this->retry(), 'matchesAnyPattern', 'AssertionError: expected 1 got 2');
        self::assertFalse($hit);
    }

    public function testLogsContainEphemeralMatchReadsVarLog(): void
    {
        $workDir = $this->makeWorkDirWithLog('var/log/test1.log', "line\nFailed to get workspace credentials\nmore\n");
        $hit = (bool) $this->invoke($this->retry(), 'logsContainEphemeralMatch', $workDir);
        self::assertTrue($hit);
    }

    public function testLogsContainEphemeralMatchFalseWhenClean(): void
    {
        $workDir = $this->makeWorkDirWithLog('var/log/test1.log', "everything is fine here\n");
        $hit = (bool) $this->invoke($this->retry(), 'logsContainEphemeralMatch', $workDir);
        self::assertFalse($hit);
    }

    public function testLogsContainEphemeralMatchFalseWhenNoLogDir(): void
    {
        $this->tmpDir = sys_get_temp_dir() . '/ebr-test-' . bin2hex(random_bytes(6));
        mkdir($this->tmpDir, 0777, true);
        $hit = (bool) $this->invoke($this->retry(), 'logsContainEphemeralMatch', $this->tmpDir);
        self::assertFalse($hit);
    }

    public function testCleanLogDirectoriesRemovesLogFilesButKeepsDir(): void
    {
        $workDir = $this->makeWorkDirWithLog('var/log/test1.log', 'anything');
        file_put_contents($workDir . '/var/log/test2.log', 'anything2');

        $this->invoke($this->retry(), 'cleanLogDirectories', $workDir);

        self::assertDirectoryExists($workDir . '/var/log');
        self::assertFileDoesNotExist($workDir . '/var/log/test1.log');
        self::assertFileDoesNotExist($workDir . '/var/log/test2.log');
    }

    public function testPrunesStaleBaselineEntriesOnceAndRetries(): void
    {
        $baseline = "parameters:\n    ignoreErrors:\n        -\n            message: '#^x$#'\n";
        $workDir  = $this->makeSameDriveWorkDir('phpstan-baseline.neon', $baseline);
        file_put_contents($workDir . '/phpstan.neon.dist', "includes:\n    - phpstan-baseline.neon\n");
        // Fake build: fails with only a stale baseline entry until the fake regeneration ran.
        file_put_contents($workDir . '/build.php', implode("\n", [
            '<?php',
            'if (file_exists(__DIR__ . "/regenerated")) { echo "ok"; exit(0); }',
            'echo "Ignored error pattern #^x$# was not matched in reported errors.\n";',
            'echo "🪪  ignore.unmatched\n [ERROR] Found 1 error\n";',
            'exit(1);',
        ]));
        // Fake `composer`: `phpstan -- --generate-baseline=…` keeps one real entry and marks the run.
        file_put_contents($workDir . '/composer.php', implode("\n", [
            '<?php',
            'touch(__DIR__ . "/regenerated");',
            'file_put_contents(__DIR__ . "/phpstan-baseline.neon", '
                . '"parameters:\n    ignoreErrors:\n        -\n            message: \'#^y$#\'\n");',
        ]));

        $result = $this->retry()->run($workDir, 'php build.php', 'test', 'php composer.php');

        self::assertTrue($result->successful(), $result->output);
        self::assertNotNull($this->pruner);
        self::assertSame(['phpstan-baseline.neon', 'phpstan.neon.dist'], $this->pruner->drainPrunedFiles());
        self::assertStringContainsString("'#^y$#'", (string) file_get_contents($workDir . '/phpstan-baseline.neon'));
    }

    public function testNoPruningWithoutComposerCommand(): void
    {
        $workDir = $this->makeSameDriveWorkDir('phpstan-baseline.neon', "parameters:\n    ignoreErrors: []\n");
        file_put_contents(
            $workDir . '/build.php',
            '<?php echo "🪪  ignore.unmatched\n [ERROR] Found 1 error\n"; exit(1);',
        );

        $result = $this->retry()->run($workDir, 'php build.php', 'test');

        self::assertFalse($result->successful());
        self::assertStringContainsString('ignore.unmatched', $result->output, 'the fake build must actually run');
        self::assertNotNull($this->pruner);
        self::assertSame([], $this->pruner->drainPrunedFiles());
    }
}
