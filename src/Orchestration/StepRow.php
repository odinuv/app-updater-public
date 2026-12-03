<?php

declare(strict_types=1);

namespace App\Orchestration;

/**
 * A row of the PR body's steps table; malformed checkpoints are skipped.
 */
final readonly class StepRow
{
    public function __construct(
        public string $step,
        public string $status,
        public float $durationS,
        public string $commitAfter,
        public string $commitBefore,
    ) {
    }

    /**
     * @param array<mixed> $state
     * @return list<self>
     */
    public static function fromState(array $state): array
    {
        $checkpoints = $state['checkpoints'] ?? null;
        if (!is_array($checkpoints)) {
            return [];
        }

        $rows = [];
        foreach ($checkpoints as $cp) {
            if (!is_array($cp) || !is_string($cp['step'] ?? null)) {
                continue;
            }
            $duration = $cp['duration_s'] ?? 0;
            $rows[]   = new self(
                $cp['step'],
                is_string($cp['status'] ?? null) ? $cp['status'] : '',
                is_int($duration) || is_float($duration) ? (float) $duration : 0.0,
                is_string($cp['commit_after'] ?? null) ? $cp['commit_after'] : '',
                is_string($cp['commit_before'] ?? null) ? $cp['commit_before'] : '',
            );
        }

        return $rows;
    }
}
