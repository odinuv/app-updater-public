<?php

declare(strict_types=1);

namespace App\Feedback;

/**
 * The generality guard's verdict: violations (empty means pass) and soft review flags.
 */
final readonly class GuardReport
{
    /** @param list<string> $violations never hold target text */
    public function __construct(
        public array $violations,
        public bool $touchesStepLogic,
        public bool $touchesCiConfig = false,
    ) {
    }

    public function ok(): bool
    {
        return $this->violations === [];
    }
}
