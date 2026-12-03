<?php

declare(strict_types=1);

namespace App\Feedback;

/**
 * Rejects output blocks sharing a {@see MIN_RUN}+ character run with private text, so "linked, never
 * quoted" does not rest on the prompt alone. As WINDOW + STRIDE - 1 = MIN_RUN, every shared run
 * contains an indexed window.
 */
final class VerbatimOverlap
{
    public const int MIN_RUN = 60;
    private const int WINDOW = 40;
    private const int STRIDE = self::MIN_RUN - self::WINDOW + 1;

    public static function normalise(string $text): string
    {
        return trim((string) preg_replace('/\s+/', ' ', strtolower($text)));
    }

    /**
     * @param list<array{label: string, text: string}> $outputs
     * @param list<array{label: string, text: string}> $sources
     * @return list<string> one violation per (output label, source label) pair
     */
    public static function find(array $outputs, array $sources): array
    {
        $texts = [];
        $labels = [];
        /** @var array<string, list<array{int, int}>> $index window => [source, position] */
        $index = [];
        foreach ($sources as $source) {
            $text = self::normalise($source['text']);
            if (strlen($text) < self::MIN_RUN) {
                continue;
            }
            $s = count($texts);
            $texts[] = $text;
            $labels[] = $source['label'];
            for ($p = 0; $p + self::WINDOW <= strlen($text); $p += self::STRIDE) {
                $index[substr($text, $p, self::WINDOW)][] = [$s, $p];
            }
        }
        if ($index === []) {
            return [];
        }

        $found = [];
        foreach ($outputs as $output) {
            $text = self::normalise($output['text']);
            $length = strlen($text);
            for ($i = 0; $i + self::WINDOW <= $length; $i++) {
                foreach ($index[substr($text, $i, self::WINDOW)] ?? [] as [$s, $p]) {
                    $key = $output['label'] . "\0" . $labels[$s];
                    if (!isset($found[$key]) && self::runLength($text, $i, $texts[$s], $p) >= self::MIN_RUN) {
                        $found[$key] = sprintf('verbatim text from %s in %s', $labels[$s], $output['label']);
                    }
                }
            }
        }

        return array_values($found);
    }

    /**
     * @return list<string> the added lines of a unified diff, one entry per contiguous block
     */
    public static function addedBlocks(string $diff): array
    {
        $blocks = [];
        $current = [];
        foreach (explode("\n", $diff) as $line) {
            $line = rtrim($line, "\r");
            $isHeader = str_starts_with($line, '+++ b/') || $line === '+++ /dev/null';
            if (str_starts_with($line, '+') && !$isHeader) {
                $current[] = substr($line, 1);
                continue;
            }
            if ($current !== []) {
                $blocks[] = implode("\n", $current);
                $current = [];
            }
        }
        if ($current !== []) {
            $blocks[] = implode("\n", $current);
        }

        return $blocks;
    }

    /** @return string a diff hunk without headers and line markers */
    public static function hunkText(string $hunk): string
    {
        $lines = [];
        foreach (explode("\n", $hunk) as $line) {
            if (!str_starts_with($line, '@@')) {
                $lines[] = substr($line, 1);
            }
        }

        return implode("\n", $lines);
    }

    private static function runLength(string $a, int $i, string $b, int $p): int
    {
        $left = 0;
        while ($i - $left > 0 && $p - $left > 0 && $a[$i - $left - 1] === $b[$p - $left - 1]) {
            $left++;
        }
        $right = 0;
        $lengthA = strlen($a);
        $lengthB = strlen($b);
        while ($i + self::WINDOW + $right < $lengthA && $p + self::WINDOW + $right < $lengthB
            && $a[$i + self::WINDOW + $right] === $b[$p + self::WINDOW + $right]
        ) {
            $right++;
        }

        return $left + self::WINDOW + $right;
    }
}
