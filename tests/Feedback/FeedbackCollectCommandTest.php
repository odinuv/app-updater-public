<?php

declare(strict_types=1);

namespace App\Tests\Feedback;

use App\Command\FeedbackCollectCommand;
use App\GitHub\GhComment;
use App\GitHub\GhPull;
use App\Orchestration\PrMetadata;
use App\Tests\GitHub\FakeGitHubClient;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

final class FeedbackCollectCommandTest extends TestCase
{
    private string $out;

    protected function setUp(): void
    {
        $this->out = sys_get_temp_dir() . '/fb-cmd-' . bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        foreach (glob($this->out . '/*/*') ?: [] as $f) {
            unlink($f);
        }
        foreach (glob($this->out . '/*') ?: [] as $d) {
            rmdir($d);
        }
        if (is_dir($this->out)) {
            rmdir($this->out);
        }
    }

    /** @param list<string> $labels */
    private static function pull(int $n, string $state, string $body = '', array $labels = ['automated-update']): GhPull
    {
        return new GhPull(
            'keboola/platform-libraries',
            $n,
            'https://github.com/keboola/platform-libraries/pull/' . $n,
            'T',
            $body,
            $state,
            false,
            'h',
            'main',
            'headsha',
            '2026-01-01T00:00:00Z',
            $labels,
            'pat',
        );
    }

    private static function human(): GhComment
    {
        return new GhComment('issue', 5, 'alice', false, 'https://c/5', 'SECRETBODY', null, null, null);
    }

    /**
     * @param array<string, string> $input
     * @return array<mixed>
     */
    private function collect(FakeGitHubClient $github, array $input): array
    {
        $tester = new CommandTester(new FeedbackCollectCommand($github, '/unused'));
        $tester->execute($input + ['--out' => $this->out, '--org' => 'keboola'], ['capture_stderr_separately' => true]);

        self::assertStringNotContainsString('SECRETBODY', $tester->getErrorOutput());
        $stdout = trim($tester->getDisplay());
        self::assertStringNotContainsString("\n", $stdout);
        $decoded = json_decode($stdout, true);
        self::assertIsArray($decoded);

        return $decoded;
    }

    public function testProcessesLabelsAndSkips(): void
    {
        $meta = new PrMetadata('s', 'https://run', 'platform-libraries-k8s-client', 'libs/k8s-client', 'success');
        $github = new FakeGitHubClient();
        $github->pulls = [
            self::pull(1, 'open', $meta->toComment()),
            self::pull(2, 'closed'),
            self::pull(3, 'open'),
            self::pull(4, 'open', '', ['automated-update', 'feedback-processed']),
        ];
        $github->comments = [
            'keboola/platform-libraries#1' => [self::human()],
            'keboola/platform-libraries#2' => [],
            'keboola/platform-libraries#3' => [],
        ];
        $github->diffs['keboola/platform-libraries#1'] = "+++ b/libs/k8s-client/src/ClientFacade.php\n";
        $github->files['keboola/platform-libraries@headsha:libs/k8s-client/composer.json']
            = '{"autoload":{"psr-4":{"Keboola\\\\K8sClient\\\\":"src/"}}}';

        $result = $this->collect($github, []);

        self::assertSame(
            ['bundles' => ['keboola-platform-libraries-1'], 'labelledOnly' => 1, 'skipped' => 1, 'deferred' => 0],
            $result,
        );
        self::assertSame(2, $github->addedLabels[0]['number']);
        self::assertSame('c5def5', $github->ensuredLabels[0]['color']);
        $termsFile = $this->out . '/keboola-platform-libraries-1/forbidden-terms.json';
        $terms = json_decode((string) file_get_contents($termsFile), true);
        self::assertIsArray($terms);
        self::assertContains('ClientFacade', $terms);
        self::assertContains('K8sClient', $terms);
    }

    public function testMaxBundlesDefersTheRestButStillLabels(): void
    {
        $github = new FakeGitHubClient();
        $github->pulls = [self::pull(1, 'open'), self::pull(2, 'closed'), self::pull(3, 'open'), self::pull(4, 'open')];
        $github->comments = [
            'keboola/platform-libraries#1' => [self::human()],
            'keboola/platform-libraries#2' => [],
            'keboola/platform-libraries#3' => [self::human()],
            'keboola/platform-libraries#4' => [self::human()],
        ];
        foreach ([1, 3, 4] as $n) {
            $github->diffs['keboola/platform-libraries#' . $n] = '';
        }
        $github->files['keboola/platform-libraries@headsha:composer.json'] = '{}';

        // #2 is label-only, so it does not count towards the cap.
        $result = $this->collect($github, ['--max-bundles' => '2']);

        self::assertSame(
            [
                'bundles' => ['keboola-platform-libraries-1', 'keboola-platform-libraries-3'],
                'labelledOnly' => 1,
                'skipped' => 0,
                'deferred' => 1,
            ],
            $result,
        );
        self::assertSame([2], array_column($github->addedLabels, 'number'));
        self::assertDirectoryDoesNotExist($this->out . '/keboola-platform-libraries-4');
    }

    public function testMaxBundlesDefaultsToFive(): void
    {
        $github = new FakeGitHubClient();
        $github->pulls = array_map(static fn (int $n): GhPull => self::pull($n, 'open'), range(1, 7));
        foreach (range(1, 7) as $n) {
            $github->comments['keboola/platform-libraries#' . $n] = [self::human()];
            $github->diffs['keboola/platform-libraries#' . $n] = '';
        }
        $github->files['keboola/platform-libraries@headsha:composer.json'] = '{}';

        $result = $this->collect($github, []);

        self::assertIsArray($result['bundles']);
        self::assertCount(5, $result['bundles']);
        self::assertSame(2, $result['deferred']);
    }

    public function testInvalidMaxBundlesFails(): void
    {
        $tester = new CommandTester(new FeedbackCollectCommand(new FakeGitHubClient(), '/unused'));

        $code = $tester->execute(['--out' => $this->out, '--max-bundles' => '0']);

        self::assertSame(1, $code);
    }

    public function testPrOptionIgnoresLabelButStillSkips(): void
    {
        $github = new FakeGitHubClient();
        $github->pulls = [self::pull(3, 'open', '', [])];
        $github->comments['keboola/platform-libraries#3'] = [];

        $result = $this->collect($github, ['--pr' => 'https://github.com/keboola/platform-libraries/pull/3']);

        self::assertSame(['bundles' => [], 'labelledOnly' => 0, 'skipped' => 1, 'deferred' => 0], $result);
    }

    public function testPrOptionProcessesUnlabelledPrWithoutMetadata(): void
    {
        $github = new FakeGitHubClient();
        $github->pulls = [self::pull(3, 'open', 'no block', [])];
        $github->comments['keboola/platform-libraries#3'] = [self::human()];
        $github->diffs['keboola/platform-libraries#3'] = '';
        $github->files['keboola/platform-libraries@headsha:composer.json'] = '{}';

        $result = $this->collect($github, ['--pr' => 'https://github.com/keboola/platform-libraries/pull/3']);

        self::assertSame(['keboola-platform-libraries-3'], $result['bundles']);
    }
}
