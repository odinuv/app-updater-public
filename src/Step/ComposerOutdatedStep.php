<?php

declare(strict_types=1);

namespace App\Step;

use App\Log\RunReport;
use App\Support\ShellRunner;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Final informational step: captures a `composer outdated` snapshot of the upgraded repo into
 * the RunReport so SummaryWriter can append it to summary.log. Changes no files (no commit).
 */
final class ComposerOutdatedStep extends AbstractStep
{
    public function __construct(
        ShellRunner $shell,
        #[Autowire(service: 'monolog.logger.agent')] LoggerInterface $logger,
        private readonly RunReport $runReport,
    ) {
        parent::__construct($shell, $logger);
    }

    public function run(StepContext $ctx): StepResult
    {
        $result = $this->runComposerCommand($ctx, 'outdated 2>&1');
        $this->runReport->setOutdatedOutput($result->output);
        $this->logger->info('ComposerOutdatedStep: recorded composer outdated snapshot');

        return StepResult::nothingToDo('Recorded composer outdated snapshot.');
    }
}
