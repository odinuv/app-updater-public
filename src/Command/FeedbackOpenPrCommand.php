<?php

declare(strict_types=1);

namespace App\Command;

use App\Feedback\FeedbackBundle;
use App\Feedback\FeedbackCollector;
use App\Feedback\FeedbackPrBodyBuilder;
use App\Feedback\SafeGit;
use App\Feedback\SessionResult;
use App\GitHub\GitHubClient;
use App\GitHub\GitHubException;
use Closure;
use RuntimeException;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Commits, pushes and opens a PR for a feedback change, refusing unless `guard.json` says `ok`;
 * `--label-only` just marks the source PR processed. Output stays body-free (public repo).
 */
#[AsCommand(
    name: 'app:feedback-open-pr',
    description: 'Open the app-updater PR for a feedback session, or mark the source PR as processed',
)]
final class FeedbackOpenPrCommand extends Command
{
    private const string DONE_COLOR = 'c5def5';

    /** @var Closure(string, string): bool|null */
    private ?Closure $pusher = null;

    public function __construct(
        private readonly GitHubClient $github,
        #[Autowire('%kernel.project_dir%')] private readonly string $projectDir,
    ) {
        parent::__construct();
    }

    /**
     * Test seam for `git push`.
     *
     * @param Closure(string, string): bool $pusher
     */
    public function setPusher(Closure $pusher): void
    {
        $this->pusher = $pusher;
    }

    protected function configure(): void
    {
        $this
            ->addOption('bundle', null, InputOption::VALUE_REQUIRED, 'Feedback bundle directory')
            ->addOption(
                'result',
                null,
                InputOption::VALUE_REQUIRED,
                'Session result JSON',
                $this->projectDir . '/var/feedback/out.json',
            )
            ->addOption('guard', null, InputOption::VALUE_REQUIRED, 'guard.json written by app:feedback-check')
            ->addOption('base', null, InputOption::VALUE_REQUIRED, 'Base branch of the PR', 'main')
            ->addOption('workdir', null, InputOption::VALUE_REQUIRED, 'Git root holding the change', $this->projectDir)
            ->addOption('repo', null, InputOption::VALUE_REQUIRED, 'app-updater owner/name, default GITHUB_REPOSITORY')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Write pr-body.md instead of pushing')
            ->addOption('label-only', null, InputOption::VALUE_NONE, 'Only label the source PR feedback-processed')
            ->addOption(
                'branch-suffix',
                null,
                InputOption::VALUE_REQUIRED,
                'Appended to the branch name (e.g. the run id), so re-processing never reuses a pushed branch',
            );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $err = $output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output;

        $bundleDir = rtrim($this->stringOption($input, 'bundle'), '/\\');
        if ($bundleDir === '') {
            $err->writeln('--bundle is required.');
            return Command::FAILURE;
        }
        try {
            $bundle = FeedbackBundle::read($bundleDir);
        } catch (RuntimeException $e) {
            $err->writeln($e->getMessage());
            return Command::FAILURE;
        }

        if ($input->getOption('label-only') === true) {
            return $this->labelOnly($bundle, $output, $err);
        }

        $resultPath = $this->stringOption($input, 'result');
        $workDir = $this->stringOption($input, 'workdir');
        $result = SessionResult::load($resultPath);

        $status = $result->changed
            ? SafeGit::run($workDir, ['status', '--porcelain', '-uall', '--', '.', ':!var'])
            : '';
        if ($status === null) {
            $err->writeln('Could not read the working-tree status with git.');
            return Command::FAILURE;
        }
        if (!$result->changed || trim($status) === '') {
            return $this->print($output, ['pr' => null, 'reason' => 'no-change'], Command::SUCCESS);
        }

        $guard = $this->readGuard($this->stringOption($input, 'guard'));
        if ($guard === null) {
            return $this->print($output, ['pr' => null, 'reason' => 'guard-failed'], Command::FAILURE);
        }

        $title = FeedbackPrBodyBuilder::title($result);
        $body = FeedbackPrBodyBuilder::build(
            $bundle,
            $result,
            $guard['touchesStepLogic'] || $result->touchesStepLogic,
            $guard['touchesCiConfig'],
        );

        if ($input->getOption('dry-run') === true) {
            file_put_contents(dirname($resultPath) . '/pr-body.md', $body);
            return $this->print($output, ['pr' => null, 'reason' => 'dry-run'], Command::SUCCESS);
        }

        $repo = $this->stringOption($input, 'repo');
        if ($repo === '') {
            $repo = (string) getenv('GITHUB_REPOSITORY');
        }
        $id = basename($bundleDir);
        $suffix = $this->stringOption($input, 'branch-suffix');
        if ($repo === '' || preg_match('/^[A-Za-z0-9._-]+$/', $id) !== 1
            || ($suffix !== '' && preg_match('/^[A-Za-z0-9._-]+$/', $suffix) !== 1)
        ) {
            $err->writeln('A valid --repo (or GITHUB_REPOSITORY), bundle id and --branch-suffix are required.');
            return Command::FAILURE;
        }
        $branch = 'feedback/' . $id . ($suffix !== '' ? '-' . $suffix : '');

        if (SafeGit::run($workDir, ['checkout', '-b', $branch]) === null
            || SafeGit::run($workDir, ['add', '-A', '--', '.', ':!var']) === null
            || SafeGit::run($workDir, ['commit', '-q', '-m', $title]) === null
        ) {
            return $this->print($output, ['pr' => null, 'reason' => 'commit-failed'], Command::FAILURE);
        }

        $pushed = $this->pusher !== null
            ? ($this->pusher)($workDir, $branch)
            : SafeGit::run($workDir, ['push', 'origin', 'HEAD:refs/heads/' . $branch]) !== null;
        if (!$pushed) {
            return $this->print($output, ['pr' => null, 'reason' => 'push-failed'], Command::FAILURE);
        }

        try {
            $base = $this->stringOption($input, 'base');
            $pull = $this->github->createPull($repo, $branch, $base, $title, $body, false);
        } catch (GitHubException $e) {
            $err->writeln($e::class . ': ' . $e->getMessage());
            return $this->print($output, ['pr' => null, 'reason' => 'create-failed'], Command::FAILURE);
        }

        return $this->print($output, ['pr' => $pull->htmlUrl], Command::SUCCESS);
    }

