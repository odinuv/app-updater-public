<?php

declare(strict_types=1);

namespace App\Tests\Step;

use App\Agent\CodeFixerAgent;
use App\Log\TokenTracker;
use App\Step\ServicingStep;
use App\Step\StepContext;
use App\Step\StepStatus;
use App\Support\ShellRunner;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\AI\Agent\AgentInterface;

final class ServicingStepTest extends TestCase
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

    private function step(): ServicingStep
    {
        $agent = $this->createStub(AgentInterface::class);
        $codeFixer = new CodeFixerAgent($agent, $agent, new TokenTracker(), dirname(__DIR__, 2));
        return new ServicingStep(new ShellRunner(new NullLogger()), new NullLogger(), $codeFixer);
    }

    public function testPrerequisiteFailedWhenNoTargetPhpVersion(): void
    {
        $ctx = new StepContext(__DIR__, 'composer', 'composer ci', '8.1', isLibrary: true);
        $result = $this->step()->run($ctx);
        self::assertSame(StepStatus::PrerequisiteFailed, $result->status);
    }

    public function testWorkDirRelativePathClimbsOutOfSubdir(): void
    {
        $step = $this->step();
        self::assertSame('docker-compose.yml', $step->workDirRelativePath('', 'docker-compose.yml'));
        self::assertSame('../../docker-compose.yml', $step->workDirRelativePath('libs/blitzschmiede', 'docker-compose.yml'));
        self::assertSame(
            '../../../.github/workflows/lib-x.yml',
            $step->workDirRelativePath('a/b/c', '.github/workflows/lib-x.yml'),
        );
    }

    public function testAcceptsComposeEditThatKeepsSameServices(): void
    {
        $old = "services:\n  dev:\n    image: a\n  web:\n    image: b\n";
        $new = "services:\n  dev:\n    image: c\n  web:\n    image: b\n";
        self::assertTrue($this->step()->isAcceptableEdit('docker-compose.yml', $old, $new));
    }

    public function testRejectsComposeEditThatDropsAService(): void
    {
        $old = "services:\n  dev:\n    image: a\n  web:\n    image: b\n";
        $new = "services:\n  dev:\n    image: c\n";
        self::assertFalse($this->step()->isAcceptableEdit('docker-compose.yml', $old, $new));
    }

    public function testRejectsInvalidYaml(): void
    {
        $old = "services:\n  dev:\n    image: a\n";
        $new = "services: [1, 2\n  broken";
        self::assertFalse($this->step()->isAcceptableEdit('docker-compose.yml', $old, $new));
    }

    public function testAcceptsValidWorkflowEdit(): void
    {
        $old = "jobs:\n  tests:\n    steps:\n      - run: php 8.1\n";
        $new = "jobs:\n  tests:\n    steps:\n      - run: php 8.4\n";
        self::assertTrue($this->step()->isAcceptableEdit('.github/workflows/lib-x.yml', $old, $new));
    }

    public function testCollectComposeDockerfilesReadsReferencedDockerfile(): void
    {
        $root = sys_get_temp_dir() . '/svc-' . bin2hex(random_bytes(6));
        $this->tmpDir = $root;
        mkdir($root, 0777, true);
        $compose = "services:\n  ci:\n    build:\n      context: .\n      target: app\n    command: [composer, ci]\n";
        file_put_contents($root . '/docker-compose.yml', $compose);
        file_put_contents($root . '/Dockerfile', "FROM php:8.2-apache AS base\n");

        $ctx = $this->step()->collectComposeDockerfiles($root . '/docker-compose.yml', $compose);

        self::assertStringContainsString('=== ./Dockerfile ===', $ctx);
        self::assertStringContainsString('FROM php:8.2-apache', $ctx);
    }

    public function testCollectComposeDockerfilesReturnsEmptyForImageOnlyServices(): void
    {
        $root = sys_get_temp_dir() . '/svc-' . bin2hex(random_bytes(6));
        $this->tmpDir = $root;
        mkdir($root, 0777, true);
        $compose = "services:\n  db:\n    image: mysql:8.4\n";
        file_put_contents($root . '/docker-compose.yml', $compose);

        self::assertSame('', $this->step()->collectComposeDockerfiles($root . '/docker-compose.yml', $compose));
    }

    public function testCollectComposeDockerfilesSkipsMissingDockerfile(): void
    {
        $root = sys_get_temp_dir() . '/svc-' . bin2hex(random_bytes(6));
        $this->tmpDir = $root;
        mkdir($root, 0777, true);
        $compose = "services:\n  ci:\n    build:\n      context: .\n";
        file_put_contents($root . '/docker-compose.yml', $compose);

        self::assertSame('', $this->step()->collectComposeDockerfiles($root . '/docker-compose.yml', $compose));
    }

}
