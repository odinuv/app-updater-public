<?php

declare(strict_types=1);

namespace App\Orchestration;

use App\GitHub\GitHubClient;
use App\GitHub\GitHubException;

/**
 * Pushes the branch, opens the PR and labels it. Once the PR exists its URL is always returned,
 * since dropping it would let the next run open a duplicate.
 */
final readonly class PrPublisher
{
    public function __construct(private GitHubClient $github)
    {
    }

    /**
     * @param callable(): bool $push
     * @return array{url: string, labelled: bool}
     * @throws GitHubException
     * @throws PushFailedException
     */
    public function publish(
        string $repo,
        string $branch,
        string $base,
        string $title,
        string $body,
        bool $draft,
        callable $push,
    ): array {
        if (!$push()) {
            throw new PushFailedException('git push failed');
        }

        $this->github->ensureLabel($repo, ChainResolver::LABEL, 'ededed');
        $pull = $this->github->createPull($repo, $branch, $base, $title, $body, $draft);

        try {
            $this->github->addLabels($repo, $pull->number, [ChainResolver::LABEL]);
            $labelled = true;
        } catch (GitHubException) {
            $labelled = false;
        }

        return ['url' => $pull->htmlUrl, 'labelled' => $labelled];
    }
}
