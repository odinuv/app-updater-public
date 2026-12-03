<?php

declare(strict_types=1);

namespace App\Step;

use App\Support\EphemeralBuildRetry;
use App\Support\ShellRunner;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Pre-flight: runs the project's full build/test command before any changes, and halts the
 * pipeline if it fails — pre-existing failures have to be resolved first. Confirming a clean
 * baseline here is what lets every later step treat a failure as caused by the upgrade.
 *
 * Transient failures are retried via {@see EphemeralBuildRetry}, as everywhere else.
 */
final class PhpUnitCheckStep extends AbstractStep
{
    public function __construct(
        ShellRunner $shell,
        #[Autowire(service: 'monolog.logger.agent')] LoggerInterface $logger,
        private readonly EphemeralBuildRetry $ephemeralRetry,
    ) {
        parent::__construct($shell, $logger);
    }

    public function run(StepContext $ctx): StepResult
    {
        if ($ctx->buildCommand === '') {
            return StepResult::prerequisiteFailed('BUILD_COMMAND is empty — cannot run pre-flight check.');
        }

        $result = $this->ephemeralRetry->run($ctx->workDir, $ctx->buildCommand, 'PhpUnitCheckStep');

        if ($result->successful()) {
            return StepResult::success('Pre-flight tests passed — pipeline may proceed.', []);
        }

        return StepResult::buildFailed(
            "PRE_EXISTING_FAILURE: Build/tests failed before any changes were made.\n\n{$result->output}",
        );
    }
}
