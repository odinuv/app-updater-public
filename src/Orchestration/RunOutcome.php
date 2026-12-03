<?php

declare(strict_types=1);

namespace App\Orchestration;

/**
 * What a finished or killed `app:upgrade` run means for the PR step; a missing artefact or unknown
 * status is a crash, never success.
 */
final readonly class RunOutcome
{
    public const string CRASHED     = 'crashed';
    public const string FAILED      = 'failed';
    public const string NO_CHANGES  = 'no-changes';
    public const string TIMEOUT     = 'timeout';
    public const string PARTIAL     = 'partial';
    public const string SUCCESS     = 'success';
    public const string PUSH_FAILED = 'push-failed';

    public function __construct(
        public string $outcome,
        public bool $openPr,
        public bool $draft,
    ) {
    }

    /**
     * @param ?array<string, mixed> $runJson
     */
    public static function decide(?array $runJson, bool $stateJsonExists, int $commitCount): self
    {
        if ($runJson === null || !$stateJsonExists) {
            return new self(self::CRASHED, false, false);
        }

        $hasCommits = $commitCount > 0;

        return match ($runJson['status'] ?? null) {
            'running'   => new self(self::TIMEOUT, $hasCommits, true),
            'halted'    => $hasCommits
                ? new self(self::PARTIAL, true, true)
                : new self(self::FAILED, false, false),
            'completed' => $hasCommits
                ? new self(self::SUCCESS, true, false)
                : new self(self::NO_CHANGES, false, false),
            default     => new self(self::CRASHED, false, false),
        };
    }
}
