<?php

declare(strict_types=1);

namespace App\Pipeline;

use App\Agent\CommitAgent;
use App\Log\CheckpointWriter;
use App\Log\StepFileHandler;
use App\Step\PhpstanRegressionFixStep;
use App\Step\StepContext;
use App\Step\StepInterface;
use App\Step\StepResult;
use App\Step\StepStatus;
use App\Support\ComposerJson;
use App\Support\ShellRunner;
use App\Support\StaleBaselinePruner;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Executes the ordered step registry: skip policy (--from / --only / parent-block
 * gate), per-step log files, commit-on-success, checkpoint records, and the summary
 * rows. Returns a PipelineResult instead of exiting so the command can render
 * summaries and tear down the docker runtime in a finally block.
 */
final readonly class PipelineRunner
{
    public function __construct(
        private CommitAgent $commitAgent,
        private StepFileHandler $stepFileHandler,
        private CheckpointWriter $checkpointWriter,
        private ShellRunner $shell,
        private StaleBaselinePruner $baselinePruner,
        #[Autowire(service: 'monolog.logger.agent')] private LoggerInterface $logger,
        #[Autowire('%kernel.project_dir%')] private string $projectDir,
    ) {
    }

    /**
     * @param array<string, array{StepInterface, StepContext}> $registry
     * @param list<string> $onlySteps
     */
    public function run(array $registry, string $from, array $onlySteps, SymfonyStyle $io): PipelineResult
    {
        /** @var array<string, array{status: string, duration: float, note: string}> $summary */
        $summary = [];

        $fromReached = $from === '';

        /** @var list<string> $skippedBlocks Parent names whose check block we're shorting out. */
        $skippedBlocks = [];
        $preFixHash = null;

        foreach ($registry as $stepName => [$step, $ctx]) {
            if (!$fromReached) {
                if ($stepName === $from) {
                    $fromReached = true;
                } else {
                    $summary[$stepName] = ['status' => 'skipped-from', 'duration' => 0.0, 'note' => ''];
                    continue;
                }
            }

            if ($onlySteps !== [] && !in_array($stepName, $onlySteps, true)) {
                $summary[$stepName] = ['status' => 'skipped', 'duration' => 0.0, 'note' => ''];
                continue;
            }

            // Short-circuit a check block whose parent made no changes — its children would
            // spend time iterating an empty baseline. They are still logged as
            // nothing-to-do so the summary keeps its structure. An explicit --only overrides.
            $parent = StepRegistry::checkBlockParentOf($stepName);
            if ($onlySteps === [] && $parent !== null && in_array($parent, $skippedBlocks, true)) {
                $summary[$stepName] = [
                    'status'   => 'nothing-to-do',
                    'duration' => 0.0,
                    'note'     => sprintf('parent "%s" made no changes', $parent),
                ];
                $io->writeln(sprintf(
                    '  [%s] <info>· nothing to do</info> (parent "%s" made no changes)',
                    $stepName,
                    $parent,
                ));
                continue;
            }

            // The paired phpstan-regression-fix step gets this via StepContext, for exact
            // checkout restores. After the skip checks, so only running steps snapshot.
            if (str_ends_with($stepName, 'phpstan-tests-fix')) {
                $head = $this->gitHead($ctx->workDir);
                $preFixHash = $head !== '' ? $head : null;
            }
            if ($step instanceof PhpstanRegressionFixStep) {
                $ctx = $ctx->withPreFixHash($preFixHash);
                $preFixHash = null;
            }

            $this->stepFileHandler->openStep($stepName);
            $io->writeln(sprintf('  [%s] starting...', $stepName));

            /** @var StepInterface $step */
            /** @var StepContext $ctx */
            $commitBefore = $this->gitHead($ctx->workDir);
            $this->baselinePruner->drainPrunedFiles();
            $stepStart    = microtime(true);
            $result       = $step->run($ctx);
            $stepDuration = microtime(true) - $stepStart;
            $result       = $this->withPrunedBaseline($result);

            $this->logger->info(sprintf('[%s] result', $stepName), ['message' => $result->message]);

            if ($result->status === StepStatus::BuildFailed) {
                $summary[$stepName] = ['status' => 'FAILED', 'duration' => $stepDuration, 'note' => $result->message];
                $this->recordCheckpoint($stepName, $result, $commitBefore, $ctx->workDir, $stepDuration);
                $this->stepFileHandler->closeStep();
                $io->writeln(sprintf('  [%s] <error>✘ FAILED</error> (%ds)', $stepName, (int) round($stepDuration)));
                return new PipelineResult($summary, failed: true, failedStep: $stepName);
            }

            if ($result->status === StepStatus::Success) {
                $this->commitStep($stepName, $ctx->workDir, $result);
                $summary[$stepName] = [
                    'status'   => $result->changedFiles === [] ? 'passed' : 'success',
                    'duration' => $stepDuration,
                    'note'     => '',
                ];
            } elseif ($result->status === StepStatus::NothingToDo) {
                $summary[$stepName] = ['status' => 'nothing-to-do', 'duration' => $stepDuration, 'note' => ''];
            } else { // PrerequisiteFailed
                $summary[$stepName] = [
                    'status' => 'prerequisite-failed',
                    'duration' => $stepDuration,
                    'note' => $result->message,
                ];
            }

            // The commit model assumes a step leaves the tree clean unless it committed, so a
            // no-op that leaves edits behind would silently donate them to the next commit.
            if ($result->status !== StepStatus::Success) {
                $dirty = $this->shell->getChangedFiles($ctx->workDir);
                if ($dirty !== []) {
                    $this->logger->warning(sprintf(
                        '[%s] returned %s but left the working tree dirty — '
                        . 'these files will be swept into the next step\'s commit',
                        $stepName,
                        $result->status->name,
                    ), ['files' => $dirty]);
                }
            }

            // The BuildFailed arm records its own checkpoint before returning.
            $this->recordCheckpoint($stepName, $result, $commitBefore, $ctx->workDir, $stepDuration);

            // Mark a no-change check-block parent so its children short-circuit above. Not
            // gated on Success-with-no-changes: some "passed" outcomes still leave staged work
            // the children should validate.
            if (in_array($stepName, StepRegistry::CHECK_BLOCK_PARENTS, true)
                && ($result->status === StepStatus::NothingToDo
                    || $result->status === StepStatus::PrerequisiteFailed)
            ) {
                $skippedBlocks[] = $stepName;
                $this->logger->info(sprintf(
                    '[%s] returned %s — skipping %s-* check block',
                    $stepName,
                    $result->status->name,
                    $stepName,
                ));
            }

            $this->stepFileHandler->closeStep();

            $statusLabel = match ($result->status) {
                StepStatus::Success        => $result->changedFiles === []
                    ? '<info>✔ passed</info>'
                    : '<info>✔ success</info>',
                StepStatus::NothingToDo      => '<info>✔ nothing to do</info>',
                StepStatus::PrerequisiteFailed => '⚠ skipped',
            };
            $io->writeln(sprintf(
                '  [%s] %s (%ds)',
                $stepName,
                $statusLabel,
                (int) round($stepDuration),
            ));
        }

        return new PipelineResult($summary, failed: false);
    }

    /** Baseline entries the step's build pruned belong in the step's own commit, not the next one. */
    private function withPrunedBaseline(StepResult $result): StepResult
    {
        $pruned = $this->baselinePruner->drainPrunedFiles();
        if ($pruned === [] || $result->status !== StepStatus::Success) {
            return $result;
        }

        return StepResult::success(
            $result->message,
            array_values(array_unique([...$result->changedFiles, ...$pruned])),
        );
    }

    private function commitStep(string $stepName, string $workDir, StepResult $result): void
    {
        if ($result->changedFiles === []) {
            return;
        }
        $this->logger->info(sprintf('[%s] Changes made — creating commit', $stepName));
        $commitResult = $this->commitAgent->run($stepName, $workDir, $result->message, $result->changedFiles);
        $this->logger->info(sprintf('[%s] Commit result', $stepName), ['output' => $commitResult]);
    }

    private function recordCheckpoint(
        string $stepName,
        StepResult $result,
        string $commitBefore,
        string $workDir,
        float $stepDuration,
    ): void {
        $this->checkpointWriter->record(
            $stepName,
            $result->status->name,
            $commitBefore,
            $this->gitHead($workDir),
            $this->baselineHash($workDir),
            $this->fixMemorySnapshot(),
            $this->versionChanges($workDir, $commitBefore),
            $stepDuration,
            $result->message,
        );
    }

    /**
     * Constraint diff between $commitBefore and the WORKING TREE — not commit_after, so a step
     * that edited composer.json and failed before committing still shows what it attempted.
     *
     * @return array<string, array{from: ?string, to: ?string}>
     */
    private function versionChanges(string $workDir, string $commitBefore): array
    {
        $before = $this->composerConstraintsAt($workDir, $commitBefore);
        $after  = $this->composerConstraintsAt($workDir, null);

        $changes = [];
        foreach (array_keys($before + $after) as $package) {
            $from = $before[$package] ?? null;
            $to   = $after[$package] ?? null;
            if ($from !== $to) {
                $changes[(string) $package] = ['from' => $from, 'to' => $to];
            }
        }
        ksort($changes);
        return $changes;
    }

    /**
     * Merged require + require-dev constraints at a git ref, or from the working tree when
     * $gitRef is null. [] when composer.json is missing or unparseable there.
     *
     * @return array<string, string>
     */
    private function composerConstraintsAt(string $workDir, ?string $gitRef): array
    {
        if ($gitRef === null || $gitRef === '') {
            $path = $workDir . '/composer.json';
            $json = file_exists($path) ? (string) file_get_contents($path) : '';
        } else {
            $result = $this->shell->run($workDir, sprintf('git show %s', escapeshellarg($gitRef . ':./composer.json')));
            $json = $result->successful() ? $result->output : '';
        }

        try {
            $composer = ComposerJson::fromString($json);
        } catch (RuntimeException) {
            return [];
        }

        $constraints = [];
        foreach (array_merge($composer->getRequire(), $composer->getRequireDev()) as $package => $constraint) {
            if (is_string($constraint)) {
                $constraints[(string) $package] = $constraint;
            }
        }
        return $constraints;
    }

    private function gitHead(string $workDir): string
    {
        $result = $this->shell->run($workDir, 'git rev-parse HEAD');
        return $result->successful() ? trim($result->output) : '';
    }

    private function baselineHash(string $workDir): ?string
    {
        $path = $workDir . '/phpstan-baseline.neon';
        if (!file_exists($path)) {
            return null;
        }
        $hash = hash_file('sha256', $path);
        return $hash !== false ? $hash : null;
    }

    /**
     * Entry count per identifier under `var/fix-memory/` — enough for state.json to show
     * whether a step grew the memory.
     *
     * @return array<string, array<string, int>>
     */
    private function fixMemorySnapshot(): array
    {
        $base = $this->projectDir . '/var/fix-memory';
        $snapshot = [];
        foreach (['phpstan', 'phpunit', 'phpcs'] as $scope) {
            $dir = $base . '/' . $scope;
            if (!is_dir($dir)) {
                continue;
            }
            $entries = [];
            foreach (glob($dir . '/*.json') ?: [] as $file) {
                $identifier = basename($file, '.json');
                $data = json_decode((string) file_get_contents($file), true);
                $entries[$identifier] = is_array($data) ? count($data) : 0;
            }
            if ($entries !== []) {
                ksort($entries);
                $snapshot[$scope] = $entries;
            }
        }
        return $snapshot;
    }
}
