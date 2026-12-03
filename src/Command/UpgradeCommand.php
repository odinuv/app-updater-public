<?php

declare(strict_types=1);

namespace App\Command;

use App\Agent\ReadmeAgent;
use App\Log\CheckpointWriter;
use App\Log\RunReport;
use App\Log\RunStatusWriter;
use App\Log\StepFileHandler;
use App\Log\TokenTracker;
use App\Pipeline\PipelineRunner;
use App\Pipeline\StepRegistry;
use App\Pipeline\SummaryWriter;
use App\Step\StepContext;
use App\Support\ComposerJson;
use App\Support\ComposerPackageType;
use App\Support\DockerComposeRuntime;
use App\Support\LockDiff;
use App\Support\PhpVersionDetector;
use App\Support\RuntimeBugIdentifiers;
use App\Support\ShellCommandPolicy;
use App\Support\ShellRunner;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Throwable;

#[AsCommand(name: 'app:upgrade', description: 'Run the full upgrade pipeline on a checked-out repository')]
final class UpgradeCommand extends Command
{
    public function __construct(
        private readonly ReadmeAgent $readmeAgent,
        private readonly StepRegistry $stepRegistry,
        private readonly PipelineRunner $pipelineRunner,
        private readonly SummaryWriter $summaryWriter,
        private readonly StepFileHandler $stepFileHandler,
        private readonly CheckpointWriter $checkpointWriter,
        private readonly RunStatusWriter $runStatusWriter,
        private readonly TokenTracker $tokenTracker,
        private readonly RunReport $runReport,
        private readonly ShellRunner $shell,
        private readonly PhpVersionDetector $phpVersionDetector,
        #[Autowire(service: 'monolog.logger.agent')] private readonly LoggerInterface $logger,
        #[Autowire('%kernel.project_dir%')] private readonly string $projectDir,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('path', null, InputOption::VALUE_REQUIRED, 'Absolute path to the repository')
            ->addOption(
                'target-php-version',
                null,
                InputOption::VALUE_REQUIRED,
                'Target PHP version for the php-upgrade step, e.g. "8.4"',
            )
            ->addOption(
                'skeleton-path',
                null,
                InputOption::VALUE_OPTIONAL,
                'Absolute path to a local skeleton checkout',
            )
            ->addOption(
                'build-command',
                null,
                InputOption::VALUE_OPTIONAL,
                'Docker build command for the php-upgrade step',
            )
            ->addOption(
                'only',
                null,
                InputOption::VALUE_OPTIONAL,
                'Comma-separated step names to run (e.g. "coding-standard,phpstan-tests")',
            )
            ->addOption(
                'from',
                null,
                InputOption::VALUE_OPTIONAL,
                'Step name to start from — skips all earlier steps (e.g. "phpunit-phpstan-source-fix")',
            )
            ->addOption(
                'run-id',
                null,
                InputOption::VALUE_REQUIRED,
                'Run id; names the log dir var/upgrade-logs/<run-id>. Defaults to the current timestamp',
            );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        // Composer 2.9 refuses to resolve to versions with a security advisory, so one locked
        // package with an advisory fails every full `composer update`.
        putenv('COMPOSER_NO_SECURITY_BLOCKING=1');

        $path             = $this->stringOption($input, 'path');
        $targetPhpVersion = $this->stringOption($input, 'target-php-version');
        $skeletonPath     = $this->stringOption($input, 'skeleton-path');
        $dockerBuildCommand = $this->stringOption($input, 'build-command');
        $only             = $this->stringOption($input, 'only');
        $from             = $this->stringOption($input, 'from');
        $runId            = $this->stringOption($input, 'run-id');

        if ($runId === '') {
            $runId = date('Y-m-d-H-i-s');
        }

        if (preg_match('/^[A-Za-z0-9._-]+$/', $runId) !== 1) {
            $io->error('--run-id may only contain letters, digits, ".", "_" and "-".');
            return Command::FAILURE;
        }

        if ($path === '' || !is_dir($path)) {
            $io->error(sprintf('--path must point to an existing directory. Got: "%s"', $path));
            return Command::FAILURE;
        }

        if ($skeletonPath !== '' && !is_dir($skeletonPath)) {
            $io->error(sprintf('--skeleton-path must point to an existing directory. Got: "%s"', $skeletonPath));
            return Command::FAILURE;
        }

        if ($only !== '' && $from !== '') {
            $io->error('--only and --from are mutually exclusive.');
            return Command::FAILURE;
        }

        $onlySteps = $only !== '' ? array_map('trim', explode(',', $only)) : [];

        $phpVersion = $this->phpVersionDetector->detect($path) ?? 'unknown';
        try {
            $isLibrary = $this->detectIsLibrary($path);
        } catch (RuntimeException $e) {
            $io->error($e->getMessage());
            return Command::FAILURE;
        }

        // The run's starting lock, for the end-of-run LockDiff. Read now rather than via `git show`
        // later: ShellRunner logs whole outputs, and a lock is megabytes.
        $lockBefore = is_file($path . '/composer.lock') ? (string) file_get_contents($path . '/composer.lock') : null;

        $logDir = $this->projectDir . '/var/upgrade-logs/' . $runId;
        $this->stepFileHandler->initRun($logDir);
        $this->checkpointWriter->init($logDir, $path, $runId);
        $this->runStatusWriter->init($logDir, $runId);

        $io->title('Repository Upgrade Pipeline');
        $io->definitionList(
            ['Path'         => $path],
            ['PHP version'  => $phpVersion . ' (' . ($isLibrary ? 'library' : 'application') . ')'],
            ['Target PHP'   => $targetPhpVersion !== '' ? $targetPhpVersion : '(not set)'],
            ['Skeleton'     => $skeletonPath !== '' ? $skeletonPath : '(none)'],
            ['Logs'         => $logDir],
        );

        // Everything between run.json's `running` and the first step: a throw here must still mark the
        // run halted, or it reads as a timeout.
        try {
            [$registry, $dockerRuntime] = $this->setUp(
                $io,
                $path,
                $phpVersion,
                $isLibrary,
                $skeletonPath,
                $targetPhpVersion,
                $dockerBuildCommand,
            );
        } catch (Throwable $e) {
            $this->markHalted('setup', $e::class . ': ' . $e->getMessage());
            throw $e;
        }

        if ($from !== '' && !array_key_exists($from, $registry)) {
            $dockerRuntime?->cleanup();
            $this->markHalted('setup', sprintf('--from step "%s" not found', $from));
            $io->error(sprintf(
                '--from step "%s" not found. Available steps: %s',
                $from,
                implode(', ', array_keys($registry)),
            ));
            return Command::FAILURE;
        }

        $io->newLine();

        try {
            $result = $this->pipelineRunner->run($registry, $from, $onlySteps, $io);
        } catch (Throwable $e) {
            $this->markHalted('pipeline', $e::class . ': ' . $e->getMessage());
            throw $e;
        } finally {
            // Whether the pipeline succeeded, failed or threw. The start-of-run cleanup() still
            // guards against leftovers from a hard kill that skipped this block.
            $dockerRuntime?->cleanup();
        }

        $this->recordFindings($path, $lockBefore);

        $io->newLine();
        $this->summaryWriter->printSummary($io, $result->summary);
        $this->summaryWriter->printTokenUsage($io);
        $this->summaryWriter->writeSummaryLog($logDir, $result->summary);
        $this->runStatusWriter->finish(
            $result->failed ? RunStatusWriter::STATUS_HALTED : RunStatusWriter::STATUS_COMPLETED,
            $result->failedStep,
            $result->failed ? ($result->summary[(string) $result->failedStep]['note'] ?? null) : null,
            $this->tokenTracker->getEstimatedCostUsd(),
            $this->tokenTracker->getByAgent(),
            $this->runReport->getOutdatedOutput(),
            $this->runReport->getLockAnomalies(),
            $this->runReport->getRuntimeBugs(),
        );
        $io->writeln('Logs: ' . $this->stepFileHandler->getLogDir());

        if ($result->failed) {
            $io->error(sprintf('[%s] Step failed — stopping pipeline.', (string) $result->failedStep));
            return Command::FAILURE;
        }

        $io->success('Upgrade pipeline complete.');
        return Command::SUCCESS;
    }

