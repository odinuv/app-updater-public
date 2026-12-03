<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Outcome of {@see ComposerUpgradeTrial::attempt()}: either the candidate that resolved, with
 * its label and composer result, or the per-candidate failure detail for the NothingToDo message.
 * `unmatched` lists the root requirements composer found no release for (see
 * {@see ComposerRunResult::requirementsWithNoMatchingRelease()}); declined candidates have none.
 */
final readonly class TrialResult
{
    /**
     * @param list<array{label: string, outcome: string, detail: string, unmatched?: list<string>}> $failedTrials
     */
    private function __construct(
        public bool $resolved,
        public ?string $label,
        public ?ComposerRunResult $result,
        public array $failedTrials,
    ) {
    }

    public static function resolved(string $label, ComposerRunResult $result): self
    {
        return new self(true, $label, $result, []);
    }

    /**
     * @param list<array{label: string, outcome: string, detail: string, unmatched?: list<string>}> $failedTrials
     */
    public static function exhausted(array $failedTrials): self
    {
        return new self(false, null, null, $failedTrials);
    }
}
