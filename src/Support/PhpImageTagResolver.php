<?php

declare(strict_types=1);

namespace App\Support;

use Symfony\Contracts\HttpClient\HttpClientInterface;
use Throwable;

/**
 * Newest patch of the official `php` image for a minor and variant (`8.4` + `apache` → `8.4.27`).
 *
 * Targets pin a patched base image for security (`FROM php:8.2.35-apache`), so the PHP upgrade
 * always writes the newest patch of the target minor. Docker Hub's tag search is a substring match
 * across every variant and distro suffix, so only an exact `X.Y.N-<variant>` name counts. One page
 * sorted by `last_updated` is enough: Docker rebuilds the newest patch's tags with every base
 * refresh, while older patches stop being pushed. Null when Docker Hub can't be reached or lists
 * no such tag — the caller then falls back to the bare minor rather than failing the upgrade.
 */
final readonly class PhpImageTagResolver
{
    public function __construct(
        private HttpClientInterface $httpClient,
        private string $apiBase = 'https://hub.docker.com',
    ) {
    }

    public function latestPatch(string $minor, string $variant): ?string
    {
        try {
            $data = $this->httpClient->request('GET', $this->apiBase . '/v2/repositories/library/php/tags', [
                'query'   => ['name' => $minor . '.', 'page_size' => 100, 'ordering' => 'last_updated'],
                // The default client's 400 s timeout is sized for the LLM API, not a tag lookup.
                'timeout' => 15,
            ])->toArray();
        } catch (Throwable) {
            return null;
        }

        $pattern = '/^' . preg_quote($minor, '/') . '\.(\d+)-' . preg_quote($variant, '/') . '$/';
        $best = null;
        foreach (is_array($data['results'] ?? null) ? $data['results'] : [] as $tag) {
            $name = is_array($tag) && is_string($tag['name'] ?? null) ? $tag['name'] : '';
            if (preg_match($pattern, $name, $m) === 1 && ($best === null || (int) $m[1] > $best)) {
                $best = (int) $m[1];
            }
        }

        return $best === null ? null : $minor . '.' . $best;
    }
}
