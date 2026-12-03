<?php

declare(strict_types=1);

namespace App\Step;

/**
 * Deterministic checks on a model-fixed test file: the cheapest way to make a failing test pass is
 * to stop it testing anything, and a green per-file run can't tell that apart from a real fix.
 * Messages are fed back to the model verbatim, so they say what to fix.
 */
final class TestFixGuard
{
    /** @return list<string> problems; empty when the fix is acceptable */
    public static function violations(string $original, string $fixed): array
    {
        $problems = [];

        if (self::testMethods($fixed) < self::testMethods($original)) {
            $problems[] = 'Test methods were removed; keep every test.';
        }
        if (self::count('/\bmarkTest(?:Skipped|Incomplete)\s*\(/', $fixed)
            > self::count('/\bmarkTest(?:Skipped|Incomplete)\s*\(/', $original)) {
            $problems[] = 'Tests were skipped or marked incomplete; fix them instead.';
        }
        if (self::assertions($fixed) < self::assertions($original)) {
            $problems[] = 'Assertions or expectations were removed; keep what each test checks.';
        }

        return $problems;
    }

    private static function testMethods(string $php): int
    {
        return self::count('/\bfunction\s+test\w*\s*\(/', $php)
            + self::count('/#\[\s*(?:\\\\?PHPUnit\\\\Framework\\\\Attributes\\\\)?Test\s*\]/', $php);
    }

    private static function assertions(string $php): int
    {
        return self::count('/\b(?:assert[A-Z]\w*|expectException\w*|expectOutput\w*|expects)\s*\(/', $php);
    }

    private static function count(string $pattern, string $php): int
    {
        return (int) preg_match_all($pattern, $php);
    }
}
