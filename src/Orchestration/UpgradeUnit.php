<?php

declare(strict_types=1);

namespace App\Orchestration;

/**
 * A whole repo or one `libs/<name>` package; the slug names its state, branch and secrets.
 */
final readonly class UpgradeUnit
{
    public function __construct(
        public string $repo,
        public string $repoName,
        public string $cloneUrl,
        public string $defaultBranch,
        public string $unitPath,
        public string $slug,
    ) {
    }

    /** Prefix of the per-unit secrets. */
    public function secretPrefix(): string
    {
        return 'TARGET_' . strtoupper(str_replace(['-', '.'], '_', $this->slug)) . '__';
    }
}
