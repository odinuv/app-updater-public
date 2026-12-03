<?php

declare(strict_types=1);

namespace App\Tests\Feedback;

use App\Command\FeedbackOpenPrCommand;
use App\Feedback\FeedbackBundle;
use App\GitHub\GhComment;
use App\GitHub\GhPull;
use App\Tests\GitHub\FakeGitHubClient;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

/** Runs against a scratch git repository; never pushes. */
final class FeedbackOpenPrCommandTest extends TestCase
{
    private const array IDENTITY = [
        'GIT_AUTHOR_NAME' => 't', 'GIT_AUTHOR_EMAIL' => 't@example.com',
        'GIT_COMMITTER_NAME' => 't', 'GIT_COMMITTER_EMAIL' => 't@example.com',
    ];

    private string $root;
    private string $repo;
    private string $bundle;
    private FakeGitHubClient $github;

    /** @var list<string> */
    private array $pushed = [];

    protected function setUp(): void
    {
        foreach (self::IDENTITY as $k => $v) {
            putenv($k . '=' . $v);
        }
        $this->root = sys_get_temp_dir() . '/fb-open-' . bin2hex(random_bytes(4));
        $this->repo = $this->root . '/repo';
        mkdir($this->repo . '/src', 0o777, true);
        file_put_contents($this->repo . '/src/A.php', "<?php\n");
        $this->git('init -q');
        $this->git('add -A');
        $this->git('commit -q -m init');

        $pull = new GhPull(
            'acme/svc',
            5,
            'https://github.com/acme/svc/pull/5',
            'T',
            '',
            'closed',
            true,
            'h',
            'main',
            'sha',
            '2026-01-01T00:00:00Z',
            ['automated-update'],
            'bot',
        );
        $url = 'https://github.com/acme/svc/pull/5#r7';
        $comment = new GhComment('review', 7, 'a', false, $url, 'SECRET_BODY', null, null, '');
        mkdir($this->root . '/bundles', 0o777, true);
        $this->bundle = FeedbackBundle::write($this->root . '/bundles', $pull, [$comment], '', null, ['svc']);
        $this->github = new FakeGitHubClient();
    }

    protected function tearDown(): void
    {
        foreach (array_keys(self::IDENTITY) as $k) {
            putenv($k);
        }
        $this->rm($this->root);
    }

    private function git(string $args): string
    {
        return (string) shell_exec('git -C ' . escapeshellarg($this->repo) . ' ' . $args . ' 2>&1');
    }

    private function rm(string $path): void
    {
        if (is_file($path) || is_link($path)) {
            @chmod($path, 0o666);
            @unlink($path);
            return;
        }
        foreach (glob($path . '/{,.}*', GLOB_BRACE) ?: [] as $child) {
            if (!in_array(basename($child), ['.', '..'], true)) {
                $this->rm($child);
            }
        }
        @rmdir($path);
    }

    private function writeResult(bool $changed, bool $stepLogic = false): void
    {
        @mkdir($this->root . '/out');
        file_put_contents($this->root . '/out/out.json', json_encode([
            'changed' => $changed, 'title' => 'Wrap long lines',
            'rules' => [['commentId' => 7, 'rule' => 'Wrap lines', 'files' => ['src/A.php']]],
            'ignored' => [], 'newFixerNeeded' => null, 'touchesStepLogic' => $stepLogic,
        ], JSON_THROW_ON_ERROR));
    }

    private function writeGuard(bool $ok, bool $stepLogic = false, bool $ciConfig = false): void
    {
        @mkdir($this->root . '/out');
        file_put_contents($this->root . '/out/guard.json', json_encode(
            ['ok' => $ok, 'violations' => [], 'touchesStepLogic' => $stepLogic, 'touchesCiConfig' => $ciConfig],
            JSON_THROW_ON_ERROR,
        ));
    }

    /** @param array<string, mixed> $extra */
    private function open(array $extra = [], bool $pushOk = true): CommandTester
    {
        $command = new FeedbackOpenPrCommand($this->github, $this->root);
        $command->setPusher(function (string $workDir, string $branch) use ($pushOk): bool {
            $this->pushed[] = $branch;
            return $pushOk;
        });
        $tester = new CommandTester($command);
        $tester->execute($extra + [
            '--bundle' => $this->bundle,
            '--result' => $this->root . '/out/out.json',
            '--guard' => $this->root . '/out/guard.json',
            '--base' => 'main',
            '--workdir' => $this->repo,
            '--repo' => 'keboola/app-updater',
        ]);

        return $tester;
    }

    public function testNoChangeFlagPrintsNoChange(): void
    {
        $this->writeResult(false);

        $tester = $this->open();

        self::assertSame(0, $tester->getStatusCode());
        self::assertSame('{"pr":null,"reason":"no-change"}', trim($tester->getDisplay()));
        self::assertSame([], $this->github->createdPulls);
    }

    public function testCleanTreeIsNoChange(): void
    {
        $this->writeResult(true);
        mkdir($this->repo . '/var');
        file_put_contents($this->repo . '/var/x.log', 'x');

        $tester = $this->open();

        self::assertSame(0, $tester->getStatusCode());
        self::assertSame('{"pr":null,"reason":"no-change"}', trim($tester->getDisplay()));
        self::assertSame([], $this->pushed);
    }

    public function testMissingOrFailedGuardRefuses(): void
    {
        $this->writeResult(true);
        file_put_contents($this->repo . '/src/A.php', "<?php\n\$x = 1;\n");

        $missing = $this->open();
        self::assertSame(1, $missing->getStatusCode());
        self::assertSame('{"pr":null,"reason":"guard-failed"}', trim($missing->getDisplay()));

        $this->writeGuard(false);
        $failed = $this->open();
        self::assertSame(1, $failed->getStatusCode());
        self::assertSame('{"pr":null,"reason":"guard-failed"}', trim($failed->getDisplay()));
        self::assertSame([], $this->pushed);
        self::assertSame([], $this->github->createdPulls);
    }

