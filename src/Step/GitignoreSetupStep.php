<?php

declare(strict_types=1);

namespace App\Step;

use App\Support\ShellRunner;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Ensures .gitignore lists the build artifacts that must never be committed (Symfony 7.4's
 * config/reference.php and friends). Runs first in the registry, before any build can generate
 * them, and reports NothingToDo once they are all ignored. A no-op for libraries, which don't
 * produce these Symfony-application outputs.
 */
final class GitignoreSetupStep extends AbstractStep
{
    private const string MARKER = '# generated artifacts';

    /** @var list<string> Paths (relative to the repo root) that builds generate. */
    private const array GENERATED_ARTIFACTS = [
        'config/reference.php',
    ];

    public function __construct(
        ShellRunner $shell,
        #[Autowire(service: 'monolog.logger.agent')] LoggerInterface $logger,
    ) {
        parent::__construct($shell, $logger);
    }

    public function run(StepContext $ctx): StepResult
    {
        if ($ctx->isLibrary) {
            return StepResult::nothingToDo(
                'Generated-artifact ignores are application-only; nothing to add for a library.',
            );
        }

        $path = $ctx->workDir . '/.gitignore';
        $current = file_exists($path) ? (string) file_get_contents($path) : '';
        $updated = $this->buildGitignore($current);

        if ($updated === $current) {
            return StepResult::nothingToDo('.gitignore already ignores all generated artifacts.');
        }

        file_put_contents($path, $updated);
        $this->logger->info('GitignoreSetupStep: added generated-artifact ignores to .gitignore');

        return StepResult::success('Added generated-artifact ignores to .gitignore.', ['.gitignore']);
    }

    /** Pure: $current with the missing artifact entries appended under the marker. */
    public function buildGitignore(string $current): string
    {
        $missing = [];
        foreach (self::GENERATED_ARTIFACTS as $artifact) {
            if (!$this->hasIgnoreLine($current, $artifact)) {
                $missing[] = $artifact;
            }
        }

        if ($missing === []) {
            return $current;
        }

        $block = self::MARKER . "\n" . implode("\n", $missing) . "\n";
        $trimmed = rtrim($current, "\n");

        return $trimmed === '' ? $block : $trimmed . "\n\n" . $block;
    }

    private function hasIgnoreLine(string $content, string $artifact): bool
    {
        foreach (preg_split('/\R/', $content) ?: [] as $line) {
            if (trim($line) === $artifact) {
                return true;
            }
        }
        return false;
    }
}
