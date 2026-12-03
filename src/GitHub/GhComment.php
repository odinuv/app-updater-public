<?php

declare(strict_types=1);

namespace App\GitHub;

/**
 * One piece of PR feedback; `path`, `line` and `diffHunk` are set only for inline comments.
 */
final readonly class GhComment
{
    public function __construct(
        public string $kind,
        public int $id,
        public string $authorLogin,
        public bool $authorIsBot,
        public string $htmlUrl,
        public string $body,
        public ?string $path,
        public ?int $line,
        public ?string $diffHunk,
    ) {
    }
}
