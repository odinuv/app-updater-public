<?php

declare(strict_types=1);

namespace App\GitHub;

/**
 * A GitHub pull request, reduced to the fields used here.
 */
final readonly class GhPull
{
    /**
     * @param list<string> $labels
     */
    public function __construct(
        public string $repo,
        public int $number,
        public string $htmlUrl,
        public string $title,
        public string $body,
        public string $state,
        public bool $merged,
        public string $headRef,
        public string $baseRef,
        public string $headSha,
        public string $createdAt,
        public array $labels,
        public string $authorLogin,
    ) {
    }
}
