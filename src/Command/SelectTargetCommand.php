<?php

declare(strict_types=1);

namespace App\Command;

use App\Orchestration\RunHistory;
use App\Orchestration\TargetSelector;
use RuntimeException;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Prints this run's unit as JSON; logs name only the repo (public).
 */
#[AsCommand(name: 'app:select-target', description: 'Pick the next upgrade unit and print it as JSON')]
final class SelectTargetCommand extends Command
{
    public function __construct(
        private readonly TargetSelector $selector,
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
            ->addOption('topic', null, InputOption::VALUE_REQUIRED, 'Repository topic marking targets', 'walzwerk')
            ->addOption('target', null, InputOption::VALUE_REQUIRED, 'Override: "owner/repo[:libs/name]"')
            ->addOption('run-id', null, InputOption::VALUE_REQUIRED, 'CI run id used in the branch name')
            ->addOption(
                'history',
                null,
                InputOption::VALUE_REQUIRED,
                'Path of the run-history JSON',
                $this->projectDir . '/var/run-history.json',
            );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $err   = $output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output;
        $runId = $this->stringOption($input, 'run-id');
        if ($runId === '' || preg_match('/^[A-Za-z0-9._-]+$/', $runId) !== 1) {
            $err->writeln('--run-id is required and may only contain letters, digits, ".", "_" and "-".');
            return Command::FAILURE;
        }

        $historyPath = $this->stringOption($input, 'history');
        $target      = $this->stringOption($input, 'target');

        try {
            $history   = RunHistory::load($historyPath);
            $selection = $this->selector->select(
                $this->stringOption($input, 'org'),
                $this->stringOption($input, 'topic'),
                $history,
                $target === '' ? null : $target,
                $runId,
                date('Y-m-d'),
            );
            $history->recordAttempt($selection->unit, date('c'));
            $history->save($historyPath);
        } catch (RuntimeException $e) {
            $err->writeln('Target selection failed: ' . $e->getMessage());
            return Command::FAILURE;
        }

        $output->writeln(json_encode($selection->toArray(), JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

        return Command::SUCCESS;
    }

    private function stringOption(InputInterface $input, string $name): string
    {
        $value = $input->getOption($name);
        // Values come from the workflow_dispatch form, where stray whitespace is easy to type.
        return is_scalar($value) ? trim((string) $value) : '';
    }
}
