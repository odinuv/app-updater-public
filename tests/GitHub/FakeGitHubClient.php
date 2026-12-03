<?php

declare(strict_types=1);

namespace App\Tests\GitHub;

use App\GitHub\GhComment;
use App\GitHub\GhPull;
use App\GitHub\GhRepo;
use App\GitHub\GitHubClient;
use App\GitHub\GitHubException;
use LogicException;

/**
 * In-memory {@see GitHubClient}; unseeded keys throw so a forgotten fixture fails loudly.
 */
final class FakeGitHubClient implements GitHubClient
{
    /** @var list<GhRepo> */
    public array $repos = [];

    /** @var array<string, list<string>> keyed "repo@ref" */
    public array $trees = [];

    /** @var array<string, string> keyed "repo@ref:path" */
    public array $files = [];

    /** @var list<GhPull> */
    public array $pulls = [];

    /** @var array<string, list<GhComment>> keyed "repo#n" */
    public array $comments = [];

    /** @var array<string, string> keyed "repo#n" */
    public array $diffs = [];

    /** @var list<GhPull> */
    public array $createdPulls = [];

    /** @var list<array{repo: string, number: int, labels: list<string>}> */
    public array $addedLabels = [];

    /** @var list<array{repo: string, label: string, color: string}> */
    public array $ensuredLabels = [];

    /** @var list<string> method names that throw GitHubException (createPull, ensureLabel, addLabels) */
    public array $failOn = [];

    public function searchRepositories(string $query): array
    {
        $topics = [];
        $excludeArchived = false;
        foreach (self::tokens($query) as $token) {
            if (str_starts_with($token, 'topic:')) {
                $topics[] = substr($token, 6);
            } elseif ($token === 'archived:false') {
                $excludeArchived = true;
            }
        }

        $found = [];
        foreach ($this->repos as $repo) {
            if ($excludeArchived && $repo->archived) {
                continue;
            }
            if (array_diff($topics, $repo->topics) !== []) {
                continue;
            }
            $found[] = $repo;
        }

        return $found;
    }

    public function getRepository(string $fullName): GhRepo
    {
        foreach ($this->repos as $repo) {
            if ($repo->fullName === $fullName) {
                return $repo;
            }
        }

        throw new LogicException(sprintf('FakeGitHubClient: unknown repository "%s"', $fullName));
    }

    public function getTreePaths(string $fullName, string $ref): array
    {
        return $this->trees[$fullName . '@' . $ref]
            ?? throw new LogicException(sprintf('FakeGitHubClient: unknown tree "%s@%s"', $fullName, $ref));
    }

    public function getFileContents(string $fullName, string $path, string $ref): ?string
    {
        $key = $fullName . '@' . $ref . ':' . $path;
        if (array_key_exists($key, $this->files)) {
            return $this->files[$key];
        }
        if (array_key_exists($fullName . '@' . $ref, $this->trees)) {
            return null;
        }

        throw new LogicException(sprintf('FakeGitHubClient: unknown file "%s"', $key));
    }

    public function listOpenPulls(string $fullName): array
    {
        return array_values(array_filter(
            $this->pulls,
            static fn (GhPull $p): bool => $p->repo === $fullName && $p->state === 'open',
        ));
    }

    public function getPull(string $fullName, int $number): GhPull
    {
        foreach ($this->pulls as $pull) {
            if ($pull->repo === $fullName && $pull->number === $number) {
                return $pull;
            }
        }

        throw new LogicException(sprintf('FakeGitHubClient: unknown pull "%s#%d"', $fullName, $number));
    }

    public function searchPulls(string $query): array
    {
        $with = [];
        $without = [];
        $state = null;
        $org = null;
        foreach (self::tokens($query) as $token) {
            if (str_starts_with($token, '-label:')) {
                $without[] = substr($token, 7);
            } elseif (str_starts_with($token, 'label:')) {
                $with[] = substr($token, 6);
            } elseif ($token === 'is:open' || $token === 'is:closed') {
                $state = substr($token, 3);
            } elseif (str_starts_with($token, 'org:')) {
                $org = substr($token, 4);
            }
        }

        return array_values(array_filter(
            $this->pulls,
            static fn (GhPull $p): bool => ($state === null || $p->state === $state)
                && ($org === null || str_starts_with($p->repo, $org . '/'))
                && array_diff($with, $p->labels) === []
                && array_intersect($without, $p->labels) === [],
        ));
    }

    public function getPullDiff(string $fullName, int $number): string
    {
        return $this->diffs[$fullName . '#' . $number]
            ?? throw new LogicException(sprintf('FakeGitHubClient: unknown diff "%s#%d"', $fullName, $number));
    }

    public function listPullComments(string $fullName, int $number): array
    {
        return $this->comments[$fullName . '#' . $number]
            ?? throw new LogicException(sprintf('FakeGitHubClient: unknown comments "%s#%d"', $fullName, $number));
    }

    public function createPull(
        string $fullName,
        string $head,
        string $base,
        string $title,
        string $body,
        bool $draft,
    ): GhPull {
        $this->maybeFail('createPull');
        $numbers = array_map(static fn (GhPull $p): int => $p->number, [...$this->pulls, ...$this->createdPulls]);
        $number = $numbers === [] ? 1 : max($numbers) + 1;
        $pull = new GhPull(
            $fullName,
            $number,
            sprintf('https://github.com/%s/pull/%d', $fullName, $number),
            $title,
            $body,
            'open',
            false,
            $head,
            $base,
            'fake-sha-' . $number,
            '2026-01-01T00:00:00Z',
            [],
            'fake-bot',
        );
        $this->createdPulls[] = $pull;
        $this->pulls[] = $pull;

        return $pull;
    }

    public function ensureLabel(string $fullName, string $label, string $color): void
    {
        $this->maybeFail('ensureLabel');
        $this->ensuredLabels[] = ['repo' => $fullName, 'label' => $label, 'color' => $color];
    }

    public function addLabels(string $fullName, int $number, array $labels): void
    {
        $this->maybeFail('addLabels');
        $this->addedLabels[] = ['repo' => $fullName, 'number' => $number, 'labels' => $labels];
    }

    /** @return list<string> */
    private static function tokens(string $query): array
    {
        return preg_split('/\s+/', trim($query), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    }

    private function maybeFail(string $method): void
    {
        if (in_array($method, $this->failOn, true)) {
            throw new GitHubException('FakeGitHubClient: forced failure of ' . $method);
        }
    }
}
