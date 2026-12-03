<?php

declare(strict_types=1);

namespace App\Tests\Orchestration;

use App\Agent\PrDescriptionAgent;
use App\Command\OpenPrCommand;
use App\Log\TokenTracker;
use App\Orchestration\PrPublisher;
use App\Support\ShellRunner;
use App\Tests\GitHub\FakeGitHubClient;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\AI\Agent\AgentInterface;
use Symfony\Component\Console\Tester\CommandTester;

final class OpenPrCommandTest extends TestCase
{
    private string $dir = '';

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/open-pr-' . uniqid('', true);
        mkdir($this->dir . '/logs', 0777, true);
    }

    protected function tearDown(): void
    {
        @unlink($this->dir . '/history.json');
        @rmdir($this->dir . '/logs');
        @rmdir($this->dir);
    }

    /** @return array<string, string> */
    private function options(string $unitPath): array
    {
        return [
            '--log-dir'     => $this->dir . '/logs',
            '--checkout'    => $this->dir,
            '--repo'        => 'keboola/api-bundle',
            '--slug'        => 'api-bundle',
            '--unit-path'   => $unitPath,
            '--base-branch' => 'main',
            '--branch'      => 'automated-update/api-bundle/2026-10-10-1',
            '--run-url'     => 'https://example.test/run',
            '--updater-sha' => 'abc',
            '--history'     => $this->dir . '/history.json',
            '--dry-run'     => '1',
        ];
    }

    private function tester(): CommandTester
    {
        $tracker = new TokenTracker();
        $command = new OpenPrCommand(
            new PrPublisher(new FakeGitHubClient()),
            new PrDescriptionAgent($this->createStub(AgentInterface::class), $this->dir, $tracker, new NullLogger()),
            new ShellRunner(new NullLogger()),
            $tracker,
            $this->dir,
        );
        return new CommandTester($command);
    }

    public function testEmptyUnitPathIsTheRepoRoot(): void
    {
        $tester = $this->tester();
        $tester->execute($this->options(''));

        self::assertSame(0, $tester->getStatusCode(), $tester->getDisplay());
        self::assertStringContainsString('"outcome":"crashed"', $tester->getDisplay());
    }

    public function testMissingUnitPathIsRejected(): void
    {
        $options = $this->options('');
        unset($options['--unit-path']);
        $tester = $this->tester();
        $tester->execute($options);

        self::assertSame(1, $tester->getStatusCode());
        self::assertStringContainsString('--unit-path is required.', $tester->getDisplay());
    }
}
