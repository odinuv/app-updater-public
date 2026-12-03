<?php

declare(strict_types=1);

namespace App\Feedback;

use App\GitHub\GhComment;
use App\GitHub\GhPull;

/**
 * What the feedback collector does with one PR, plus the human comments it was decided on.
 */
final readonly class CollectDecision
{
    public const string PROCESS = 'process';
    public const string LABEL_ONLY = 'label-only';
    public const string SKIP = 'skip';

    /** @param list<GhComment> $humanComments */
    public function __construct(
        public GhPull $pull,
        public string $action,
        public array $humanComments,
    ) {
    }
}
