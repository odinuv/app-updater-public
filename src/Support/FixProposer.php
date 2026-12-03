<?php

declare(strict_types=1);

namespace App\Support;

use ParseError;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Throwable;

/**
 * The front half every LLM fix loop shares: ask the fixer for a rewrite of one file and keep the
 * answer only when it is usable PHP — non-empty, actually different, starting with `<?php`, and
 * parseable. Anything else is logged and becomes null, so the caller treats a thrown exception, an
 * empty answer and a syntax error alike: nothing was written, move on.
 *
 * Only this part is shared. What the loops queue (baseline entries, attributed test files, phpcs
 * reports), how they gate a candidate and how they attribute fix memory genuinely differ, and stay
 * in the steps.
 */
final class FixProposer
{
    public function __construct(
        #[Autowire(service: 'monolog.logger.agent')] private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * @param string $caller log prefix, e.g. "PhpstanFixStep"
     * @param callable(): string $fixer the agent call, given $original
     * @param array<string, mixed> $logContext merged into every warning
     */
    public function propose(string $caller, string $original, callable $fixer, array $logContext): ?string
    {
        try {
            $proposed = $fixer();
        } catch (Throwable $e) {
            $this->logger->warning("{$caller}: fixer threw an exception", $logContext + ['error' => $e->getMessage()]);
            return null;
        }

        // Models routinely drop the final newline; phpcs would flag it, and it is never the fix.
        if ($proposed !== '' && str_ends_with($original, "\n") && !str_ends_with($proposed, "\n")) {
            $proposed .= "\n";
        }

        if ($proposed === '' || $proposed === $original || !str_starts_with($proposed, '<?php')) {
            $this->logger->warning("{$caller}: fixer returned unusable content", $logContext);
            return null;
        }

        try {
            // Called purely for its TOKEN_PARSE side effect: throws ParseError on invalid PHP.
            /** @phpstan-ignore function.resultUnused */
            token_get_all($proposed, TOKEN_PARSE);
        } catch (ParseError $e) {
            $this->logger->warning(
                "{$caller}: fixer introduced syntax error",
                $logContext + ['error' => $e->getMessage()],
            );
            return null;
        }

        return $proposed;
    }
}