    public function testOpensPrAndCommitsWithoutVar(): void
    {
        $this->writeResult(true);
        $this->writeGuard(true, true);
        file_put_contents($this->repo . '/src/A.php', "<?php\n\$x = 1;\n");
        mkdir($this->repo . '/var');
        file_put_contents($this->repo . '/var/x.log', 'x');

        $tester = $this->open();

        self::assertSame(0, $tester->getStatusCode(), $tester->getDisplay());
        self::assertSame('{"pr":"https://github.com/keboola/app-updater/pull/1"}', trim($tester->getDisplay()));
        self::assertSame(['feedback/acme-svc-5'], $this->pushed);
        self::assertCount(1, $this->github->createdPulls);
        $pr = $this->github->createdPulls[0];
        self::assertSame('keboola/app-updater', $pr->repo);
        self::assertSame('feedback/acme-svc-5', $pr->headRef);
        self::assertSame('main', $pr->baseRef);
        self::assertSame('fix(feedback): Wrap long lines', $pr->title);
        self::assertStringContainsString('Touches step logic', $pr->body);
        self::assertStringNotContainsString('SECRET_BODY', $pr->body);

        self::assertSame('feedback/acme-svc-5', trim($this->git('rev-parse --abbrev-ref HEAD')));
        self::assertSame('fix(feedback): Wrap long lines', trim($this->git('log -1 --format=%s')));
        self::assertSame("src/A.php\n", $this->git('show --name-only --format= HEAD'));
    }

    public function testBranchSuffixIsAppended(): void
    {
        $this->writeResult(true);
        $this->writeGuard(true);
        file_put_contents($this->repo . '/src/A.php', "<?php\n\$x = 1;\n");

        $tester = $this->open(['--branch-suffix' => '123-1']);

        self::assertSame(0, $tester->getStatusCode(), $tester->getDisplay());
        self::assertSame(['feedback/acme-svc-5-123-1'], $this->pushed);
        self::assertSame('feedback/acme-svc-5-123-1', $this->github->createdPulls[0]->headRef);
    }

    public function testInvalidBranchSuffixIsRefused(): void
    {
        $this->writeResult(true);
        $this->writeGuard(true);
        file_put_contents($this->repo . '/src/A.php', "<?php\n\$x = 1;\n");

        $tester = $this->open(['--branch-suffix' => 'x y/..']);

        self::assertSame(1, $tester->getStatusCode());
        self::assertSame([], $this->pushed);
        self::assertSame([], $this->github->createdPulls);
    }

    public function testPushFailure(): void
    {
        $this->writeResult(true);
        $this->writeGuard(true);
        file_put_contents($this->repo . '/src/A.php', "<?php\n\$x = 1;\n");

        $tester = $this->open([], false);

        self::assertSame(1, $tester->getStatusCode());
        self::assertSame('{"pr":null,"reason":"push-failed"}', trim($tester->getDisplay()));
        self::assertSame([], $this->github->createdPulls);
    }

    public function testCreatePullFailureReportsClassAndMessageOnly(): void
    {
        $this->writeResult(true);
        $this->writeGuard(true);
        file_put_contents($this->repo . '/src/A.php', "<?php\n\$x = 1;\n");
        $this->github->failOn = ['createPull'];

        $tester = $this->open();

        self::assertSame(1, $tester->getStatusCode());
        self::assertStringContainsString('"reason":"create-failed"', $tester->getDisplay());
    }

    public function testDryRunWritesBodyAndDoesNothingElse(): void
    {
        $this->writeResult(true);
        $this->writeGuard(true);
        file_put_contents($this->repo . '/src/A.php', "<?php\n\$x = 1;\n");

        $tester = $this->open(['--dry-run' => true]);

        self::assertSame(0, $tester->getStatusCode());
        self::assertSame('{"pr":null,"reason":"dry-run"}', trim($tester->getDisplay()));
        self::assertFileExists($this->root . '/out/pr-body.md');
        self::assertSame([], $this->pushed);
        self::assertSame('', trim($this->git('log --format=%s HEAD..HEAD')));
        self::assertSame('init', trim($this->git('log -1 --format=%s')));
    }

    public function testCiConfigFlagFromGuardReachesBody(): void
    {
        $this->writeResult(true);
        $this->writeGuard(true, false, true);
        file_put_contents($this->repo . '/src/A.php', "<?php\n\$x = 1;\n");

        $this->open(['--dry-run' => true]);

        $body = (string) file_get_contents($this->root . '/out/pr-body.md');
        self::assertStringContainsString('Touches CI/quality-gate config', $body);
    }

    public function testLabelOnly(): void
    {
        $tester = $this->open(['--label-only' => true]);

        self::assertSame(0, $tester->getStatusCode());
        self::assertSame('{"labelled":true}', trim($tester->getDisplay()));
        self::assertSame(
            [['repo' => 'acme/svc', 'label' => 'feedback-processed', 'color' => 'c5def5']],
            $this->github->ensuredLabels,
        );
        self::assertSame(
            [['repo' => 'acme/svc', 'number' => 5, 'labels' => ['feedback-processed']]],
            $this->github->addedLabels,
        );
    }

    public function testLabelOnlyFailure(): void
    {
        $this->github->failOn = ['addLabels'];

        $tester = $this->open(['--label-only' => true]);

        self::assertSame(1, $tester->getStatusCode());
        self::assertStringContainsString('{"labelled":false}', $tester->getDisplay());
        self::assertStringContainsString('GitHubException: ', $tester->getDisplay());
    }
}
