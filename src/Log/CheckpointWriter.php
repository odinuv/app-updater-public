<?php

declare(strict_types=1);

namespace App\Log;

/**
 * Writes `var/upgrade-logs/<run>/state.json`: per executed step, the git HEAD before and after,
 * the phpstan baseline hash, a FixMemory snapshot and the composer constraint changes the step
 * made. That makes a `--from` resume land on a known point in repo history, and leaves a
 * machine-readable trail of which package versions each step moved.
 *
 * Skipped steps are not recorded, so the file reflects what actually ran, in order. Each
 * `record()` rewrites the file atomically, so a mid-pipeline crash still leaves valid JSON.
 */
final class CheckpointWriter
{
    private ?string $statePath = null;

    /** @var array<string, mixed> */
    private array $header = [];

    /** @var list<array<string, mixed>> */
    private array $checkpoints = [];

    public function init(string $logDir, string $workDir, string $runId): void
    {
        $this->statePath = $logDir . '/state.json';
        $this->header    = [
            'run_id'     => $runId,
            'started_at' => date('c'),
            'work_dir'   => $workDir,
        ];
        $this->checkpoints = [];
        $this->flush();
    }

    /**
     * @param array<string, array<string, int>>                  $fixMemorySnapshot
     * @param array<string, array{from: ?string, to: ?string}>   $versionChanges the require /
     *        require-dev constraints this step added, removed or changed, keyed by package
     */
    public function record(
        string $stepName,
        string $status,
        string $commitBefore,
        string $commitAfter,
        ?string $baselineHash,
        array $fixMemorySnapshot,
        array $versionChanges,
        float $durationS,
        string $note,
    ): void {
        if ($this->statePath === null) {
            return;
        }

        $this->checkpoints[] = [
            'step'            => $stepName,
            'status'          => $status,
            'commit_before'   => $commitBefore,
            'commit_after'    => $commitAfter,
            'baseline_hash'   => $baselineHash,
            'fix_memory'      => $fixMemorySnapshot,
            'version_changes' => $versionChanges,
            'duration_s'      => round($durationS, 1),
            'note'            => $note,
            'ended_at'        => date('c'),
        ];

        $this->flush();
    }

    private function flush(): void
    {
        if ($this->statePath === null) {
            return;
        }

        $payload = (string) json_encode(
            ['header' => $this->header, 'checkpoints' => $this->checkpoints],
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE,
        );

        $tmp = $this->statePath . '.tmp';
        file_put_contents($tmp, $payload);
        rename($tmp, $this->statePath);
    }
}
