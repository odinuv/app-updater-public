<?php

declare(strict_types=1);

namespace App\Orchestration;

use App\GitHub\GitHubClient;
use RuntimeException;

/**
 * Picks the least recently attempted unit, stacked on its open PR chain. An override sees only part
 * of the world, so it leaves the history unpruned.
 */
final readonly class TargetSelector
{
    public function __construct(private GitHubClient $github)
    {
    }

    /** @param ?string $override "owner/repo" or "owner/repo:libs/name" */
    public function select(
        string $org,
        string $topic,
        RunHistory $history,
        ?string $override,
        string $runId,
        string $today,
    ): Selection {
        // Hand-typed in the workflow_dispatch form, so stray whitespace is common.
        $override   = $override === null ? '' : trim($override);
        $overriding = $override !== '';
        $unitFilter = null;
        if ($overriding) {
            $parts      = array_map('trim', explode(':', $override, 2));
            $unitFilter = $parts[1] ?? null;
            $repo       = $this->github->getRepository($parts[0]);
            if ($repo->archived || !in_array($topic, $repo->topics, true)) {
                throw new RuntimeException(sprintf(
                    'Repository %s is archived or lacks the "%s" topic',
                    $repo->fullName,
                    $topic,
                ));
            }
            $repos = [$repo];
        } else {
            $repos = $this->github->searchRepositories(sprintf('org:%s topic:%s archived:false', $org, $topic));
        }

        $candidates = [];
        $liveSlugs  = [];
        foreach ($repos as $repo) {
            $units = UnitEnumerator::fromTree(
                $repo,
                $this->github->getTreePaths($repo->fullName, $repo->defaultBranch),
            );
            foreach ($units as $unit) {
                $liveSlugs[] = $unit->slug;
                if ($unitFilter === null || $unit->unitPath === $unitFilter) {
                    $candidates[] = $unit;
                }
            }
        }

        if (!$overriding) {
            $history->prune($liveSlugs);
        }

        if ($candidates === []) {
            throw new RuntimeException('No upgrade units found');
        }

        $key = static fn (UpgradeUnit $u): array => [
            $history->lastAttemptAt($u->slug) === null ? 0 : 1,
            $history->lastAttemptAt($u->slug) ?? '',
            $u->slug,
        ];
        usort($candidates, static fn (UpgradeUnit $a, UpgradeUnit $b): int => $key($a) <=> $key($b));

        $unit = $candidates[0];
        $tip  = ChainResolver::tip($unit->slug, $this->github->listOpenPulls($unit->repo));

        return new Selection(
            $unit,
            $tip->headRef ?? $unit->defaultBranch,
            $tip?->number,
            ChainResolver::branchPrefix($unit->slug) . $today . '-' . $runId,
        );
    }
}
