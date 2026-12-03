<?php

declare(strict_types=1);

namespace App\Step;

use App\Support\ComposerJson;
use App\Support\ShellRunner;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Runs database migrations before the tests, from a composer script when there is one, else
 * `bin/console doctrine:migrations:migrate` directly. Changes no files, so it never commits.
 */
final class MigrationsStep extends AbstractStep
{
    public function __construct(
        ShellRunner $shell,
        #[Autowire(service: 'monolog.logger.agent')] LoggerInterface $logger,
    ) {
        parent::__construct($shell, $logger);
    }

    public function run(StepContext $ctx): StepResult
    {
        $composerPath = $ctx->workDir . '/composer.json';
        if (!file_exists($composerPath)) {
            return StepResult::prerequisiteFailed('composer.json not found.');
        }

        $composer = ComposerJson::read($composerPath);

        $command = $this->findMigrationsComposerScript($composer);

        if ($command === null) {
            if (!$this->hasDoctrineMigrations($ctx)) {
                return StepResult::prerequisiteFailed(
                    'No migrations command found and doctrine/migrations is not installed.',
                );
            }
            $command = null; // will use console path below
        }

        if ($command !== null) {
            $this->logger->info('MigrationsStep: running composer script', ['script' => $command]);
            $result = $this->runComposerCommand($ctx, $command . ' -- --no-interaction 2>&1');
        } else {
            $consoleCmd = $this->buildConsoleCommand($ctx, 'doctrine:migrations:migrate --no-interaction 2>&1');
            $this->logger->info('MigrationsStep: running console command', ['command' => $consoleCmd]);
            $result = $this->shell->run($ctx->workDir, $consoleCmd);
        }

        if (!$result->successful()) {
            return StepResult::buildFailed(
                "MIGRATIONS_FAILED: Database migrations failed.\n\n{$result->output}",
            );
        }

        return StepResult::nothingToDo('Migrations completed successfully.');
    }

    private function findMigrationsComposerScript(ComposerJson $composer): ?string
    {
        foreach ($composer->getAllScripts() as $key => $script) {
            $entries = is_array($script) ? $script : (is_string($script) ? [$script] : []);
            foreach ($entries as $entry) {
                if (is_string($entry) && str_contains($entry, 'migrations:migrate')) {
                    return $key;
                }
            }
        }

        return null;
    }

    private function hasDoctrineMigrations(StepContext $ctx): bool
    {
        $lockPath = $ctx->workDir . '/composer.lock';
        if (!file_exists($lockPath)) {
            return false;
        }
        $lock = json_decode((string) file_get_contents($lockPath), true);
        if (!is_array($lock)) {
            return false;
        }
        foreach (['packages', 'packages-dev'] as $section) {
            $packages = $lock[$section] ?? [];
            if (!is_array($packages)) {
                continue;
            }
            foreach ($packages as $pkg) {
                if (is_array($pkg) && ($pkg['name'] ?? '') === 'doctrine/migrations') {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * Swaps composerCommand's trailing `composer` token for `php bin/console <args>`, so the
     * console runs in the same environment.
     */
    private function buildConsoleCommand(StepContext $ctx, string $consoleArgs): string
    {
        $prefix = (string) preg_replace('/\s+composer\s*$/', '', $ctx->composerCommand);
        return $prefix . ' php bin/console ' . $consoleArgs;
    }
}