    /**
     * README discovery, the docker runtime and the step registry.
     *
     * @return array{array<string, array{\App\Step\StepInterface, StepContext}>, ?DockerComposeRuntime}
     */
    private function setUp(
        SymfonyStyle $io,
        string $path,
        string $phpVersion,
        bool $isLibrary,
        string $skeletonPath,
        string $targetPhpVersion,
        string $dockerBuildCommand,
    ): array {
        $this->stepFileHandler->openStep('readme');
        $io->writeln('  [readme] starting...');
        $t0 = microtime(true);

        $readmeResult = $this->readmeAgent->run($path);
        $this->logger->info('README agent result', ['output' => $readmeResult]);
        [$composerCommand, $buildCommand] = $this->parseReadmeResult($readmeResult);

        // Rewrite the README's `docker compose run [--rm] <service>` to a `docker exec` against a
        // long-lived container: per-call container creation otherwise dominates wall time across
        // the hundreds of composer invocations the pipeline makes.
        $dockerRuntime = DockerComposeRuntime::tryDetect($composerCommand, $path, $this->shell, $this->logger);
        if ($dockerRuntime !== null) {
            $dockerRuntime->cleanup();
            // forceBuild: the dev image is tagged without a PHP version, so a plain `compose run`
            // would reuse whatever is cached — possibly an image a previous run's servicing step
            // rebuilt to the TARGET PHP. The pre-upgrade steps need the repo's current one.
            try {
                $dockerRuntime->start(forceBuild: true);
            } catch (Throwable $e) {
                $dockerRuntime->cleanup();
                throw $e;
            }
            $composerCommand = $dockerRuntime->transformCommand($composerCommand);
            $buildCommand    = $dockerRuntime->transformCommand($buildCommand);
        }

        $this->stepFileHandler->closeStep();
        $io->writeln(sprintf('  [readme] ✔ done (%ds)', (int) round(microtime(true) - $t0)));

        $io->definitionList(
            ['COMPOSER_COMMAND' => $composerCommand],
            ['BUILD_COMMAND'    => $buildCommand],
        );

        $skeletonDockerfileContent = '';
        if ($skeletonPath !== '') {
            $skeletonDockerfile = $skeletonPath . '/Dockerfile';
            if (file_exists($skeletonDockerfile)) {
                $skeletonDockerfileContent = (string) file_get_contents($skeletonDockerfile);
            }
        }

        $baseCtx = new StepContext(
            workDir: $path,
            composerCommand: $composerCommand,
            buildCommand: $buildCommand,
            phpVersion: $phpVersion,
            isLibrary: $isLibrary,
            skeletonPath: $skeletonPath,
            targetPhpVersion: $targetPhpVersion,
            skeletonDockerfileContent: $skeletonDockerfileContent,
            dockerBuildCommand: $dockerBuildCommand !== '' ? $dockerBuildCommand : $buildCommand,
            pipelineStartCommit: $this->gitHead($path),
            dockerRuntime: $dockerRuntime,
        );

        try {
            $registry = $this->stepRegistry->build($baseCtx);
        } catch (Throwable $e) {
            $dockerRuntime?->cleanup();
            throw $e;
        }

        return [$registry, $dockerRuntime];
    }

