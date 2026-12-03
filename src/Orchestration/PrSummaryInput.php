<?php

declare(strict_types=1);

namespace App\Orchestration;

use App\Support\TextTail;

/**
 * The structured facts the PR-summary agent may see; never raw logs (the repo is public).
 */
final readonly class PrSummaryInput
{
    public const int MAX_TEXT_CHARS = 4000;

    /**
     * @param list<StepRow> $steps
     * @param array<string, array<string, array{from: ?string, to: ?string}>> $versionChangesByStep
     * @param list<string> $commitSubjects
     * @param list<string> $lockAnomalies
     * @param list<string> $runtimeBugs
     */
    public function __construct(
        public string $slug,
        public array $steps,
        public array $versionChangesByStep,
        public array $commitSubjects,
        public ?string $composerOutdated,
        public ?string $failedStep,
        public ?string $failedNote,
        public array $lockAnomalies = [],
        public array $runtimeBugs = [],
    ) {
    }

    public function render(): string
    {
        $lines = [sprintf('Repository: %s', $this->slug), '', 'Steps:'];
        foreach ($this->steps as $row) {
            $lines[] = sprintf('- %s: %s (%.1fs)', $row->step, $row->status, $row->durationS);
        }

        $lines[] = '';
        $lines[] = 'Version changes:';
        $any     = false;
        foreach ($this->versionChangesByStep as $step => $changes) {
            foreach ($changes as $package => $change) {
                $any     = true;
                $lines[] = sprintf(
                    '- [%s] %s: %s -> %s',
                    $step,
                    $package,
                    $change['from'] ?? '(none)',
                    $change['to'] ?? '(removed)',
                );
            }
        }
        if (!$any) {
            $lines[] = '- none';
        }

        $lines[] = '';
        $lines[] = 'Commits:';
        foreach ($this->commitSubjects as $subject) {
            $lines[] = '- ' . $subject;
        }
        if ($this->commitSubjects === []) {
            $lines[] = '- none';
        }

        $lines[] = '';
        $lines[] = 'Composer outdated:';
        $outdated = trim($this->composerOutdated ?? '');
        $lines[]  = $outdated !== '' ? TextTail::tail($outdated, self::MAX_TEXT_CHARS) : 'none';

        $findings = [
            'Lock anomalies'                    => $this->lockAnomalies,
            'Runtime bugs left in the baseline' => $this->runtimeBugs,
        ];
        foreach ($findings as $title => $items) {
            $lines[] = '';
            $lines[] = $title . ':';
            foreach ($items === [] ? ['none'] : $items as $item) {
                $lines[] = '- ' . $item;
            }
        }

        $lines[] = '';
        $lines[] = sprintf('Halted at: %s', $this->failedStep ?? 'none');
        if ($this->failedNote !== null && $this->failedNote !== '') {
            $lines[] = 'Halt note: ' . TextTail::tail($this->failedNote, self::MAX_TEXT_CHARS);
        }

        return implode("\n", $lines) . "\n";
    }
}
