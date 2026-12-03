<?php

declare(strict_types=1);

namespace App\Tests\GitHub;

use App\GitHub\GitHubException;
use App\GitHub\HttpGitHubClient;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class HttpGitHubClientTest extends TestCase
{
    /** @return array<string, mixed> */
    private static function pull(int $n, string $head, string $label): array
    {
        return [
            'number' => $n,
            'html_url' => 'https://github.com/keboola/drachenfunke/pull/' . $n,
            'title' => 'T' . $n,
            'body' => null,
            'state' => 'open',
            'merged' => false,
            'created_at' => '2026-10-01T00:00:00Z',
            'head' => ['ref' => $head, 'sha' => 'abc'],
            'base' => ['ref' => 'main'],
            'labels' => [['name' => $label]],
            'user' => ['login' => 'octo'],
        ];
    }

    public function testListOpenPullsFollowsPagination(): void
    {
        $client = new HttpGitHubClient(new MockHttpClient([
            new MockResponse(
                (string) json_encode([self::pull(1, 'feat-a', 'x')]),
                ['response_headers' => ['Link' => '<https://api.github.com/x?page=2>; rel="next"']],
            ),
            new MockResponse((string) json_encode([self::pull(2, 'feat-b', 'y')])),
        ]), 'tok');

        $pulls = $client->listOpenPulls('keboola/drachenfunke');

        self::assertCount(2, $pulls);
        self::assertSame('feat-a', $pulls[0]->headRef);
        self::assertSame(['y'], $pulls[1]->labels);
        self::assertSame('keboola/drachenfunke', $pulls[1]->repo);
    }

    public function testGetFileContentsReturnsNullOn404(): void
    {
        $client = new HttpGitHubClient(new MockHttpClient([new MockResponse('{}', ['http_code' => 404])]), 'tok');

        self::assertNull($client->getFileContents('keboola/drachenfunke', 'README.md', 'main'));
    }

    public function testGetFileContentsDecodesBase64(): void
    {
        $client = new HttpGitHubClient(new MockHttpClient([
            new MockResponse((string) json_encode(['content' => base64_encode("hello\n"), 'encoding' => 'base64'])),
        ]), 'tok');

        self::assertSame("hello\n", $client->getFileContents('keboola/drachenfunke', 'README.md', 'main'));
    }

    public function testEnsureLabelToleratesAlreadyExists(): void
    {
        $client = new HttpGitHubClient(new MockHttpClient([
            new MockResponse('{"errors":[{"code":"already_exists"}]}', ['http_code' => 422]),
        ]), 'tok');

        $client->ensureLabel('keboola/drachenfunke', 'automated-update', 'ededed');
        $this->addToAssertionCount(1);
    }

    public function testErrorDoesNotLeakBody(): void
    {
        $client = new HttpGitHubClient(new MockHttpClient([new MockResponse('SECRET', ['http_code' => 500])]), 'tok');

        try {
            $client->getRepository('keboola/drachenfunke');
            self::fail('Expected GitHubException');
        } catch (GitHubException $e) {
            self::assertStringNotContainsString('SECRET', $e->getMessage());
            self::assertStringContainsString('500', $e->getMessage());
        }
    }

    public function testListPullCommentsMarksBots(): void
    {
        $client = new HttpGitHubClient(new MockHttpClient([
            new MockResponse((string) json_encode([[
                'id' => 1, 'user' => ['login' => 'dependabot[bot]', 'type' => 'Bot'],
                'html_url' => 'u1', 'body' => 'issue comment',
            ]])),
            new MockResponse((string) json_encode([[
                'id' => 2, 'user' => ['login' => 'human', 'type' => 'User'], 'html_url' => 'u2', 'body' => '',
            ]])),
            new MockResponse((string) json_encode([[
                'id' => 3, 'user' => ['login' => 'rev', 'type' => 'User'], 'html_url' => 'u3', 'body' => 'fix it',
                'path' => 'src/A.php', 'line' => 12, 'diff_hunk' => '@@ -1 +1 @@',
            ]])),
        ]), 'tok');

        $comments = $client->listPullComments('keboola/drachenfunke', 5);

        self::assertCount(2, $comments);
        self::assertSame('issue', $comments[0]->kind);
        self::assertTrue($comments[0]->authorIsBot);
        self::assertSame('review_comment', $comments[1]->kind);
        self::assertFalse($comments[1]->authorIsBot);
        self::assertSame('src/A.php', $comments[1]->path);
        self::assertSame(12, $comments[1]->line);
        self::assertSame('@@ -1 +1 @@', $comments[1]->diffHunk);
    }

    public function testOutdatedReviewCommentFallsBackToOriginalLine(): void
    {
        $client = new HttpGitHubClient(new MockHttpClient([
            new MockResponse('[]'),
            new MockResponse('[]'),
            new MockResponse((string) json_encode([[
                'id' => 3, 'user' => ['login' => 'rev', 'type' => 'User'], 'html_url' => 'u3', 'body' => 'old',
                'path' => 'src/A.php', 'line' => null, 'original_line' => 8, 'diff_hunk' => '@@',
            ]])),
        ]), 'tok');

        $comments = $client->listPullComments('keboola/drachenfunke', 5);

        self::assertSame(8, $comments[0]->line);
    }
}