    /**
     * The end-of-run facts a reviewer must not miss, for summary.log and the PR body: lock moves
     * nobody asked for ({@see LockDiff}) and runtime bugs still parked in the baseline
     * ({@see RuntimeBugIdentifiers}). Collected after a halt too — that is when they matter most.
     */
    private function recordFindings(string $path, ?string $lockBefore): void
    {
        $lockPath = $path . '/composer.lock';
        if ($lockBefore !== null && is_file($lockPath) && is_file($path . '/composer.json')) {
            $composer = ComposerJson::read($path . '/composer.json');
            $direct = array_map(
                'strval',
                array_keys([...$composer->getRequire(), ...$composer->getRequireDev()]),
            );
            $this->runReport->setLockAnomalies(
                LockDiff::anomalies($lockBefore, (string) file_get_contents($lockPath), $direct),
            );
        }

        $this->runReport->setRuntimeBugs(RuntimeBugIdentifiers::inBaseline($path . '/phpstan-baseline.neon'));
    }

    private function markHalted(string $step, string $note): void
    {
        $this->runStatusWriter->finish(
            RunStatusWriter::STATUS_HALTED,
            $step,
            $note,
            $this->tokenTracker->getEstimatedCostUsd(),
            $this->tokenTracker->getByAgent(),
            $this->runReport->getOutdatedOutput(),
        );
    }


    private function gitHead(string $workDir): string
    {
        $result = $this->shell->run($workDir, 'git rev-parse HEAD');
        return $result->successful() ? trim($result->output) : '';
    }

    /**
     * A single-value console option as a string. {@see InputInterface::getOption()} is typed
     * `mixed`, and these are all scalars, so anything else maps to ''.
     */
    private function stringOption(InputInterface $input, string $name): string
    {
        $value = $input->getOption($name);
        return is_scalar($value) ? (string) $value : '';
    }

    /**
     * @throws \RuntimeException when composer.json is missing, invalid, or of an unsupported type.
     */
    private function detectIsLibrary(string $path): bool
    {
        $composerPath = $path . '/composer.json';
        if (!file_exists($composerPath)) {
            throw new RuntimeException('composer.json not found in --path; cannot determine repository type.');
        }

        $composer = json_decode((string) file_get_contents($composerPath), true);
        if (!is_array($composer)) {
            throw new RuntimeException('composer.json in --path is not valid JSON.');
        }

        return ComposerPackageType::isLibrary($composer);
    }

    /**
     * @return array{string, string}
     */
    private function parseReadmeResult(string $result): array
    {
        $composerCommand = 'composer';
        $buildCommand    = 'composer ci';

        foreach (explode("\n", $result) as $line) {
            $line = trim($line);
            if (str_starts_with($line, 'COMPOSER_COMMAND:')) {
                $value = trim(substr($line, strlen('COMPOSER_COMMAND:')));
                if ($value !== '' && $value !== 'UNKNOWN') {
                    if (!ShellCommandPolicy::isSafeCommand($value)) {
                        $this->logger->warning('README COMPOSER_COMMAND rejected by ShellCommandPolicy', [
                            'value' => $value,
                        ]);
                        continue;
                    }
                    $composerCommand = $value;
                    $buildCommand    = $composerCommand . ' ci';
                }
            } elseif (str_starts_with($line, 'BUILD_COMMAND:')) {
                $value = trim(substr($line, strlen('BUILD_COMMAND:')));
                if ($value !== '' && $value !== 'UNKNOWN') {
                    if (!ShellCommandPolicy::isSafeCommand($value)) {
                        $this->logger->warning('README BUILD_COMMAND rejected by ShellCommandPolicy', [
                            'value' => $value,
                        ]);
                        continue;
                    }
                    $buildCommand = $value;
                }
            }
        }

        return [$composerCommand, $buildCommand];
    }
}
