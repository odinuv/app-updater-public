<?php

declare(strict_types=1);

namespace App\EventListener;

use Psr\Log\LoggerInterface;
use Symfony\AI\Platform\Event\ResultEvent;
use Symfony\AI\Platform\Result\RawHttpResult;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

#[AsEventListener]
final readonly class GeminiResultListener
{
    public function __construct(
        #[Autowire(service: 'monolog.logger.agent')] private LoggerInterface $logger,
    ) {
    }

    public function __invoke(ResultEvent $event): void
    {
        $rawResult = $event->getDeferredResult()->getRawResult();

        if (!$rawResult instanceof RawHttpResult) {
            return;
        }

        $data = $rawResult->getData();

        // getData() returns an array, but its values are mixed — narrow each nested level.
        $candidates = $data['candidates'] ?? null;
        $candidate = is_array($candidates) ? ($candidates[0] ?? null) : null;
        if (!is_array($candidate)) {
            return;
        }

        $content = $candidate['content'] ?? null;
        $parts = is_array($content) ? ($content['parts'] ?? null) : null;

        if (!is_array($parts) || !isset($parts[0])) {
            $this->logger->warning('Gemini: response has no content', [
                'finishReason' => $candidate['finishReason'] ?? 'unknown',
                'safetyRatings' => $candidate['safetyRatings'] ?? [],
            ]);
        }
    }
}
