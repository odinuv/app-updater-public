<?php

declare(strict_types=1);

namespace App\Pipeline;

final readonly class PipelineResult
{
    public function __construct(
        /** @var array<string, array{status: string, duration: float, note: string}> */
        public array $summary,
        public bool $failed,
        public ?string $failedStep = null,
    ) {
    }
}
