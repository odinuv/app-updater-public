<?php

declare(strict_types=1);

namespace App\Orchestration;

/**
 * Typed access to `run.json` and `state.json`; a missing file yields empty values, which
 * {@see RunOutcome::decide()} reads as a crash.
 */
final readonly class RunArtifacts
{
    /**
     * @param ?array<string, mixed> $runJson
     * @param ?array<mixed> $state
     */
    private function __construct(
        private ?array $runJson,
        private ?array $state,
    ) {
    }

    public static function load(string $logDir): self
    {
        $run = self::readJson($logDir . '/run.json');
        /** @var ?array<string, mixed> $run */

        return new self($run, self::readJson($logDir . '/state.json'));
    }

    /** @return ?array<string, mixed> */
    public function runJson(): ?array
    {
        return $this->runJson;
    }

    public function stateExists(): bool
    {
        return $this->state !== null;
    }

    /** @return list<StepRow> */
    public function steps(): array
    {
        return $this->state === null ? [] : StepRow::fromState($this->state);
    }

    /** @return array<string, array<string, array{from: ?string, to: ?string}>> */
    public function versionChangesByStep(): array
    {
        $checkpoints = $this->state['checkpoints'] ?? null;
        if (!is_array($checkpoints)) {
            return [];
        }

        $result = [];
        foreach ($checkpoints as $cp) {
            if (!is_array($cp) || !is_string($cp['step'] ?? null) || !is_array($cp['version_changes'] ?? null)) {
                continue;
            }
            $changes = [];
            foreach ($cp['version_changes'] as $package => $change) {
                if (!is_string($package) || !is_array($change)) {
                    continue;
                }
                $from              = $change['from'] ?? null;
                $to                = $change['to'] ?? null;
                $changes[$package] = [
                    'from' => is_string($from) ? $from : null,
                    'to'   => is_string($to) ? $to : null,
                ];
            }
            if ($changes !== []) {
                $result[$cp['step']] = $changes;
            }
        }

        return $result;
    }

    public function costUsd(): float
    {
        $cost = $this->runJson['cost_usd'] ?? null;

        return is_int($cost) || is_float($cost) ? (float) $cost : 0.0;
    }

    public function durationS(): ?float
    {
        $duration = $this->runJson['duration_s'] ?? null;

        return is_int($duration) || is_float($duration) ? (float) $duration : null;
    }

    public function failedStep(): ?string
    {
        return $this->runString('failed_step');
    }

    public function failedNote(): ?string
    {
        return $this->runString('failed_note');
    }

    public function composerOutdated(): ?string
    {
        return $this->runString('composer_outdated');
    }

    /** @return list<string> */
    public function lockAnomalies(): array
    {
        return $this->runStrings('lock_anomalies');
    }

    /** @return list<string> */
    public function runtimeBugs(): array
    {
        return $this->runStrings('runtime_bugs');
    }

    /** @return list<string> */
    private function runStrings(string $key): array
    {
        $value = $this->runJson[$key] ?? null;

        return is_array($value) ? array_values(array_filter($value, 'is_string')) : [];
    }

    private function runString(string $key): ?string
    {
        $value = $this->runJson[$key] ?? null;

        return is_string($value) ? $value : null;
    }

    /** @return ?array<mixed> */
    private static function readJson(string $path): ?array
    {
        $raw = is_file($path) ? file_get_contents($path) : false;
        if ($raw === false) {
            return null;
        }
        $data = json_decode($raw, true);

        return is_array($data) ? $data : null;
    }
}
