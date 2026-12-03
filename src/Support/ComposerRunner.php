<?php

declare(strict_types=1);

namespace App\Support;

use App\Step\StepContext;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Runs composer in a target repo and classifies the outcome, so step code branches on
 * {@see ComposerOutcome} rather than each step string-matching the output with its own
 * diverging heuristics.
 *
 * Classification is deliberately narrow: "Your requirements could not be resolved" heads every
 * resolution failure, so that plus the two per-package phrasings covers conflicts — unlike a
 * bare 'conflict' substring, which misfires on any output mentioning the word.
 */
final readonly class ComposerRunner
{
    public function __construct(
        private ShellRunner $shell,
        #[Autowire(service: 'monolog.logger.agent')] private LoggerInterface $logger,
    ) {
    }

    /** Runs `<composerCommand> <args>` in the target workDir and classifies the result. */
    public function run(StepContext $ctx, string $args): ComposerRunResult
    {
        $result = $this->shell->run($ctx->workDir, $ctx->composerCommand . ' ' . $args);
        $outcome = self::classify($result);
        if ($outcome !== ComposerOutcome::Success) {
            $this->logger->info('ComposerRunner: non-success outcome', [
                'args'    => $args,
                'outcome' => $outcome->name,
            ]);
        }
        return new ComposerRunResult($outcome, $result);
    }

    public static function classify(ShellResult $result): ComposerOutcome
    {
        if ($result->successful()) {
            return ComposerOutcome::Success;
        }

        $output = $result->output;

        // The install itself completed and only a post-update script failed, so callers
        // normally proceed to their build/fix phase where it surfaces with better signal.
        if (str_contains($output, 'Writing lock file') && str_contains($output, 'returned with error code')) {
            return ComposerOutcome::PostScriptFailure;
        }

        if (stripos($output, 'could not be resolved') !== false
            || str_contains($output, 'conflicts with')
            || str_contains($output, 'does not match')
        ) {
            return ComposerOutcome::Conflict;
        }

        return ComposerOutcome::Failure;
    }

    /** `composer why-not` — what blocks the version, or a short fallback if composer says nothing. */
    public function whyNot(StepContext $ctx, string $package, string $constraint): string
    {
        // why-not wants a concrete version, not a range.
        $version = ltrim($constraint, '^~');
        $result = $this->shell->run(
            $ctx->workDir,
            sprintf(
                '%s why-not %s %s 2>&1',
                $ctx->composerCommand,
                escapeshellarg($package),
                escapeshellarg($version),
            ),
        );
        $output = trim($result->output);
        return $output !== '' ? $output : '(composer why-not produced no output)';
    }
}
