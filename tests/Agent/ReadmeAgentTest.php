<?php

declare(strict_types=1);

namespace App\Tests\Agent;

use App\Agent\ReadmeAgent;
use App\Log\TokenTracker;
use App\Support\ShellRunner;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\AI\Agent\AgentInterface;

final class ReadmeAgentTest extends TestCase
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

    private function sh(string $cmd): void
    {
        exec($cmd . ' 2>&1');
    }

    private function initRepo(): string
    {
        $root = dirname(__DIR__, 2) . '/var/readme-tests/r-' . bin2hex(random_bytes(6));
        mkdir($root, 0777, true);
        $this->tmpDir = $root;
        $arg = escapeshellarg($root);
        $this->sh("cd $arg && git init -q && git config user.email t@t.t && git config user.name t");
        return $root;
    }

    private function agent(): ReadmeAgent
    {
        return new ReadmeAgent(
            $this->createStub(AgentInterface::class),
            dirname(__DIR__, 2),
            new TokenTracker(),
            new ShellRunner(new NullLogger()),
        );
    }

    public function testReturnsNullWhenNoComposeFile(): void
    {
        $root = $this->initRepo();
        self::assertNull($this->agent()->gatherBuildEnvContext($root));
    }
}
