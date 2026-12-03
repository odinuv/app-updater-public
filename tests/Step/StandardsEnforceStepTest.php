<?php

declare(strict_types=1);

namespace App\Tests\Step;

use App\Step\StandardsEnforceStep;
use App\Step\StepContext;
use App\Step\StepStatus;
use App\Support\ShellRunner;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class StandardsEnforceStepTest extends TestCase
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
            @chmod($path, 0777);
            is_dir($path) ? $this->rrmdir($path) : @unlink($path);
        }
        @rmdir($dir);
    }

    private function step(): StandardsEnforceStep
    {
        return new StandardsEnforceStep(new ShellRunner(new NullLogger()), new NullLogger());
    }

    private function ctx(): StepContext
    {
        return new StepContext($this->tmpDir, 'composer', 'composer ci', '8.4', isLibrary: true);
    }

    private function sh(string $cmd): void
    {
        exec($cmd . ' 2>&1');
    }

    private function initRepo(): void
    {
        $this->tmpDir = dirname(__DIR__, 2) . '/var/se-tests/se-' . bin2hex(random_bytes(6));
        mkdir($this->tmpDir, 0777, true);
        $dir = escapeshellarg($this->tmpDir);
        $this->sh("cd $dir && git init -q && git config user.email t@t.t && git config user.name t");
    }

    private function commit(string $relPath, string $content): void
    {
        file_put_contents($this->tmpDir . '/' . $relPath, $content);
        $dir = escapeshellarg($this->tmpDir);
        $rel = escapeshellarg($relPath);
        $this->sh("cd $dir && git add $rel && git commit -q -m add");
    }

    // ── phpstan.neon rename ───────────────────────────────────────────────────

    public function testRenamesPhpstanNeonToDist(): void
    {
        $this->initRepo();
        $content = "parameters:\n    level: max\n";
        $this->commit('phpstan.neon', $content);

        $result = $this->step()->run($this->ctx());

        self::assertSame(StepStatus::Success, $result->status);
        self::assertFileExists($this->tmpDir . '/phpstan.neon.dist');
        self::assertFileDoesNotExist($this->tmpDir . '/phpstan.neon');
        self::assertSame($content, file_get_contents($this->tmpDir . '/phpstan.neon.dist'));
        self::assertContains('phpstan.neon', $result->changedFiles);
        self::assertContains('phpstan.neon.dist', $result->changedFiles);

        $status = [];
        exec('cd ' . escapeshellarg($this->tmpDir) . ' && git status --porcelain 2>&1', $status);
        self::assertStringContainsString('phpstan.neon.dist', implode("\n", $status));
    }

    public function testUpdatesComposerScriptReferenceWhenRenaming(): void
    {
        $this->initRepo();
        $this->commit('phpstan.neon', "parameters:\n    level: max\n");
        $composer = <<<'JSON'
            {
                "scripts": {
                    "phpstan": "phpstan analyse --no-progress -c phpstan.neon"
                }
            }
            JSON;
        $this->commit('composer.json', $composer);

        $result = $this->step()->run($this->ctx());

        self::assertSame(StepStatus::Success, $result->status);
        $written = (string) file_get_contents($this->tmpDir . '/composer.json');
        self::assertStringContainsString('-c phpstan.neon.dist', $written);
        self::assertDoesNotMatchRegularExpression('/phpstan\.neon(?!\.dist)/', $written);
        self::assertContains('composer.json', $result->changedFiles);
    }

    public function testNothingToDoWhenDistExistsAndNoDeprecatedPackages(): void
    {
        $this->initRepo();
        $this->commit('phpstan.neon.dist', "parameters:\n    level: max\n");

        $result = $this->step()->run($this->ctx());

        self::assertSame(StepStatus::NothingToDo, $result->status);
        self::assertFileExists($this->tmpDir . '/phpstan.neon.dist');
    }

    public function testLeavesDistUntouchedWhenBothExist(): void
    {
        $this->initRepo();
        $this->commit('phpstan.neon.dist', "dist\n");
        $this->commit('phpstan.neon', "local\n");

        $result = $this->step()->run($this->ctx());

        self::assertSame(StepStatus::NothingToDo, $result->status);
        self::assertSame("dist\n", file_get_contents($this->tmpDir . '/phpstan.neon.dist'));
        self::assertFileExists($this->tmpDir . '/phpstan.neon');
    }

    // ── deprecated dev-package removal ────────────────────────────────────────

    public function testRemovesSemproPackage(): void
    {
        $this->initRepo();
        $composer = <<<'JSON'
            {
                "require-dev": {
                    "phpunit/phpunit": "^9.5",
                    "sempro/phpunit-pretty-print": "^1.4"
                }
            }
            JSON;
        $this->commit('composer.json', $composer);

        $result = $this->step()->run($this->ctx());

        self::assertSame(StepStatus::Success, $result->status);
        $written = (string) file_get_contents($this->tmpDir . '/composer.json');
        self::assertStringNotContainsString('sempro/phpunit-pretty-print', $written);
        self::assertStringContainsString('phpunit/phpunit', $written);
        self::assertContains('composer.json', $result->changedFiles);
    }

    public function testKeepsLegitimateCustomPrinter(): void
    {
        $this->initRepo();
        $this->commit(
            'composer.json',
            "{\n    \"require-dev\": {\n        \"sempro/phpunit-pretty-print\": \"^1.4\"\n    }\n}\n",
        );
        $phpunit = "<?xml version=\"1.0\"?>\n<phpunit printerClass=\"App\\Test\\MyPrinter\">\n</phpunit>\n";
        $this->commit('phpunit.xml.dist', $phpunit);

        $this->step()->run($this->ctx());

        // A non-sempro printer must be left intact.
        $written = (string) file_get_contents($this->tmpDir . '/phpunit.xml.dist');
        self::assertStringContainsString('printerClass="App\Test\MyPrinter"', $written);
    }
}
