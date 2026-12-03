<?php

declare(strict_types=1);

namespace App\Http;

use Symfony\Component\HttpClient\Response\AsyncContext;
use Symfony\Component\HttpClient\Retry\RetryStrategyInterface;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use function in_array;

/**
 * HTTP retry strategy that:
 *  - On 429: waits for the Retry-After header value (seconds), with exponential
 *    fallback (30s → 60s → 120s → 240s → 300s) if the header is absent.
 *  - On transport errors and 5xx: fast exponential back-off (2s → 4s → 8s …).
 */
final class RateLimitRetryStrategy implements RetryStrategyInterface
{
    private const RATE_LIMIT_BASE_MS  = 30_000;
    private const RATE_LIMIT_MAX_MS   = 300_000;
    private const TRANSPORT_BASE_MS   = 2_000;
    private const TRANSPORT_MAX_MS    = 30_000;
    private const RETRYABLE_5XX       = [500, 502, 503, 504];

    public function shouldRetry(
        AsyncContext $context,
        ?string $responseContent,
        ?TransportExceptionInterface $exception,
    ): bool {
        $status = $context->getStatusCode();

        if ($status === 429) {
            return true;
        }

        if (in_array($status, self::RETRYABLE_5XX, true)) {
            return true;
        }

        if ($exception !== null) {
            return true;
        }

        return false;
    }

    public function getDelay(
        AsyncContext $context,
        ?string $responseContent,
        ?TransportExceptionInterface $exception,
    ): int {
        $rawRetryCount = $context->getInfo('retry_count');
        $retryCount = is_numeric($rawRetryCount) ? (int) $rawRetryCount : 0;

        if ($context->getStatusCode() === 429) {
            return $this->rateLimitDelay($context, $retryCount);
        }

        $delay = (int) (self::TRANSPORT_BASE_MS * (2 ** $retryCount));

        return min($delay, self::TRANSPORT_MAX_MS);
    }

    private function rateLimitDelay(AsyncContext $context, int $retryCount): int
    {
        $headers = $context->getResponse()->getHeaders(false);
        $retryAfter = $headers['retry-after'][0] ?? null;

        if ($retryAfter !== null && is_numeric($retryAfter)) {
            // Plus a 1s safety margin.
            return (int) (((float) $retryAfter + 1) * 1000);
        }

        $delay = (int) (self::RATE_LIMIT_BASE_MS * (2 ** $retryCount));

        return min($delay, self::RATE_LIMIT_MAX_MS);
    }
}
