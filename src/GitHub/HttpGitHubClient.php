<?php

declare(strict_types=1);

namespace App\GitHub;

use JsonException;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface as HttpExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * {@see GitHubClient} over the GitHub REST API.
 */
final class HttpGitHubClient implements GitHubClient
{
    private const int PER_PAGE = 100;

    public function __construct(
        private readonly HttpClientInterface $httpClient,
        #[Autowire('%env(string:default::UPDATER_GH_TOKEN)%')] private readonly string $token,
        private readonly string $apiBase = 'https://api.github.com',
    ) {
    }

    public function searchRepositories(string $query): array
    {
        $repos = [];
        foreach ($this->paginate('/search/repositories', ['q' => $query], 'items') as $item) {
            $repos[] = self::toRepo($item);
        }

        return $repos;
    }

    public function getRepository(string $fullName): GhRepo
    {
        return self::toRepo($this->getJson('/repos/' . $fullName));
    }

    public function getTreePaths(string $fullName, string $ref): array
    {
        $data = $this->getJson('/repos/' . $fullName . '/git/trees/' . rawurlencode($ref), ['recursive' => '1']);
        $paths = [];
        foreach (self::list($data, 'tree') as $entry) {
            if (self::str($entry, 'type') === 'blob') {
                $paths[] = self::str($entry, 'path');
            }
        }

        return $paths;
    }

    public function getFileContents(string $fullName, string $path, string $ref): ?string
    {
        $apiPath = '/repos/' . $fullName . '/contents/' . implode('/', array_map('rawurlencode', explode('/', $path)));
        $response = $this->send('GET', $apiPath, ['query' => ['ref' => $ref]]);
        if ($this->status('GET', $apiPath, $response) === 404) {
            return null;
        }
        $this->assertOk('GET', $apiPath, $response);

        $content = self::str(self::decode($response), 'content');
        $decoded = base64_decode(str_replace("\n", '', $content), true);
        if ($decoded === false) {
            throw new GitHubException(sprintf('GitHub GET %s returned undecodable content', $apiPath));
        }

        return $decoded;
    }

    public function listOpenPulls(string $fullName): array
    {
        $pulls = [];
        foreach ($this->paginate('/repos/' . $fullName . '/pulls', ['state' => 'open']) as $item) {
            $pulls[] = self::toPull($fullName, $item);
        }

        return $pulls;
    }

    public function getPull(string $fullName, int $number): GhPull
    {
        return self::toPull($fullName, $this->getJson('/repos/' . $fullName . '/pulls/' . $number));
    }

    public function searchPulls(string $query): array
    {
        $pulls = [];
        foreach ($this->paginate('/search/issues', ['q' => 'is:pr ' . $query], 'items') as $item) {
            $repoUrl = self::str($item, 'repository_url');
            $pos = strpos($repoUrl, '/repos/');
            if ($pos === false) {
                continue;
            }
            $pulls[] = $this->getPull(substr($repoUrl, $pos + 7), self::int($item, 'number'));
        }

        return $pulls;
    }

    public function getPullDiff(string $fullName, int $number): string
    {
        $path = '/repos/' . $fullName . '/pulls/' . $number;
        $response = $this->send('GET', $path, ['headers' => ['Accept' => 'application/vnd.github.diff']]);
        $this->assertOk('GET', $path, $response);

        try {
            return $response->getContent(false);
        } catch (HttpExceptionInterface $e) {
            throw new GitHubException(sprintf('GitHub GET %s failed: transport error', $path), 0, $e);
        }
    }

    public function listPullComments(string $fullName, int $number): array
    {
        $comments = [];
        $base = '/repos/' . $fullName;

        foreach ($this->paginate($base . '/issues/' . $number . '/comments') as $item) {
            $comments[] = self::toComment('issue', $item);
        }
        foreach ($this->paginate($base . '/pulls/' . $number . '/reviews') as $item) {
            if (trim(self::str($item, 'body')) !== '') {
                $comments[] = self::toComment('review', $item);
            }
        }
        foreach ($this->paginate($base . '/pulls/' . $number . '/comments') as $item) {
            $comments[] = self::toComment('review_comment', $item);
        }

        return $comments;
    }

