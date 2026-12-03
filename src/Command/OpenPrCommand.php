<?php

declare(strict_types=1);

namespace App\Command;

use App\Agent\PrDescriptionAgent;
use App\GitHub\GitHubException;
use App\Log\TokenTracker;
use App\Orchestration\PrBodyBuilder;
use App\Orchestration\PrMetadata;
use App\Orchestration\PrPublisher;
use App\Orchestration\PrSummaryInput;
use App\Orchestration\PushFailedException;
use App\Orchestration\RunArtifacts;
use App\Orchestration\RunHistory;
use App\Orchestration\RunOutcome;
use App\Support\ShellRunner;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Throwable;

/**
 * Turns a finished `app:upgrade` run into a labelled, possibly draft PR and records it in the run
 * history. Stdout is only `{"outcome", "prUrl"}` (public repo).
 */
#[AsCommand(name: 'app:open-pr', description: 'Open a labelled, optionally draft PR from a finished upgrade run')]
final class OpenPrCommand extends Command
{
    private const array REQUIRED = [
        'log-dir', 'checkout', 'repo', 'slug', 'unit-path', 'base-branch', 'branch', 'run-url', 'updater-sha',
    ];

    public function __construct(
        private readonly PrPublisher $publisher,
        private readonly PrDescriptionAgent $agent,
        private readonly ShellRunner $shell,
        private readonly TokenTracker $tokenTracker,
        #[Autowire('%kernel.project_dir%')] private readonly string $projectDir,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        foreach (self::REQUIRED as $name) {
            $this->addOption($name, null, InputOption::VALUE_REQUIRED, $name);
        }
        $this
            ->addOption('parent-pr', null, InputOption::VALUE_REQUIRED, 'Number of the PR this one is stacked on')
            ->addOption(
                'history',
                null,
                InputOption::VALUE_REQUIRED,
                'Path of the run-history JSON',
                $this->projectDir . '/var/run-history.json',
            )
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Write pr-body.md instead of pushing / opening');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $err = $output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output;

        $opt = [];
        foreach (self::REQUIRED as $name) {
            $opt[$name] = $this->stringOption($input, $name);
            // An empty --unit-path is the repo root of a single-app repo; only its absence is an error.
            $missing = $name === 'unit-path' ? $input->getOption($name) === null : $opt[$name] === '';
            if ($missing) {
                $err->writeln(sprintf('--%s is required.', $name));
                return Command::FAILURE;
            }
        }
        $parentRaw   = $this->stringOption($input, 'parent-pr');
        $parentPr    = ctype_digit($parentRaw) && (int) $parentRaw > 0 ? (int) $parentRaw : null;
        $dryRun      = (bool) $input->getOption('dry-run');
        $historyPath = $this->stringOption($input, 'history');

        $artifacts = RunArtifacts::load($opt['log-dir']);
        $commits   = $this->commitCount($opt['checkout'], $opt['base-branch']);
        $outcome   = RunOutcome::decide($artifacts->runJson(), $artifacts->stateExists(), $commits);

        $prUrl = null;
        $cost  = $artifacts->costUsd();

        if ($outcome->openPr) {
            try {
                $summary = $this->agent->summarize(new PrSummaryInput(
                    $opt['slug'],
                    $artifacts->steps(),
                    $artifacts->versionChangesByStep(),
                    $this->commitSubjects($opt['checkout'], $opt['base-branch']),
                    $artifacts->composerOutdated(),
                    $artifacts->failedStep(),
                    $artifacts->failedNote(),
                    $artifacts->lockAnomalies(),
                    $artifacts->runtimeBugs(),
                ));
                $cost += $this->tokenTracker->getEstimatedCostUsd();

                $body = PrBodyBuilder::build(
                    $summary,
                    $outcome,
                    $artifacts->failedStep(),
                    $artifacts->failedNote(),
                    $parentPr,
                    $artifacts->steps(),
                    $cost,
                    $artifacts->durationS(),
                    $opt['run-url'],
                    new PrMetadata(
                        $opt['updater-sha'],
                        $opt['run-url'],
                        $opt['slug'],
                        $opt['unit-path'],
                        $outcome->outcome,
                    ),
                    $artifacts->lockAnomalies(),
                    $artifacts->runtimeBugs(),
                );
                $title = PrBodyBuilder::title($opt['slug'], date('Y-m-d'), $outcome->draft);

                if ($dryRun) {
                    file_put_contents($opt['log-dir'] . '/pr-body.md', $body);
                } else {
                    $published = $this->publisher->publish(
                        $opt['repo'],
                        $opt['branch'],
                        $opt['base-branch'],
                        $title,
                        $body,
                        $outcome->draft,
                        fn (): bool => $this->shell->run(
                            $opt['checkout'],
                            sprintf('git push origin %s', escapeshellarg('HEAD:refs/heads/' . $opt['branch'])),
                        )->successful(),
                    );
                    $prUrl = $published['url'];
                    if (!$published['labelled']) {
                        $err->writeln('Warning: the PR was opened but could not be labelled.');
                    }
                }
            } catch (Throwable $e) {
                // Other messages may carry target data.
                $safe = $e instanceof GitHubException || $e instanceof PushFailedException;
                $err->writeln('Opening the PR failed: ' . get_class($e) . ($safe ? ': ' . $e->getMessage() : ''));
                $outcome = new RunOutcome(RunOutcome::PUSH_FAILED, false, false);
            }
        }

        try {
            $history = RunHistory::load($historyPath);
            $history->recordOutcome(
                $opt['slug'],
                $outcome->outcome,
                $prUrl,
                $cost,
                (int) round($artifacts->durationS() ?? 0),
            );
            $history->save($historyPath);
        } catch (Throwable $e) {
            $err->writeln('Warning: could not record run history (' . get_class($e) . ').');
        }

        $output->writeln(json_encode(
            ['outcome' => $outcome->outcome, 'prUrl' => $prUrl],
            JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
        ));

        return $outcome->outcome === RunOutcome::PUSH_FAILED ? Command::FAILURE : Command::SUCCESS;
    }

    private function commitCount(string $checkout, string $base): int
    {
        $result = $this->shell->run($checkout, 'git rev-list --count ' . escapeshellarg('origin/' . $base . '..HEAD'));
        if (!$result->successful()) {
            $result = $this->shell->run($checkout, 'git rev-list --count ' . escapeshellarg($base . '..HEAD'));
        }
        $out = trim($result->output);

        return $result->successful() && ctype_digit($out) ? (int) $out : 0;
    }

    /** @return list<string> */
    private function commitSubjects(string $checkout, string $base): array
    {
        $result = $this->shell->run($checkout, 'git log --format=%s ' . escapeshellarg('origin/' . $base . '..HEAD'));
        if (!$result->successful()) {
            $result = $this->shell->run($checkout, 'git log --format=%s ' . escapeshellarg($base . '..HEAD'));
        }
        if (!$result->successful()) {
            return [];
        }

        return array_values(array_filter(
            array_map('trim', explode("\n", $result->output)),
            static fn (string $line): bool => $line !== '',
        ));
    }

    private function stringOption(InputInterface $input, string $name): string
    {
        $value = $input->getOption($name);
        return is_scalar($value) ? (string) $value : '';
    }
}
