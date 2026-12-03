<?php

declare(strict_types=1);

namespace App\Tests\Orchestration;

use App\GitHub\GhPull;
use App\Orchestration\ChainResolver;
use PHPUnit\Framework\TestCase;

final class ChainResolverTest extends TestCase
{
    public function testNoPullsMeansNoTip(): void
    {
        self::assertNull(ChainResolver::tip('drachenfunke', []));
    }

    public function testIgnoresOtherSlugsAndUnlabelled(): void
    {
        $pulls = [
            self::pull(1, 'automated-update/drachenfunke-x/a', 'main', '2026-10-01T00:00:00Z'),
            self::pull(2, 'automated-update/drachenfunke/a', 'main', '2026-10-01T00:00:00Z', []),
            self::pull(3, 'feature/drachenfunke/a', 'main', '2026-10-01T00:00:00Z'),
        ];

        self::assertNull(ChainResolver::tip('drachenfunke', $pulls));
    }

    public function testLinearChainPicksLast(): void
    {
        $pulls = [
            self::pull(3, 'automated-update/drachenfunke/c', 'automated-update/drachenfunke/b', '2026-10-03T00:00:00Z'),
            self::pull(1, 'automated-update/drachenfunke/a', 'main', '2026-10-01T00:00:00Z'),
            self::pull(2, 'automated-update/drachenfunke/b', 'automated-update/drachenfunke/a', '2026-10-02T00:00:00Z'),
        ];

        self::assertSame(3, ChainResolver::tip('drachenfunke', $pulls)?->number);
    }

    public function testForkPicksNewestCreated(): void
    {
        $pulls = [
            self::pull(1, 'automated-update/drachenfunke/a', 'main', '2026-10-01T00:00:00Z'),
            self::pull(2, 'automated-update/drachenfunke/b', 'automated-update/drachenfunke/a', '2026-10-02T00:00:00Z'),
            self::pull(3, 'automated-update/drachenfunke/c', 'automated-update/drachenfunke/a', '2026-10-03T00:00:00Z'),
        ];

        self::assertSame(3, ChainResolver::tip('drachenfunke', $pulls)?->number);
    }

    /** @param list<string> $labels */
    private static function pull(
        int $number,
        string $head,
        string $base,
        string $createdAt,
        array $labels = [ChainResolver::LABEL],
    ): GhPull {
        return new GhPull('o/r', $number, '', 't', '', 'open', false, $head, $base, 'sha', $createdAt, $labels, 'bot');
    }
}
