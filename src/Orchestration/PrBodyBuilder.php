<?php

declare(strict_types=1);

namespace App\Orchestration;

use App\Support\TextTail;

/**
 * Renders the title and body of an automated-update PR, capped below GitHub's 65,536-character
 * limit (a 422 would leave no PR at all). `<!--` in untrusted text is neutralised so it cannot
 * forge the trailing metadata block.
 */
final class PrBodyBuilder
{
    public const string FALLBACK_SUMMARY = 'Automated dependency upgrade. '
        . 'The summary could not be generated; see the steps table below.';

    public const int MAX_NOTE_CHARS = 4000;

    public const int MAX_BODY_BYTES = 60000;

    public const string BODY_TRUNCATED = '…(PR body truncated)';

    /** Per list in "Needs review" — the section exists to be read, so it stays short. */
    public const int MAX_REVIEW_ITEMS = 10;

    /**
     * @param list<StepRow> $steps
     * @param list<string> $lockAnomalies {@see \App\Support\LockDiff::anomalies()}
     * @param list<string> $runtimeBugs {@see \App\Support\RuntimeBugIdentifiers::inBaseline()}
     */
    public static function build(
        ?string $summary,
        RunOutcome $outcome,
        ?string $failedStep,
        ?string $failedNote,
        ?int $parentPr,
        array $steps,
        float $costUsd,
        ?float $durationS,
        string $runUrl,
        PrMetadata $meta,
        array $lockAnomalies = [],
        array $runtimeBugs = [],
    ): string {
        $summary = $summary === null ? self::FALLBACK_SUMMARY : str_replace('<!--', '&lt;!--', $summary);
        $parts   = ['## Summary', '', $summary, ''];

        if ($outcome->draft) {
            $parts[] = '> [!WARNING]';
            $parts[] = '> ' . self::haltNotice($outcome, $failedStep);
            $parts[] = '';

            $note = trim($failedNote ?? '');
            if ($outcome->outcome !== RunOutcome::TIMEOUT && $note !== '') {
                $parts[] = self::haltDetails($note);
                $parts[] = '';
            }
        }

        if ($parentPr !== null) {
            $parts[] = sprintf('> Stacked on #%d — merge that first.', $parentPr);
            $parts[] = '';
        }

        $review = array_merge(
            self::reviewList('Dependency moves no step asked for:', $lockAnomalies),
            self::reviewList('Runtime bugs still in the PHPStan baseline:', $runtimeBugs),
        );
        if ($review !== []) {
            $parts = [...$parts, '## Needs review', '', ...$review];
        }

        $parts[] = '## Steps';
        $parts[] = '';
        $parts[] = '| Step | Status | Duration | Commit |';
        $parts[] = '|---|---|---|---|';
        foreach ($steps as $row) {
            $commit  = $row->commitAfter !== $row->commitBefore ? substr($row->commitAfter, 0, 7) : '—';
            $parts[] = sprintf(
                '| %s | %s | %s | %s |',
                self::cell($row->step),
                self::cell($row->status),
                self::duration($row->durationS),
                self::cell($commit),
            );
        }
        $parts[] = '';

        $parts[] = '## Run';
        $parts[] = '';
        $parts[] = sprintf(
            '- Duration: %s, cost: $%.2f, [workflow run](%s)',
            $durationS === null ? 'unknown' : self::hoursMinutes($durationS),
            $costUsd,
            $runUrl,
        );
        $parts[] = '- Logs: `upgrade-logs` artifact of that run.';
        $parts[] = '';

        return self::cap(implode("\n", $parts), $meta->toComment());
    }

    public static function title(string $slug, string $date, bool $draft): string
    {
        return 'chore(deps): update ' . $slug . ' ' . $date . ($draft ? ' [partial]' : '');
    }

    /**
     * @param list<string> $items
     * @return list<string>
     */
    private static function reviewList(string $heading, array $items): array
    {
        if ($items === []) {
            return [];
        }

        $lines = [$heading, ''];
        foreach (array_slice($items, 0, self::MAX_REVIEW_ITEMS) as $item) {
            $lines[] = '- `' . str_replace('`', "'", self::cell($item)) . '`';
        }
        $more = count($items) - self::MAX_REVIEW_ITEMS;
        if ($more > 0) {
            $lines[] = sprintf('- …and %d more in `summary.log`', $more);
        }
        $lines[] = '';

        return $lines;
    }

    private static function haltNotice(RunOutcome $outcome, ?string $failedStep): string
    {
        if ($outcome->outcome === RunOutcome::TIMEOUT) {
            return 'Run timed out before the pipeline finished; only the steps below completed.';
        }

        return sprintf('Pipeline halted at `%s`', self::cell($failedStep ?? 'unknown'));
    }

    private static function haltDetails(string $note): string
    {
        $note = str_replace('<!--', "<\u{200B}!--", TextTail::tail($note, self::MAX_NOTE_CHARS));

        // Longer than any backtick run, so the note cannot close it.
        $longest = 0;
        preg_match_all('/`+/', $note, $m);
        foreach ($m[0] as $run) {
            $longest = max($longest, strlen($run));
        }
        $fence = str_repeat('`', max(3, $longest + 1));

        return implode("\n", [
            '<details><summary>Halt details</summary>',
            '',
            $fence,
            $note,
            $fence,
            '',
            '</details>',
        ]);
    }

    /** Cuts the content, never the metadata comment, which must stay the last line. */
    private static function cap(string $content, string $metaComment): string
    {
        $tail = $metaComment . "\n";
        if (strlen($content) + 1 + strlen($tail) <= self::MAX_BODY_BYTES) {
            return $content . "\n" . $tail;
        }

        $marker = "\n\n" . self::BODY_TRUNCATED . "\n\n";

        return mb_strcut($content, 0, self::MAX_BODY_BYTES - strlen($marker) - strlen($tail), 'UTF-8')
            . $marker . $tail;
    }

    public static function cell(string $value): string
    {
        return str_replace(['|', "\r", "\n"], ['\|', '', ' '], $value);
    }

    public static function hoursMinutes(float $seconds): string
    {
        $minutes = intdiv((int) round($seconds), 60);

        return intdiv($minutes, 60) . 'h ' . ($minutes % 60) . 'm';
    }

    public static function duration(float $seconds): string
    {
        $total = (int) round($seconds);
        if ($total < 60) {
            return $total . 's';
        }
        $minutes = intdiv($total, 60);

        return $minutes < 60 ? $minutes . 'm' : intdiv($minutes, 60) . 'h ' . ($minutes % 60) . 'm';
    }
}
