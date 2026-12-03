<?php

declare(strict_types=1);

namespace App\Step;

use App\Support\EphemeralBuildRetry;
use App\Support\ShellRunner;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Post-upgrade test runner for the `<step>-tests` and `final-tests` steps: only the phpunit
 * script from composer.json, not the full build command PhpUnitCheckStep uses. The phpstan-*
 * steps already validated PHPStan, and repeating it here times out on a cold Docker result cache.
 *
 * Transient external-state failures are retried through {@see EphemeralBuildRetry}, on the same
 * policy as the pre-flight `tests-check`.
 */
final class PhpUnitRunStep extends AbstractStep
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
        $phpunitScript = $this->findPhpunitScriptName($ctx);
        if ($phpunitScript === null) {
            return StepResult::prerequisiteFailed(
                'Cannot determine phpunit script name from composer.json — skipping test run.',
            );
        }

        $command = $this->buildPhpunitCommand($ctx, $phpunitScript);
        $result = $this->ephemeralRetry->run($ctx->workDir, $command, 'PhpUnitRunStep');

        if ($result->successful()) {
            return StepResult::success('Tests passed.', []);
        }

        return StepResult::buildFailed(
            "TESTS_FAILED: Tests failed after upgrade.\n\n{$result->output}",
        );
    }
}
