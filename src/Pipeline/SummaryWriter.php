<?php

declare(strict_types=1);

namespace App\Pipeline;

use App\Log\RunReport;
use App\Log\TokenTracker;
use Symfony\Component\Console\Style\SymfonyStyle;

/** Renders the pipeline summary to the console and to summary.log, on success and failure. */
final readonly class SummaryWriter
{
    public function __construct(
        private TokenTracker $tokenTracker,
        private RunReport $runReport,
    ) {
    }

    /** @param array<string, array{status: string, duration: float, note: string}> $summary */
    public function writeSummaryLog(string $logDir, array $summary): void
    {
        $statusLabels = [
            'success'             => 'success',
            'passed'              => 'passed',
            'nothing-to-do'       => 'nothing to do',
            'prerequisite-failed' => 'skipped (prereq)',
            'skipped'             => 'skipped (--only)',
            'skipped-from'        => 'skipped (--from)',
            'FAILED'              => 'FAILED',
        ];

        $nameWidth = max(4, ...array_map('strlen', array_keys($summary)));

        $lines   = [];
        $lines[] = 'Pipeline Summary';
        $lines[] = str_repeat('=', $nameWidth + 42);
        $lines[] = sprintf('%-' . $nameWidth . 's  %-20s  %6s  %s', 'Step', 'Status', 'Time', 'Note');
        $lines[] = str_repeat('-', $nameWidth + 42);

        foreach ($summary as $name => $entry) {
            $status   = $statusLabels[$entry['status']] ?? $entry['status'];
            $duration = $entry['duration'] > 0 ? sprintf('%ds', (int) round($entry['duration'])) : '—';
            $note     = strtok($entry['note'], "\n") ?: '';
            if (strlen($note) > 60) {
                $note = substr($note, 0, 57) . '...';
            }
            $lines[] = sprintf('%-' . $nameWidth . 's  %-20s  %6s  %s', $name, $status, $duration, $note);
        }

        if ($this->tokenTracker->getCalls() > 0) {
            $lines[] = '';
            $lines[] = 'Token Usage';
            $lines[] = str_repeat('=', $nameWidth + 42);
            $lines[] = sprintf(
                '%d calls · %s input · %s output%s · ~$%.4f (Gemini)',
                $this->tokenTracker->getCalls(),
                number_format($this->tokenTracker->getInputTokens()),
                number_format($this->tokenTracker->getOutputTokens()),
                $this->tokenTracker->getThinkingTokens() > 0
                    ? ' · ' . number_format($this->tokenTracker->getThinkingTokens()) . ' thinking'
                    : '',
                $this->tokenTracker->getEstimatedCostUsd(),
            );
            foreach ($this->tokenTracker->getByAgent() as $agent => $data) {
                $thinking = $data['thinking'] > 0 ? '  thinking: ' . number_format($data['thinking']) : '';
                $lines[]  = sprintf(
                    '  %-20s  calls: %d  input: %s  output: %s%s',
                    $agent,
                    $data['calls'],
                    number_format($data['input']),
                    number_format($data['output']),
                    $thinking,
                );
            }
        }

        $flaky = $this->runReport->getFlakyTests();
        if ($flaky !== []) {
            arsort($flaky); // most flaky first
            $occurrences = array_sum($flaky);
            $lines[] = '';
            $lines[] = 'Flaky Tests (failed, passed on retry)';
            $lines[] = str_repeat('=', $nameWidth + 42);
            $lines[] = sprintf(
                '%d test(s) recovered after ephemeral retries (%d total failure occurrences):',
                count($flaky),
                $occurrences,
            );
            foreach ($flaky as $id => $count) {
                $lines[] = sprintf('  %dx  %s', $count, (string) $id);
            }
        }

        $ignored = $this->runReport->getIgnoredTests();
        if ($ignored !== []) {
            arsort($ignored);
            $lines[] = '';
            $lines[] = 'Ignored Tests (config/ignored_tests.php)';
            $lines[] = str_repeat('=', $nameWidth + 42);
            $lines[] = sprintf('%d known-flaky test(s) failed and were treated as passing:', count($ignored));
            foreach ($ignored as $id => $count) {
                $lines[] = sprintf('  %dx  %s', $count, (string) $id);
            }
        }

        $sections = [
            'Lock Anomalies (moves no step asked for)'   => $this->runReport->getLockAnomalies(),
            'Runtime Bugs Left in the PHPStan Baseline' => $this->runReport->getRuntimeBugs(),
        ];
        foreach ($sections as $title => $entries) {
            if ($entries === []) {
                continue;
            }
            $lines[] = '';
            $lines[] = $title;
            $lines[] = str_repeat('=', $nameWidth + 42);
            foreach ($entries as $entry) {
                $lines[] = '  ' . $entry;
            }
        }

        $outdated = $this->runReport->getOutdatedOutput();
        if ($outdated !== null && trim($outdated) !== '') {
            $lines[] = '';
            $lines[] = 'Outdated Packages (composer outdated)';
            $lines[] = str_repeat('=', $nameWidth + 42);
            $lines[] = rtrim($outdated);
        }

        file_put_contents($logDir . '/summary.log', implode("\n", $lines) . "\n");
    }

    /**
     * @param array<string, array{status: string, duration: float, note: string}> $summary
     */
    public function printSummary(SymfonyStyle $io, array $summary): void
    {
        $io->section('Pipeline Summary');

        $rows = [];
        foreach ($summary as $name => $entry) {
            $status = match ($entry['status']) {
                'success'             => '<info>✔ success</info>',
                'passed'              => '<info>✔ passed</info>',
                'nothing-to-do'       => '<info>✔ nothing to do</info>',
                'prerequisite-failed' => '⚠ skipped',
                'skipped'             => '· skipped (--only)',
                'skipped-from'        => '· skipped (--from)',
                'FAILED'              => '<error>✘ FAILED</error>',
                default               => $entry['status'],
            };

            $duration = $entry['duration'] > 0
                ? sprintf('%ds', (int) round($entry['duration']))
                : '—';

            $note = $entry['note'];
            if (strlen($note) > 80) {
                $note = substr($note, 0, 77) . '...';
            }
            $note = strtok($note, "\n") ?: '';

            $rows[] = [$name, $status, $duration, $note];
        }

        $io->table(['Step', 'Status', 'Time', 'Note'], $rows);
    }

    public function printTokenUsage(SymfonyStyle $io): void
    {
        if ($this->tokenTracker->getCalls() === 0) {
            return;
        }

        $io->section('Token Usage');

        $input    = number_format($this->tokenTracker->getInputTokens());
        $output   = number_format($this->tokenTracker->getOutputTokens());
        $thinking = $this->tokenTracker->getThinkingTokens();
        $cost     = $this->tokenTracker->getEstimatedCostUsd();

        $totals = sprintf(
            '%d calls · %s input · %s output%s · ~$%.4f (Gemini)',
            $this->tokenTracker->getCalls(),
            $input,
            $output,
            $thinking > 0 ? sprintf(' · %s thinking', number_format($thinking)) : '',
            $cost,
        );
        $io->text($totals);

        $rows = [];
        foreach ($this->tokenTracker->getByAgent() as $agent => $data) {
            $rows[] = [
                $agent,
                $data['calls'],
                number_format($data['input']),
                number_format($data['output']),
                $data['thinking'] > 0 ? number_format($data['thinking']) : '—',
            ];
        }
        if ($rows !== []) {
            $io->table(['Agent', 'Calls', 'Input', 'Output', 'Thinking'], $rows);
        }
    }
}