    public function createPull(
        string $fullName,
        string $head,
        string $base,
        string $title,
        string $body,
        bool $draft,
    ): GhPull {
        $path = '/repos/' . $fullName . '/pulls';
        $response = $this->send('POST', $path, ['json' => [
            'head' => $head,
            'base' => $base,
            'title' => $title,
            'body' => $body,
            'draft' => $draft,
        ]]);
        $this->assertOk('POST', $path, $response);

        return self::toPull($fullName, self::decode($response));
    }

    public function ensureLabel(string $fullName, string $label, string $color): void
    {
        $path = '/repos/' . $fullName . '/labels';
        $response = $this->send('POST', $path, ['json' => ['name' => $label, 'color' => $color]]);
        if ($this->status('POST', $path, $response) === 422 && $this->isAlreadyExists($response)) {
            return;
        }
        $this->assertOk('POST', $path, $response);
    }

    public function addLabels(string $fullName, int $number, array $labels): void
    {
        $path = '/repos/' . $fullName . '/issues/' . $number . '/labels';
        $this->assertOk('POST', $path, $this->send('POST', $path, ['json' => ['labels' => $labels]]));
    }

    /**
     * @param array<string, string> $query
     * @return list<array<mixed>>
     */
    private function paginate(string $path, array $query = [], ?string $itemsKey = null): array
    {
        $items = [];
        $url = $this->apiBase . $path;
        $options = ['query' => $query + ['per_page' => (string) self::PER_PAGE]];

        while ($url !== null) {
            $response = $this->send('GET', $url, $options);
            $this->assertOk('GET', $path, $response);
            $data = self::decode($response);
            $items = [...$items, ...($itemsKey !== null ? self::list($data, $itemsKey) : self::listOfRows($data))];

            $url = $this->nextUrl($response, $path);
            $options = [];
        }

        return $items;
    }

    /**
     * @param array<string, string> $query
     * @return array<mixed>
     */
    private function getJson(string $path, array $query = []): array
    {
        $response = $this->send('GET', $path, $query === [] ? [] : ['query' => $query]);
        $this->assertOk('GET', $path, $response);

        return self::decode($response);
    }

    /** @param array<string, mixed> $options */
    private function send(string $method, string $pathOrUrl, array $options = []): ResponseInterface
    {
        $url = str_starts_with($pathOrUrl, 'http') ? $pathOrUrl : $this->apiBase . $pathOrUrl;
        $headers = [
            'Authorization' => 'Bearer ' . $this->token,
            'Accept' => 'application/vnd.github+json',
            'X-GitHub-Api-Version' => '2022-11-28',
        ];
        $extra = $options['headers'] ?? [];
        $options['headers'] = (is_array($extra) ? $extra : []) + $headers;

        try {
            return $this->httpClient->request($method, $url, $options);
        } catch (HttpExceptionInterface $e) {
            throw new GitHubException(sprintf('GitHub %s %s failed: transport error', $method, $pathOrUrl), 0, $e);
        }
    }

    private function status(string $method, string $path, ResponseInterface $response): int
    {
        try {
            return $response->getStatusCode();
        } catch (HttpExceptionInterface $e) {
            throw new GitHubException(sprintf('GitHub %s %s failed: transport error', $method, $path), 0, $e);
        }
    }

    private function assertOk(string $method, string $path, ResponseInterface $response): void
    {
        $status = $this->status($method, $path, $response);
        if ($status < 200 || $status >= 300) {
            throw new GitHubException(sprintf('GitHub %s %s failed with status %d', $method, $path, $status));
        }
    }

    private function isAlreadyExists(ResponseInterface $response): bool
    {
        try {
            $data = self::decode($response);
        } catch (GitHubException) {
            return false;
        }
        foreach (self::list($data, 'errors') as $error) {
            if (self::str($error, 'code') === 'already_exists') {
                return true;
            }
        }

        return false;
    }

