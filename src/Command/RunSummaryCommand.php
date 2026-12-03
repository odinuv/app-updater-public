<?php

declare(strict_types=1);

namespace App\Command;

use App\Orchestration\RunArtifacts;
use App\Orchestration\RunSummary;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Prints the Markdown job summary of an upgrade run (see {@see RunSummary}); every input is optional
 * so it still reports something when an earlier step failed.
 */
#[AsCommand(name: 'app:run-summary', description: 'Print the Markdown job summary of an upgrade run')]
final class RunSummaryCommand extends Command
{
    protected function configure(): void
    {
        $this
            ->addOption('selection', null, InputOption::VALUE_REQUIRED, 'app:select-target JSON (empty if failed)', '')
            ->addOption('log-dir', null, InputOption::VALUE_REQUIRED, 'The run log dir', '')
            ->addOption('open-pr', null, InputOption::VALUE_REQUIRED, 'File with the app:open-pr JSON', '')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'The run was a dry run');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $openPrFile = self::option($input, 'open-pr');
        $openPr     = $openPrFile !== '' && is_file($openPrFile)
            ? self::decode((string) file_get_contents($openPrFile))
            : null;

        $output->write(RunSummary::render(
            self::decode(self::option($input, 'selection')),
            RunArtifacts::load(self::option($input, 'log-dir')),
            $openPr,
            (bool) $input->getOption('dry-run'),
        ));

        return Command::SUCCESS;
    }

    private static function option(InputInterface $input, string $name): string
    {
        $value = $input->getOption($name);

        return is_string($value) ? $value : '';
    }

    /** @return ?array<string, mixed> */
    private static function decode(string $json): ?array
    {
        $data = json_decode(trim($json), true);
        if (!is_array($data) || array_is_list($data)) {
            return null;
        }
        /** @var array<string, mixed> $data */
        return $data;
    }
}
