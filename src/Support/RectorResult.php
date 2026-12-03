<?php

declare(strict_types=1);

namespace App\Support;

final readonly class RectorResult
{
    /**
     * @param list<string> $changedFiles Paths reported as modified by Rector, as Rector emitted them
     *                                   (usually absolute; not always — depends on the version).
     * @param list<string> $skippedFiles Files Rector errored on and left unchanged, in a run that
     *                                   still counts as successful.
     */
    public function __construct(
        public bool $successful,
        public array $changedFiles,
        public string $output,
        public array $skippedFiles = [],
    ) {
    }
}
