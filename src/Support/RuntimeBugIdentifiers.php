<?php

declare(strict_types=1);

namespace App\Support;

use Nette\Neon\Neon;

/**
 * PHPStan identifiers that report code which fails at runtime as written, not merely an imprecise
 * type. keboola/drachenfunke's `doctrine.columnType` is the model case: a `JSON NULL` column hydrated into
 * a non-nullable `array` property left it uninitialised, and every read threw.
 *
 * These break "silence first, fix later" in two ways. The phpstan-fix loop's rules (no new
 * `?? default`, no behaviour change) forbid the very fix they need, so they sit in the baseline
 * indefinitely. And a baseline entry hides a crash path from every reviewer. So the fix loop tags
 * them `[runtime bug]`, which lifts both rules for those errors only, and whatever survives the
 * run is listed in summary.log and the PR body.
 *
 * Deliberately narrow: `*.notFound` and `method.nonObject` also mean "would crash", but after an
 * upgrade they far more often come from an analyser that lost a type (phpstan-symfony on the Config
 * tree builder), and a behaviour-changing "fix" for those is a regression, not a repair.
 */
final class RuntimeBugIdentifiers
{
    public const string MARKER = '[runtime bug]';

    /** @var list<string> */
    public const array IDENTIFIERS = [
        'doctrine.columnType',
        'doctrine.associationType',
        'property.uninitialized',
        'property.uninitializedReadonly',
        'arguments.count',
    ];

    public static function contains(string $identifier): bool
    {
        return in_array($identifier, self::IDENTIFIERS, true);
    }

    /**
     * One line per baseline entry carrying a runtime-bug identifier — `identifier path (×count)`,
     * paths as the baseline holds them (relative to it). Empty when there is no baseline, or it
     * predates PHPStan 2 and so carries no identifiers.
     *
     * @return list<string>
     */
    public static function inBaseline(string $baselinePath): array
    {
        if (!is_file($baselinePath)) {
            return [];
        }

        $data = Neon::decode((string) file_get_contents($baselinePath));
        $entries = is_array($data) && is_array($data['parameters'] ?? null)
            ? ($data['parameters']['ignoreErrors'] ?? [])
            : [];

        $found = [];
        foreach (is_array($entries) ? $entries : [] as $entry) {
            if (!is_array($entry)
                || !is_string($entry['identifier'] ?? null)
                || !self::contains($entry['identifier'])
            ) {
                continue;
            }
            $path = is_string($entry['path'] ?? null) ? $entry['path'] : '(no path)';
            $count = is_int($entry['count'] ?? null) ? $entry['count'] : 1;
            $found[] = sprintf('%s %s (×%d)', $entry['identifier'], $path, $count);
        }

        return $found;
    }
}
