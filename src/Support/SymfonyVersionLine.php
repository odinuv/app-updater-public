<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Detects a mixed Symfony install and names the version line to pin it to.
 *
 * A root constraint like `^6.4|^8.0` lets each symfony/* package resolve on its own: on PHP 8.4
 * the standalone components (property-info, serializer, validator, …) jump to 8.x while a
 * third-party bundle's `^7.0` cap holds framework-bundle back. Flex then applies the 8.x
 * components' recipes, whose config the older framework-bundle rejects, and `cache:clear` fails.
 * framework-bundle is the anchor: whatever line it can reach is the line every component must
 * share, which Flex enforces through `extra.symfony.require`.
 *
 * Only packages on Symfony's own release cycle count. Those are the ones at major 5 or above;
 * independently versioned ones (flex 2.x, monolog-bundle 3.x, maker-bundle 1.x, the 3.x
 * contracts, the 1.x polyfills) all sit below that.
 */
final class SymfonyVersionLine
{
    private const string ANCHOR = 'symfony/framework-bundle';

    public const int MIN_RELEASE_CYCLE_MAJOR = 5;

    /**
     * package => version, from composer.lock content (runtime and dev packages).
     *
     * @return array<string, string>
     */
    public static function lockedVersions(string $lockJson): array
    {
        $data = json_decode($lockJson, true);
        if (!is_array($data)) {
            return [];
        }
        $versions = [];
        foreach (['packages', 'packages-dev'] as $section) {
            $packages = $data[$section] ?? [];
            foreach (is_array($packages) ? $packages : [] as $pkg) {
                if (is_array($pkg) && is_string($pkg['name'] ?? null) && is_string($pkg['version'] ?? null)) {
                    $versions[$pkg['name']] = $pkg['version'];
                }
            }
        }
        return $versions;
    }

    /**
     * The versions `composer update --dry-run` would leave: $locked overlaid with the
     * operations it prints (`- Upgrading a/b (v6.4.1 => v8.1.0)`, `- Locking a/b (v8.1.5)`,
     * `- Removing a/b (1.0.0)`).
     *
     * @param array<string, string> $locked
     * @return array<string, string>
     */
    public static function predictFromDryRun(array $locked, string $dryRunOutput): array
    {
        $versions = $locked;
        $newVersionPatterns = [
            '/^\s*- (?:Upgrading|Downgrading) (\S+) \(\S+ => (\S+)\)/m',
            '/^\s*- (?:Locking|Installing) (\S+) \((\S+)\)/m',
        ];
        foreach ($newVersionPatterns as $pattern) {
            preg_match_all($pattern, $dryRunOutput, $ops, PREG_SET_ORDER);
            foreach ($ops as $m) {
                $versions[$m[1]] = $m[2];
            }
        }
        preg_match_all('/^\s*- Removing (\S+) \(/m', $dryRunOutput, $removed);
        foreach ($removed[1] as $name) {
            unset($versions[$name]);
        }
        return $versions;
    }

    /**
     * True when some release-cycle symfony/* package sits on a different major than
     * framework-bundle. False without framework-bundle — nothing to anchor to.
     *
     * @param array<string, string> $versions
     */
    public static function isMixed(array $versions): bool
    {
        $anchor = isset($versions[self::ANCHOR]) ? self::majorMinor($versions[self::ANCHOR]) : null;
        if ($anchor === null) {
            return false;
        }
        foreach ($versions as $name => $version) {
            if (!str_starts_with($name, 'symfony/')) {
                continue;
            }
            $mm = self::majorMinor($version);
            if ($mm !== null && $mm[0] >= self::MIN_RELEASE_CYCLE_MAJOR && $mm[0] !== $anchor[0]) {
                return true;
            }
        }
        return false;
    }

    /**
     * The `extra.symfony.require` value holding everything on framework-bundle's line:
     * `^6.4` for 6.4.46. Null without a parseable framework-bundle version.
     *
     * @param array<string, string> $versions
     */
    public static function pinFor(array $versions): ?string
    {
        $anchor = isset($versions[self::ANCHOR]) ? self::majorMinor($versions[self::ANCHOR]) : null;
        return $anchor === null ? null : sprintf('^%d.%d', $anchor[0], $anchor[1]);
    }

    /**
     * Whether pinning to $pin would take a locked Symfony package down a major. A third-party cap
     * can hold framework-bundle below components the repo already runs a major ahead:
     *
     * @param array<string, string> $locked
     */
    public static function pinDowngrades(array $locked, string $pin): bool
    {
        $pinned = self::majorMinor(ltrim($pin, '^'));
        if ($pinned === null) {
            return false;
        }
        foreach ($locked as $name => $version) {
            $mm = str_starts_with($name, 'symfony/') ? self::majorMinor($version) : null;
            if ($mm !== null && $mm[0] >= self::MIN_RELEASE_CYCLE_MAJOR && $mm[0] > $pinned[0]) {
                return true;
            }
        }
        return false;
    }

    /** @return array{int, int}|null */
    private static function majorMinor(string $version): ?array
    {
        return preg_match('/^v?(\d+)\.(\d+)/', $version, $m) === 1 ? [(int) $m[1], (int) $m[2]] : null;
    }
}