    private function nextUrl(ResponseInterface $response, string $path): ?string
    {
        try {
            $link = $response->getHeaders(false)['link'][0] ?? '';
        } catch (HttpExceptionInterface $e) {
            throw new GitHubException(sprintf('GitHub GET %s failed: transport error', $path), 0, $e);
        }
        if (preg_match('/<([^>]+)>\s*;\s*rel="next"/', $link, $m) === 1) {
            return $m[1];
        }

        return null;
    }

    /** @return array<mixed> */
    private static function decode(ResponseInterface $response): array
    {
        try {
            $data = json_decode($response->getContent(false), true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException | HttpExceptionInterface $e) {
            throw new GitHubException('GitHub returned an undecodable response', 0, $e);
        }
        if (!is_array($data)) {
            throw new GitHubException('GitHub returned an unexpected response shape');
        }

        return $data;
    }

    /** @param array<mixed> $data */
    private static function str(array $data, string $key): string
    {
        $v = $data[$key] ?? '';

        return is_string($v) ? $v : '';
    }

    /** @param array<mixed> $data */
    private static function int(array $data, string $key): int
    {
        $v = $data[$key] ?? 0;

        return is_int($v) ? $v : 0;
    }

    /** @param array<mixed> $data */
    private static function bool(array $data, string $key): bool
    {
        return ($data[$key] ?? false) === true;
    }

    /**
     * @param array<mixed> $data
     * @return array<mixed>
     */
    private static function obj(array $data, string $key): array
    {
        $v = $data[$key] ?? [];

        return is_array($v) ? $v : [];
    }

    /**
     * @param array<mixed> $data
     * @return list<array<mixed>>
     */
    private static function list(array $data, string $key): array
    {
        return self::listOfRows(self::obj($data, $key));
    }

    /**
     * @param array<mixed> $rows
     * @return list<array<mixed>>
     */
    private static function listOfRows(array $rows): array
    {
        $out = [];
        foreach ($rows as $item) {
            if (is_array($item)) {
                $out[] = $item;
            }
        }

        return $out;
    }

    /** @param array<mixed> $data */
    private static function toRepo(array $data): GhRepo
    {
        $topics = [];
        foreach (self::obj($data, 'topics') as $topic) {
            if (is_string($topic)) {
                $topics[] = $topic;
            }
        }

        return new GhRepo(
            self::str($data, 'full_name'),
            self::str($data, 'name'),
            self::str($data, 'clone_url'),
            self::str($data, 'default_branch'),
            self::bool($data, 'archived'),
            $topics,
        );
    }

    /** @param array<mixed> $data */
    private static function toPull(string $repo, array $data): GhPull
    {
        $labels = [];
        foreach (self::list($data, 'labels') as $label) {
            $labels[] = self::str($label, 'name');
        }
        $head = self::obj($data, 'head');

        return new GhPull(
            $repo,
            self::int($data, 'number'),
            self::str($data, 'html_url'),
            self::str($data, 'title'),
            self::str($data, 'body'),
            self::str($data, 'state'),
            self::bool($data, 'merged') || self::str($data, 'merged_at') !== '',
            self::str($head, 'ref'),
            self::str(self::obj($data, 'base'), 'ref'),
            self::str($head, 'sha'),
            self::str($data, 'created_at'),
            $labels,
            self::str(self::obj($data, 'user'), 'login'),
        );
    }

    /** @param array<mixed> $data */
    private static function toComment(string $kind, array $data): GhComment
    {
        $user = self::obj($data, 'user');
        $login = self::str($user, 'login');
        // Outdated comments have a null `line`.
        $line = $data['line'] ?? $data['original_line'] ?? null;
        $path = $data['path'] ?? null;
        $hunk = $data['diff_hunk'] ?? null;

        return new GhComment(
            $kind,
            self::int($data, 'id'),
            $login,
            self::str($user, 'type') === 'Bot' || str_ends_with($login, '[bot]'),
            self::str($data, 'html_url'),
            self::str($data, 'body'),
            is_string($path) ? $path : null,
            is_int($line) ? $line : null,
            is_string($hunk) ? $hunk : null,
        );
    }
}
