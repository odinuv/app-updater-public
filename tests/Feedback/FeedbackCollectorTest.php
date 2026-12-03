<?php

declare(strict_types=1);

namespace App\Tests\Feedback;

use App\Feedback\CollectDecision;
use App\Feedback\FeedbackCollector;
use App\GitHub\GhComment;
use App\GitHub\GhPull;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class FeedbackCollectorTest extends TestCase
{
    private static function pull(string $state, bool $merged): GhPull
    {
        return new GhPull(
            'keboola/drachenfunke',
            12,
            'https://github.com/keboola/drachenfunke/pull/12',
            'T',
            '',
            $state,
            $merged,
            'h',
            'main',
            'sha',
            '2026-01-01T00:00:00Z',
            ['automated-update'],
            'pat-owner',
        );
    }

    private static function comment(string $login, bool $bot): GhComment
    {
        return new GhComment('issue', 1, $login, $bot, 'u', 'b', null, null, null);
    }

    /** @return iterable<string, array{string, bool, list<GhComment>, string}> */
    public static function decisions(): iterable
    {
        yield 'open, none' => ['open', false, [], CollectDecision::SKIP];
        yield 'open, bot only' => ['open', false, [self::comment('ci[bot]', true)], CollectDecision::SKIP];
        yield 'open, human' => ['open', false, [self::comment('alice', false)], CollectDecision::PROCESS];
        yield 'closed unmerged, none' => ['closed', false, [], CollectDecision::LABEL_ONLY];
        yield 'merged, human' => ['closed', true, [self::comment('alice', false)], CollectDecision::PROCESS];
        yield 'closed, PAT owner' => ['closed', false, [self::comment('pat-owner', false)], CollectDecision::PROCESS];
    }

    /** @param list<GhComment> $comments */
    #[DataProvider('decisions')]
    public function testDecide(string $state, bool $merged, array $comments, string $expected): void
    {
        $decision = FeedbackCollector::decide(self::pull($state, $merged), $comments);

        self::assertSame($expected, $decision->action);
    }

    public function testDecisionCarriesOnlyHumanComments(): void
    {
        $human = self::comment('alice', false);
        $decision = FeedbackCollector::decide(
            self::pull('open', false),
            [self::comment('ci[bot]', true), $human],
        );

        self::assertSame([$human], $decision->humanComments);
    }
}
