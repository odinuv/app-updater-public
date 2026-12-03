<?php

declare(strict_types=1);

namespace App\Log;

/**
 * Run-scoped collector for the diagnostics summary.log carries. A mutable singleton like
 * {@see TokenTracker}: written by EphemeralBuildRetry, ComposerOutdatedStep and UpgradeCommand's
 * end-of-run findings, read by SummaryWriter and RunStatusWriter.
 */
final class RunReport
{
    /** @var array<string, int> test identifier => total failure occurrences across the run */
    private array $flakyTests = [];

    /** @var array<string, int> test identifier => times its failure was ignored across the run */
    private array $ignoredTests = [];

    private ?string $outdatedOutput = null;

    /** @var list<string> */
    private array $lockAnomalies = [];

    /** @var list<string> */
    private array $runtimeBugs = [];

    /**
     * Counts each element separately, so a repeated id — the same test failing on several
     * attempts — sums correctly.
     *
     * @param list<string> $testIds
     */
    public function addFlakyTests(array $testIds): void
    {
        foreach ($testIds as $id) {
            $this->flakyTests[$id] = ($this->flakyTests[$id] ?? 0) + 1;
        }
    }

    /** @return array<string, int> */
    public function getFlakyTests(): array
    {
        return $this->flakyTests;
    }

    /** @param list<string> $testIds */
    public function addIgnoredTests(array $testIds): void
    {
        foreach ($testIds as $id) {
            $this->ignoredTests[$id] = ($this->ignoredTests[$id] ?? 0) + 1;
        }
    }

    /** @return array<string, int> */
    public function getIgnoredTests(): array
    {
        return $this->ignoredTests;
    }

    public function setOutdatedOutput(string $output): void
    {
        $this->outdatedOutput = $output;
    }

    public function getOutdatedOutput(): ?string
    {
        return $this->outdatedOutput;
    }

    /** @param list<string> $lines {@see \App\Support\LockDiff::anomalies()} */
    public function setLockAnomalies(array $lines): void
    {
        $this->lockAnomalies = $lines;
    }

    /** @return list<string> */
    public function getLockAnomalies(): array
    {
        return $this->lockAnomalies;
    }

    /** @param list<string> $lines {@see \App\Support\RuntimeBugIdentifiers::inBaseline()} */
    public function setRuntimeBugs(array $lines): void
    {
        $this->runtimeBugs = $lines;
    }

    /** @return list<string> */
    public function getRuntimeBugs(): array
    {
        return $this->runtimeBugs;
    }
}
