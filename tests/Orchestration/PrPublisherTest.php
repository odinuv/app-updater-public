<?php

declare(strict_types=1);

namespace App\Tests\Orchestration;

use App\GitHub\GitHubException;
use App\Orchestration\PrPublisher;
use App\Orchestration\PushFailedException;
use App\Tests\GitHub\FakeGitHubClient;
use PHPUnit\Framework\TestCase;

final class PrPublisherTest extends TestCase
{
    public function testPublishesAndLabels(): void
    {
        $gh = new FakeGitHubClient();

        $result = (new PrPublisher($gh))->publish('o/r', 'br', 'main', 't', 'b', true, static fn (): bool => true);

        self::assertSame(['url' => 'https://github.com/o/r/pull/1', 'labelled' => true], $result);
        self::assertSame('automated-update', $gh->ensuredLabels[0]['label']);
        self::assertSame(['automated-update'], $gh->addedLabels[0]['labels']);
    }

    public function testLabelFailureAfterCreateKeepsUrl(): void
    {
        $gh         = new FakeGitHubClient();
        $gh->failOn = ['addLabels'];

        $result = (new PrPublisher($gh))->publish('o/r', 'br', 'main', 't', 'b', false, static fn (): bool => true);

        self::assertSame('https://github.com/o/r/pull/1', $result['url']);
        self::assertFalse($result['labelled']);
    }

    public function testCreateFailureThrows(): void
    {
        $gh         = new FakeGitHubClient();
        $gh->failOn = ['createPull'];

        $this->expectException(GitHubException::class);
        (new PrPublisher($gh))->publish('o/r', 'br', 'main', 't', 'b', false, static fn (): bool => true);
    }

    public function testEnsureLabelFailureCreatesNoPr(): void
    {
        $gh         = new FakeGitHubClient();
        $gh->failOn = ['ensureLabel'];

        try {
            (new PrPublisher($gh))->publish('o/r', 'br', 'main', 't', 'b', false, static fn (): bool => true);
            self::fail('expected exception');
        } catch (GitHubException) {
            self::assertSame([], $gh->createdPulls);
        }
    }

    public function testPushFailureMakesNoGitHubCalls(): void
    {
        $gh = new FakeGitHubClient();

        try {
            (new PrPublisher($gh))->publish('o/r', 'br', 'main', 't', 'b', false, static fn (): bool => false);
            self::fail('expected exception');
        } catch (PushFailedException) {
            self::assertSame([], $gh->ensuredLabels);
            self::assertSame([], $gh->createdPulls);
            self::assertSame([], $gh->addedLabels);
        }
    }
}
