<?php

declare(strict_types=1);

namespace App\GitHub;

/**
 * A GitHub repository.
 */
final readonly class GhRepo
{
    /**
     * @param list<string> $topics
     */
    public function __construct(
        public string $fullName,
        public string $name,
        public string $cloneUrl,
        public string $defaultBranch,
        public bool $archived,
        public array $topics,
    ) {
    }
}
