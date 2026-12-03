<?php

declare(strict_types=1);

namespace App\Support;

use InvalidArgumentException;

/**
 * Policy rules for the composer.json constraints upgrade steps write. Neither applies to
 * constraints already in composer.json that no step touches.
 *
 *  Rule 1 — Format: never a bare-number range like `"7.4"`. Use `^X.Y[.Z]` (bound by major),
 *    `~X.Y[.Z]` (bound by minor), or `X.Y.Z` for an exact pin. Compound `A || B` is allowed,
 *    with each alternative satisfying the rule on its own.
 *
 *  Rule 2 — Monotonicity: never lower the floor. `"^4.2"` → `"^4.0"` is forbidden even when
 *    the locked version goes up.
 */
final class ConstraintPolicy
{
    /** Throws on the disallowed bare-number form ("7.4" / "7" / "7.4.*"). */
    public static function validateFormat(string $constraint): void
    {
        foreach (self::splitCompound($constraint) as $alt) {
            if (!self::isAcceptableForm($alt)) {
                throw new InvalidArgumentException(sprintf(
                    'Constraint "%s" is not in an accepted form. Use "^X.Y" / "^X.Y.Z" / "~X.Y" / "~X.Y.Z" '
                    . 'for a range, or "X.Y.Z" for an exact pin. Bare numbers and wildcards are forbidden.',
                    $constraint,
                ));
            }
        }
    }

    /**
     * Throws if $proposed lowers the floor below $current. Passes when the package is new, or
     * when $current is in a form the policy can't parse — $proposed is validated regardless.
     */
    public static function ensureMonotonic(?string $current, string $proposed): void
    {
        if ($current === null || $current === '') {
            return;
        }

        $currentFloor  = self::minimumSatisfyingVersionOrNull($current);
        if ($currentFloor === null) {
            return;
        }
        $proposedFloor = self::minimumSatisfyingVersion($proposed);

        if (self::compareVersions($proposedFloor, $currentFloor) < 0) {
            throw new InvalidArgumentException(sprintf(
                'Constraint "%s" loosens the floor of the existing constraint "%s" '
                . '(proposed floor %s < current floor %s). '
                . 'Update steps must not lower constraint floors, even when the locked version goes up.',
                $proposed,
                $current,
                $proposedFloor,
                $currentFloor,
            ));
        }
    }

    /** Both rules. Call from step code right before writing the constraint. */
    public static function enforce(?string $current, string $proposed): void
    {
        self::validateFormat($proposed);
        self::ensureMonotonic($current, $proposed);
    }

    /**
     * Non-throwing {@see ensureMonotonic}, for step code that probes several candidates and
     * wants to skip the downgrades rather than crash on them.
     */
    public static function isMonotonic(?string $current, string $proposed): bool
    {
        try {
            self::ensureMonotonic($current, $proposed);
            return true;
        } catch (InvalidArgumentException) {
            return false;
        }
    }

    /**
     * The widest caret constraint covering $latestVersion's breaking window: "^{major}.0", or
     * "^0.{minor}" for a 0.x package, where every minor is its own breaking line and the naive
     * "^0.0" would floor at 0.0.0 — loosening almost any real 0.x floor. Null when the version
     * doesn't parse to at least major.minor.
     *
     * Step code MUST build latest-major constraints here rather than hand-rolling "^{major}.0"
     * (see KeboolaPackagesStep), and guard the result with {@see isMonotonic()} so a latest
     * stable below the current floor is skipped rather than throwing.
     */
    public static function caretConstraintForLatest(string $latestVersion): ?string
    {
        if (preg_match('/^v?(\d+)\.(\d+)/', $latestVersion, $m) !== 1) {
            return null;
        }
        $major = (int) $m[1];
        $minor = (int) $m[2];

        return $major === 0 ? "^0.{$minor}" : "^{$major}.0";
    }


    /**
     * Composer accepts both the single pipe (`^6.2|^8.0`, which step code writes) and the double
     * (`^6.2 || ^8.0`), so split on one-or-more and drop the empties `||` leaves behind.
     *
     * @return list<string>
     */
    private static function splitCompound(string $constraint): array
    {
        return array_values(array_filter(array_map('trim', preg_split('/\|+/', $constraint) ?: [])));
    }

    private static function isAcceptableForm(string $alt): bool
    {
        if (preg_match('/^[\^~]\d+\.\d+(\.\d+)?$/', $alt) === 1) {
            return true;
        }
        if (preg_match('/^\d+\.\d+\.\d+$/', $alt) === 1) {
            return true;
        }
        return false;
    }

    /** The lowest "X.Y.Z" satisfying the constraint. Throws if no alternative parses. */
    private static function minimumSatisfyingVersion(string $constraint): string
    {
        $floor = self::minimumSatisfyingVersionOrNull($constraint);
        if ($floor === null) {
            throw new InvalidArgumentException(sprintf('Cannot determine floor of constraint "%s"', $constraint));
        }
        return $floor;
    }

    /** Lenient {@see minimumSatisfyingVersion}, for existing constraints we didn't author. */
    private static function minimumSatisfyingVersionOrNull(string $constraint): ?string
    {
        $mins = [];
        foreach (self::splitCompound($constraint) as $alt) {
            $min = self::minimumOfAlternativeOrNull($alt);
            if ($min !== null) {
                $mins[] = $min;
            }
        }
        if ($mins === []) {
            return null;
        }
        usort($mins, [self::class, 'compareVersions']);
        return $mins[0];
    }

    private static function minimumOfAlternativeOrNull(string $alt): ?string
    {
        // Floor as written.
        if (preg_match('/^[\^~](\d+)\.(\d+)(?:\.(\d+))?$/', $alt, $m) === 1) {
            return sprintf('%d.%d.%d', (int) $m[1], (int) $m[2], (int) ($m[3] ?? 0));
        }
        if (preg_match('/^(\d+)\.(\d+)\.(\d+)$/', $alt, $m) === 1) {
            return sprintf('%d.%d.%d', (int) $m[1], (int) $m[2], (int) $m[3]);
        }
        // Lenient: composer reads bare X.Y and X.Y.* as "~X.Y".
        if (preg_match('/^(\d+)\.(\d+)(?:\.\*)?$/', $alt, $m) === 1) {
            return sprintf('%d.%d.0', (int) $m[1], (int) $m[2]);
        }
        if (preg_match('/^>=\s*(\d+)\.(\d+)(?:\.(\d+))?$/', $alt, $m) === 1) {
            return sprintf('%d.%d.%d', (int) $m[1], (int) $m[2], (int) ($m[3] ?? 0));
        }
        return null;
    }

    /** Returns -1, 0, or 1 — equivalent to spaceship for X.Y.Z strings. */
    private static function compareVersions(string $a, string $b): int
    {
        $aParts = array_map('intval', explode('.', $a));
        $bParts = array_map('intval', explode('.', $b));
        for ($i = 0; $i < 3; $i++) {
            $diff = ($aParts[$i] ?? 0) - ($bParts[$i] ?? 0);
            if ($diff !== 0) {
                return $diff <=> 0;
            }
        }
        return 0;
    }
}
