<?php

declare(strict_types=1);

namespace App\Feedback;

use App\GitHub\GhComment;
use App\GitHub\GhPull;

/**
 * Selection rules of the PR feedback loop; the PAT owner counts as a human commenter.
 */
final class FeedbackCollector
{
    public const string INPUT_LABEL = 'automated-update';
    public const string DONE_LABEL = 'feedback-processed';

    /**
     * @param list<GhComment> $comments
     * @return list<GhComment> non-bot comments
     */
    public static function humanComments(array $comments): array
    {
        return array_values(array_filter(
            $comments,
            static fn (GhComment $c): bool => !$c->authorIsBot,
        ));
    }

    /** @param list<GhComment> $comments */
    public static function decide(GhPull $pull, array $comments): CollectDecision
    {
        $human = self::humanComments($comments);

        if ($human !== []) {
            return new CollectDecision($pull, CollectDecision::PROCESS, $human);
        }

        return new CollectDecision(
            $pull,
            $pull->state === 'closed' ? CollectDecision::LABEL_ONLY : CollectDecision::SKIP,
            [],
        );
    }

    /**
     * @return list<string> repo-relative paths a unified diff touches, both sides of renames
     */
    public static function changedFiles(string $diff): array
    {
        $files = [];
        foreach (preg_split('/\R/', $diff) ?: [] as $line) {
            if (preg_match('#^(?:\+\+\+ b|--- a)/(.+?)\s*$#', $line, $m) === 1) {
                $files[$m[1]] = true;
            }
        }

        return array_map('strval', array_keys($files));
    }
}