    private function labelOnly(FeedbackBundle $bundle, OutputInterface $output, OutputInterface $err): int
    {
        try {
            $this->github->ensureLabel($bundle->repo(), FeedbackCollector::DONE_LABEL, self::DONE_COLOR);
            $this->github->addLabels($bundle->repo(), $bundle->number(), [FeedbackCollector::DONE_LABEL]);
        } catch (GitHubException $e) {
            $err->writeln($e::class . ': ' . $e->getMessage());
            return $this->print($output, ['labelled' => false], Command::FAILURE);
        }

        return $this->print($output, ['labelled' => true], Command::SUCCESS);
    }

    /** @return array{touchesStepLogic: bool, touchesCiConfig: bool}|null null unless guard.json exists and says ok */
    private function readGuard(string $path): ?array
    {
        $raw = $path !== '' && is_file($path) ? file_get_contents($path) : false;
        $data = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($data) || ($data['ok'] ?? null) !== true) {
            return null;
        }

        return [
            'touchesStepLogic' => ($data['touchesStepLogic'] ?? false) === true,
            'touchesCiConfig' => ($data['touchesCiConfig'] ?? false) === true,
        ];
    }

    /** @param array<string, mixed> $payload */
    private function print(OutputInterface $output, array $payload, int $code): int
    {
        $output->writeln(json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

        return $code;
    }

    private function stringOption(InputInterface $input, string $name): string
    {
        $value = $input->getOption($name);
        return is_scalar($value) ? (string) $value : '';
    }
}
