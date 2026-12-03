<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Splits a unified diff into hunks and attributes each one to the PHPStan identifier whose error
 * sits inside it, so a batch fix covering several unrelated errors is remembered as several small
 * examples instead of one whole-file diff filed under every identifier.
 *
 * Attribution uses the hunk's **old-file** range: the error lines come from the pre-fix phpstan
 * probe, so matching them against new-file ranges would misattribute every hunk after the first
 * insertion.
 */
final class DiffHunkSplitter
{
    /**
     * @param array<int, string> $lineToIdentifier old-file error line => PHPStan identifier
     * @return array<string, string> identifier => concatenated hunks
     */
    public static function splitByIdentifier(string $unifiedDiff, array $lineToIdentifier): array
    {
        ksort($lineToIdentifier);

        $result = [];
        foreach (self::hunks($unifiedDiff) as $hunk) {
            foreach ($lineToIdentifier as $line => $identifier) {
                if ($line < $hunk['start'] || $line > $hunk['end']) {
                    continue;
                }
                $result[$identifier] = isset($result[$identifier])
                    ? $result[$identifier] . "\n" . $hunk['text']
                    : $hunk['text'];
                break;
            }
        }

        return $result;
    }

    /**
     * @return list<array{start: int, end: int, text: string}>
     */
    private static function hunks(string $unifiedDiff): array
    {
        $hunks = [];
        $current = null;

        foreach (explode("\n", $unifiedDiff) as $line) {
            if (preg_match('/^@@ -(\d+)(?:,(\d+))? \+\d+(?:,\d+)? @@/', $line, $m) === 1) {
                if ($current !== null) {
                    $hunks[] = $current;
                }
                $start = (int) $m[1];
                $length = isset($m[2]) ? (int) $m[2] : 1;
                $current = [
                    'start' => $start,
                    'end' => $start + max($length, 1) - 1,
                    'text' => '',
                ];
                continue;
            }

            if ($current === null) {
                continue;
            }

            $current['text'] = $current['text'] === '' ? $line : $current['text'] . "\n" . $line;
        }

        if ($current !== null) {
            $hunks[] = $current;
        }

        return $hunks;
    }
}
