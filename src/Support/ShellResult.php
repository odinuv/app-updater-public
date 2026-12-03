<?php

declare(strict_types=1);

namespace App\Support;

final readonly class ShellResult
{
    public function __construct(
        public int $exitCode,
        public string $output,
    ) {
    }

    public function successful(): bool
    {
        return $this->exitCode === 0;
    }

    public function __toString(): string
    {
        return sprintf("Exit code: %d\nOutput:\n%s", $this->exitCode, $this->output);
    }
}
