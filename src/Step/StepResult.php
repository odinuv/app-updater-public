<?php

declare(strict_types=1);

namespace App\Step;

final readonly class StepResult
{
    /**
     * @param list<string> $changedFiles
     */
    private function __construct(
        public StepStatus $status,
        public string $message,
        public array $changedFiles = [],
    ) {
    }

    /**
     * @param list<string> $changedFiles
     */
    public static function success(string $details, array $changedFiles): self
    {
        return new self(StepStatus::Success, $details, $changedFiles);
    }

    public static function nothingToDo(string $reason = ''): self
    {
        return new self(StepStatus::NothingToDo, $reason);
    }

    public static function prerequisiteFailed(string $reason): self
    {
        return new self(StepStatus::PrerequisiteFailed, $reason);
    }

    public static function buildFailed(string $reason): self
    {
        return new self(StepStatus::BuildFailed, $reason);
    }
}
