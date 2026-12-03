<?php

declare(strict_types=1);

namespace App\GitHub;

/**
 * The slice of the GitHub REST API the CI commands need; tests use an in-memory fake.
 */
interface GitHubClient
{
    /** @return list<GhRepo> */
    public function searchRepositories(string $query): array;

    public function getRepository(string $fullName): GhRepo;

    /** @return list<string> blob paths at $ref */
    public function getTreePaths(string $fullName, string $ref): array;

    public function getFileContents(string $fullName, string $path, string $ref): ?string;

    /** @return list<GhPull> */
    public function listOpenPulls(string $fullName): array;

    public function getPull(string $fullName, int $number): GhPull;

    /** @return list<GhPull> */
    public function searchPulls(string $query): array;

    public function getPullDiff(string $fullName, int $number): string;

    /** @return list<GhComment> */
    public function listPullComments(string $fullName, int $number): array;

    public function createPull(
        string $fullName,
        string $head,
        string $base,
        string $title,
        string $body,
        bool $draft,
    ): GhPull;

    public function ensureLabel(string $fullName, string $label, string $color): void;

    /** @param list<string> $labels */
    public function addLabels(string $fullName, int $number, array $labels): void;
}
