<?php

declare(strict_types=1);

namespace App\Log;

/**
 * Writes `run.json`, the run's verdict for CI. A `running` status that survives the job means the
 * process was killed, which `app:open-pr` reads as a timeout.
 */
final class RunStatusWriter
{
    public const string STATUS_RUNNING   = 'running';
    public const string STATUS_COMPLETED = 'completed';
    public const string STATUS_HALTED    = 'halted';

    private ?string $path = null;

    private string $runId = '';

    private string $startedAt = '';

    private float $startedMicro = 0.0;

    public function init(string $logDir, string $runId): void
    {
        $this->path         = $logDir . '/run.json';
        $this->runId        = $runId;
        $this->startedAt    = date('c');
        $this->startedMicro = microtime(true);

        $this->write(self::STATUS_RUNNING, null, null, null, null, 0.0, [], null, [], []);
    }

    /**
     * @param self::STATUS_COMPLETED|self::STATUS_HALTED                          $status
     * @param array<string, array{input: int, output: int, thinking: int, calls: int}> $tokensByAgent
     * @param list<string> $lockAnomalies
     * @param list<string> $runtimeBugs
     */
    public function finish(
        string $status,
        ?string $failedStep,
        ?string $failedNote,
        float $costUsd,
        array $tokensByAgent,
        ?string $composerOutdated,
        array $lockAnomalies = [],
        array $runtimeBugs = [],
    ): void {
        if ($this->path === null) {
            return;
        }

        $this->write(
            $status,
            $failedStep,
            $failedNote,
            date('c'),
            round(microtime(true) - $this->startedMicro, 1),
            $costUsd,
            $tokensByAgent,
            $composerOutdated,
            $lockAnomalies,
            $runtimeBugs,
        );
    }

    /**
     * @param array<string, array{input: int, output: int, thinking: int, calls: int}> $tokensByAgent
     * @param list<string> $lockAnomalies
     * @param list<string> $runtimeBugs
     */
    private function write(
        string $status,
        ?string $failedStep,
        ?string $failedNote,
        ?string $endedAt,
        ?float $durationS,
        float $costUsd,
        array $tokensByAgent,
        ?string $composerOutdated,
        array $lockAnomalies,
        array $runtimeBugs,
    ): void {
        if ($this->path === null) {
            return;
        }

        $payload = (string) json_encode(
            [
                'run_id'            => $this->runId,
                'status'            => $status,
                'failed_step'       => $failedStep,
                'failed_note'       => $failedNote,
                'started_at'        => $this->startedAt,
                'ended_at'          => $endedAt,
                'duration_s'        => $durationS,
                'cost_usd'          => $costUsd,
                'tokens_by_agent'   => (object) $tokensByAgent,
                'composer_outdated' => $composerOutdated,
                'lock_anomalies'    => $lockAnomalies,
                'runtime_bugs'      => $runtimeBugs,
            ],
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE,
        );

        $tmp = $this->path . '.tmp';
        file_put_contents($tmp, $payload);
        rename($tmp, $this->path);
    }
}
