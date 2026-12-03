<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Compares composer.lock before and after a run and names the moves nobody asked for. The family
 * steps deliberately raise *direct* packages, so those majors are expected. What a reviewer has to
 * hear about is what the resolver did on its own, because the lock diff is thousands of lines and
 * nobody reads it:
 *
 * - **downgrade**: a package went backwards. On keboola/data-loader-api, `symfony/finder`,
 *   `serializer` and `string` fell from 7.4 to 6.4 because something capped them.
 * - **transitive major**: a package nothing requires directly crossed a breaking boundary
 *   (`brick/math` 0.18 → 1.0, `doctrine/collections` 2 → 3). For 0.x the minor is that boundary,
 *   as it is for composer's caret.
 * - **behind framework-bundle**: a Symfony release-cycle package landed on an older minor of the
 *   anchor's major (`symfony/messenger` 7.1.9 next to framework-bundle 7.4). That is an
 *   end-of-life branch, and the reason is always a cap somewhere.
 *
 * Only packages this run changed are reported; pre-existing oddities are not this PR's news.
 * Versions that aren't plain numeric releases (`dev-main`, a commit hash) are never compared.
 */
final class LockDiff
{
    private const string SYMFONY_ANCHOR = 'symfony/framework-bundle';

    /** Below this, a symfony/* package versions independently (contracts, polyfills, flex). */
    private const int SYMFONY_RELEASE_CYCLE_MAJOR = 5;

    /**
     * @param list<string> $directPackages names in composer.json require / require-dev after the run
     * @return list<string> one human line per anomaly, in package order
     */
    public static function anomalies(string $lockBefore, string $lockAfter, array $directPackages): array
    {
        $before = SymfonyVersionLine::lockedVersions($lockBefore);
        $after = SymfonyVersionLine::lockedVersions($lockAfter);
        $anchor = isset($after[self::SYMFONY_ANCHOR]) ? self::parse($after[self::SYMFONY_ANCHOR]) : null;

        ksort($after);
        $found = [];
        foreach ($after as $package => $to) {
            $from = $before[$package] ?? null;
            if ($from === null || $from === $to) {
                continue;
            }
            $old = self::parse($from);
            $new = self::parse($to);
            if ($old === null || $new === null) {
                continue;
            }

            $move = sprintf('%s %s → %s', $package, $from, $to);
            if (version_compare($new['normalized'], $old['normalized'], '<')) {
                $found[] = $move . ' (downgrade)';
            } elseif (!in_array($package, $directPackages, true) && $new['boundary'] !== $old['boundary']) {
                $found[] = $move . ' (transitive major)';
            } elseif ($anchor !== null && self::lagsAnchor($package, $new, $anchor)) {
                $found[] = sprintf(
                    '%s (behind %s %d.%d)',
                    $move,
                    self::SYMFONY_ANCHOR,
                    $anchor['major'],
                    $anchor['minor'],
                );
            }
        }

        return $found;
    }

    /**
     * @param array{major: int, minor: int, normalized: string, boundary: string} $version
     * @param array{major: int, minor: int, normalized: string, boundary: string} $anchor
     */
    private static function lagsAnchor(string $package, array $version, array $anchor): bool
    {
        return str_starts_with($package, 'symfony/')
            && $version['major'] >= self::SYMFONY_RELEASE_CYCLE_MAJOR
            && $version['major'] === $anchor['major']
            && $version['minor'] < $anchor['minor'];
    }

    /**
     * `boundary` is what a caret constraint treats as breaking: the major, or `0.minor` below 1.0.
     *
     * @return array{major: int, minor: int, normalized: string, boundary: string}|null
     */
    private static function parse(string $version): ?array
    {
        if (preg_match('/^v?(\d+)\.(\d+)(?:\.(\d+))?(?:\.\d+)?$/', $version, $m) !== 1) {
            return null;
        }
        $major = (int) $m[1];
        $minor = (int) $m[2];

        return [
            'major' => $major,
            'minor' => $minor,
            'normalized' => sprintf('%d.%d.%d', $major, $minor, (int) ($m[3] ?? 0)),
            'boundary' => $major === 0 ? '0.' . $minor : (string) $major,
        ];
    }
}
