<?php

declare(strict_types=1);

namespace App\Orchestration;

/**
 * Markdown for the upgrade workflow's `$GITHUB_STEP_SUMMARY`. The repo is public, so it carries only
 * names, statuses, numbers and the PR link — never the halt note or any other target output.
 */
final class RunSummary
{
    /**
     * @param ?array<string, mixed> $selection app:select-target output; null when selection failed
     * @param ?array<string, mixed> $openPr    app:open-pr output; null when it did not run
     */
    public static function render(?array $selection, RunArtifacts $artifacts, ?array $openPr, bool $dryRun): string
    {
        $lines = ['## Upgrade run', ''];

        if ($selection === null) {
            $lines[] = 'No target was selected — see the *Select target* step.';
            return implode("\n", $lines) . "\n";
        }

        $unitPath = self::str($selection, 'unitPath');
        $parentPr = $selection['parentPr'] ?? null;
        $lines[]  = sprintf(
            '- **Target:** %s, %s',
            self::str($selection, 'repo'),
            $unitPath === '' ? 'repo root' : '`' . $unitPath . '`',
        );
        $lines[] = sprintf(
            '- **Base:** `%s`%s',
            self::str($selection, 'baseBranch'),
            is_int($parentPr) ? sprintf(' (stacked on #%d)', $parentPr) : '',
        );
        if ($dryRun) {
            $lines[] = '- **Dry run:** nothing pushed, no PR opened';
        }

        $outcome = $openPr === null ? 'unknown' : self::str($openPr, 'outcome');
        $prUrl   = $openPr === null ? '' : self::str($openPr, 'prUrl');
        $lines[] = sprintf('- **Outcome:** **%s**%s', $outcome, $prUrl === '' ? '' : ' — ' . $prUrl);

        $failedStep = $artifacts->failedStep();
        if ($failedStep !== null) {
            $lines[] = sprintf(
                '- Halted at `%s` (reason in the `upgrade-logs` artifact, and in the PR if one was opened)',
                PrBodyBuilder::cell($failedStep),
            );
        }

        $duration = $artifacts->durationS();
        $lines[]  = sprintf(
            '- **Duration:** %s, **estimated cost:** $%.2f',
            $duration === null ? 'unknown' : PrBodyBuilder::hoursMinutes($duration),
            $artifacts->costUsd(),
        );

        $lines[] = '';
        $steps   = $artifacts->steps();
        if ($steps === []) {
            $lines[] = 'No pipeline steps ran.';
        } else {
            $lines[] = '| Step | Status | Duration |';
            $lines[] = '|---|---|---|';
            foreach ($steps as $row) {
                $lines[] = sprintf(
                    '| %s | %s | %s |',
                    PrBodyBuilder::cell($row->step),
                    PrBodyBuilder::cell($row->status),
                    PrBodyBuilder::duration($row->durationS),
                );
            }
        }

        $lines[] = '';
        $lines[] = 'Logs: the `upgrade-logs` artifact of this run.';

        return implode("\n", $lines) . "\n";
    }

    /** @param array<string, mixed> $data */
    private static function str(array $data, string $key): string
    {
        $value = $data[$key] ?? null;

        return is_string($value) ? $value : '';
    }
}
