<?php

declare(strict_types=1);

namespace App\Command;

use App\Feedback\CollectDecision;
use App\Feedback\FeedbackBundle;
use App\Feedback\FeedbackCollector;
use App\Feedback\ForbiddenTerms;
use App\GitHub\GhPull;
use App\GitHub\GitHubClient;
use App\GitHub\GitHubException;
use App\Orchestration\PrMetadata;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Writes a feedback bundle per reviewed `automated-update` PR, at most `--max-bundles` (one agent
 * session each). The repository is public, so output never holds comment bodies or diffs.
 */
#[AsCommand(name: 'app:feedback-collect', description: 'Collect reviewed automated-update PRs into feedback bundles')]
final class FeedbackCollectCommand extends Command
{
    private const string PR_URL = '#^https://github\.com/([A-Za-z0-9._-]+)/([A-Za-z0-9._-]+)/pull/(\d+)/?$#';
    private const string DONE_COLOR = 'c5def5';
    private const int DEFAULT_MAX_BUNDLES = 5;

    public function __construct(
        private readonly GitHubClient $github,
        #[Autowire('%kernel.project_dir%')] private readonly string $projectDir,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $envOrg = getenv('TARGET_ORG');
        $this
            ->addOption(
                'org',
                null,
                InputOption::VALUE_REQUIRED,
                'GitHub organisation',
                is_string($envOrg) && $envOrg !== '' ? $envOrg : 'keboola',
            )
            ->addOption('pr', null, InputOption::VALUE_REQUIRED, 'Only this PR URL (label filter ignored)')
            ->addOption(
                'out',
                null,
                InputOption::VALUE_REQUIRED,
                'Directory the bundles are written under',
                $this->projectDir . '/var/feedback',
            )
            ->addOption(
                'max-bundles',
                null,
                InputOption::VALUE_REQUIRED,
                'Most PRs to bundle (one session each) in this run',
                (string) self::DEFAULT_MAX_BUNDLES,
            );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $err = $output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output;
        $out = $this->stringOption($input, 'out');
        $prUrl = $this->stringOption($input, 'pr');
        $maxBundles = $this->stringOption($input, 'max-bundles');
        if (preg_match('/^[1-9]\d*$/', $maxBundles) !== 1) {
            $err->writeln('--max-bundles must be a positive integer.');
            return Command::FAILURE;
        }
        $maxBundles = (int) $maxBundles;

        try {
            if ($prUrl !== '') {
                if (preg_match(self::PR_URL, $prUrl, $m) !== 1) {
                    $err->writeln('--pr must look like https://github.com/<owner>/<repo>/pull/<number>.');
                    return Command::FAILURE;
                }
                $pulls = [$this->github->getPull($m[1] . '/' . $m[2], (int) $m[3])];
            } else {
                $pulls = $this->github->searchPulls(sprintf(
                    'org:%s is:pr label:%s -label:%s',
                    $this->stringOption($input, 'org'),
                    FeedbackCollector::INPUT_LABEL,
                    FeedbackCollector::DONE_LABEL,
                ));
            }
        } catch (GitHubException $e) {
            $err->writeln('Looking up the pull requests failed: ' . $e->getMessage());
            return Command::FAILURE;
        }

        $bundles = [];
        $labelledOnly = 0;
        $skipped = 0;
        $deferred = 0;
        $failed = false;

        foreach ($pulls as $pull) {
            try {
                $comments = $this->github->listPullComments($pull->repo, $pull->number);
                $decision = FeedbackCollector::decide($pull, $comments);

                if ($decision->action === CollectDecision::LABEL_ONLY) {
                    $this->github->ensureLabel($pull->repo, FeedbackCollector::DONE_LABEL, self::DONE_COLOR);
                    $this->github->addLabels($pull->repo, $pull->number, [FeedbackCollector::DONE_LABEL]);
                    ++$labelledOnly;
                } elseif ($decision->action === CollectDecision::PROCESS && count($bundles) >= $maxBundles) {
                    ++$deferred;
                } elseif ($decision->action === CollectDecision::PROCESS) {
                    $this->writeBundle($out, $pull, $decision);
                    $bundles[] = FeedbackBundle::id($pull);
                } else {
                    ++$skipped;
                }
            } catch (GitHubException $e) {
                $err->writeln(sprintf('Skipping %s#%d: %s', $pull->repo, $pull->number, $e->getMessage()));
                ++$skipped;
                $failed = true;
            }
        }

        $output->writeln(json_encode(
            ['bundles' => $bundles, 'labelledOnly' => $labelledOnly, 'skipped' => $skipped, 'deferred' => $deferred],
            JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
        ));

        // A failed PR stays unlabelled, so the next run retries it.
        return $failed && $bundles === [] && $labelledOnly === 0 ? Command::FAILURE : Command::SUCCESS;
    }

    private function writeBundle(string $out, GhPull $pull, CollectDecision $decision): void
    {
        $diff = $this->github->getPullDiff($pull->repo, $pull->number);
        $meta = PrMetadata::parse($pull->body);

        $unitPath = $meta === null ? '' : trim($meta->unitPath, '/');
        $composerPath = $unitPath === '' || $unitPath === '.' ? 'composer.json' : $unitPath . '/composer.json';
        $composerJson = $this->github->getFileContents($pull->repo, $composerPath, $pull->headSha);

        $terms = ForbiddenTerms::build(
            explode('/', $pull->repo, 2)[1] ?? $pull->repo,
            $meta === null ? '' : $meta->slug,
            $unitPath,
            $composerJson === null ? [] : ForbiddenTerms::namespacesFromComposerJson($composerJson),
            FeedbackCollector::changedFiles($diff),
        );

        FeedbackBundle::write($out, $pull, $decision->humanComments, $diff, $meta, $terms);
    }

    private function stringOption(InputInterface $input, string $name): string
    {
        $value = $input->getOption($name);
        return is_scalar($value) ? (string) $value : '';
    }
}
