<?php

declare(strict_types=1);

namespace App\Orchestration;

use App\GitHub\GhPull;

/**
 * Finds the tip of a unit's open `automated-update` PR chain so the next run can stack on it; on a
 * fork the newest tip wins.
 */
final class ChainResolver
{
    public const string LABEL = 'automated-update';

    public static function branchPrefix(string $slug): string
    {
        return 'automated-update/' . $slug . '/';
    }

    /**
     * @param list<GhPull> $openPulls
     * @return ?GhPull
     */
    public static function tip(string $slug, array $openPulls): ?GhPull
    {
        $chain = array_values(array_filter(
            $openPulls,
            static fn (GhPull $p): bool => in_array(self::LABEL, $p->labels, true)
                && str_starts_with($p->headRef, self::branchPrefix($slug)),
        ));
        if ($chain === []) {
            return null;
        }

        $bases = array_map(static fn (GhPull $p): string => $p->baseRef, $chain);
        $tips  = array_values(array_filter(
            $chain,
            static fn (GhPull $p): bool => !in_array($p->headRef, $bases, true),
        ));
        if ($tips === []) {
            $tips = $chain; // a cycle can't happen with real branches; fall back to newest overall
        }

        usort(
            $tips,
            static fn (GhPull $a, GhPull $b): int => [$b->createdAt, $b->number] <=> [$a->createdAt, $a->number],
        );

        return $tips[0];
    }
}
