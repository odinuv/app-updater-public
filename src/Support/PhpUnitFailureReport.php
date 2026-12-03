<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Reads PHPUnit's (and ParaTest's) text report: which test classes failed or errored, and the
 * report block for each, so a fix loop can work a test file at a time and hand the model only
 * that file's failures.
 */
final class PhpUnitFailureReport
{
    /**
     * The "There were N errors/failures:" sections (and PHPUnit 11's "N PHPUnit errors:"), grouped
     * by test class. Risky, warning,
     * deprecation and notice sections are left out: they don't fail the run.
     *
     * @return array<string, list<string>> test class FQCN → its report blocks, verbatim
     */
    public static function byClass(string $output): array
    {
        /** @var list<array{class: string, lines: list<string>}> $blocks */
        $blocks = [];
        $inSection = false;
        $current = null;

        foreach (explode("\n", self::withoutAnsi($output)) as $line) {
            $line = rtrim($line, "\r");
            // "PHPUnit error(s)" is PHPUnit 11's heading for an invalid data provider; the
            // optional prefix also leaves "PHPUnit test runner warning" out, as "test".
            $sectionStart = preg_match('/^There (?:was|were) \d+ (?:PHPUnit )?(\w+)/', $line, $m) === 1;
            $sectionEnd = $line === '--' || preg_match('/^(?:FAILURES!|ERRORS!|OK\b)/', $line) === 1;
            $blockStart = preg_match('/^\d+\) ([\w\\\\]+)::\w+/', $line, $b) === 1;

            if ($current !== null && ($sectionStart || $sectionEnd || $blockStart)) {
                $blocks[] = $current;
                $current = null;
            }
            if ($sectionStart) {
                $inSection = in_array($m[1], ['error', 'errors', 'failure', 'failures'], true);
            } elseif ($inSection && $sectionEnd) {
                $inSection = false;
            } elseif ($inSection && $blockStart) {
                $current = ['class' => $b[1], 'lines' => [$line]];
            } elseif ($inSection && $current !== null) {
                $current['lines'][] = $line;
            }
        }
        if ($current !== null) {
            $blocks[] = $current;
        }

        $byClass = [];
        foreach ($blocks as $block) {
            $byClass[$block['class']][] = rtrim(implode("\n", $block['lines']));
        }

        return $byClass;
    }

    /** True when the run reports a failure or an error; notices, deprecations and risky tests don't count. */
    public static function hasFailures(string $output): bool
    {
        $output = self::withoutAnsi($output);
        if (preg_match('/\b(?:Failures|Errors):\s*[1-9]/', $output) === 1) {
            return true;
        }
        // An invalid data provider can leave nothing to run: no totals line, only its report block.
        if (self::byClass($output) !== []) {
            return true;
        }
        return str_contains($output, 'Fatal error:') || str_contains($output, 'PHP Parse error:');
    }

    /** The FQCN of the first class a PHP file declares, or null. */
    public static function declaredClass(string $php): ?string
    {
        if (preg_match('/^\s*(?:(?:final|abstract|readonly)\s+)*class\s+(\w+)/m', $php, $c) !== 1) {
            return null;
        }
        $namespace = preg_match('/^\s*namespace\s+([\w\\\\]+)\s*;/m', $php, $n) === 1 ? $n[1] . '\\' : '';

        return $namespace . $c[1];
    }

    private static function withoutAnsi(string $output): string
    {
        return (string) preg_replace('/\e\[[0-9;]*m/', '', $output);
    }
}
