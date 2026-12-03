<?php

declare(strict_types=1);

namespace App\Agent;

use App\Log\TokenTracker;
use App\Orchestration\PrSummaryInput;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Symfony\AI\Agent\AgentInterface;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\TokenUsage\TokenUsageInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Throwable;

/**
 * Writes the PR "Summary"; returns null on any failure so a flaky model never blocks the PR.
 */
final readonly class PrDescriptionAgent
{
    public function __construct(
        private AgentInterface $prDescriptionAgent,
        private string $projectDir,
        private TokenTracker $tokenTracker,
        #[Autowire(service: 'monolog.logger.agent')] private LoggerInterface $logger,
    ) {
    }

    public function summarize(PrSummaryInput $input): ?string
    {
        try {
            $instructions = file_get_contents($this->projectDir . '/instructions/agent-instructions-pr-description.md');
            $messages     = new MessageBag(
                Message::forSystem((string) $instructions),
                Message::ofUser($input->render()),
            );
            $result = $this->prDescriptionAgent->call($messages);
            $usage  = $result->getMetadata()->get('token_usage');
            if ($usage instanceof TokenUsageInterface) {
                $this->tokenTracker->record($usage, 'pr_description');
            }
            $content = $result->getContent();
            $summary = trim(is_string($content) ? $content : '');

            if ($summary === '') {
                throw new RuntimeException('LLM returned empty PR summary');
            }

            return $summary;
        } catch (Throwable $e) {
            $this->logger->warning('PrDescriptionAgent: LLM call failed, caller falls back', [
                'slug'  => $input->slug,
                // Class only: the message may quote target code.
                'error' => $e::class,
            ]);

            return null;
        }
    }
}
