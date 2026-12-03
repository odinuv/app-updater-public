<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Support\PhpImageTagResolver;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class PhpImageTagResolverTest extends TestCase
{
    private function resolver(MockResponse $response): PhpImageTagResolver
    {
        return new PhpImageTagResolver(new MockHttpClient($response));
    }

    public function testPicksTheNewestExactVariantTag(): void
    {
        $response = new MockResponse((string) json_encode(['results' => [
            ['name' => '8.4.27-apache-bookworm'],
            ['name' => '8.4.27-cli'],
            ['name' => '8.4.9-apache'],
            ['name' => '8.4.27-apache'],
            ['name' => '8.4.26-apache'],
            ['name' => '8.4-apache'],
        ]]));

        self::assertSame('8.4.27', $this->resolver($response)->latestPatch('8.4', 'apache'));
    }

    public function testNullWhenNoTagMatches(): void
    {
        $response = new MockResponse((string) json_encode(['results' => [['name' => '8.4.27-cli-alpine']]]));

        self::assertNull($this->resolver($response)->latestPatch('8.4', 'cli'));
    }

    public function testNullWhenDockerHubFails(): void
    {
        self::assertNull($this->resolver(new MockResponse('', ['http_code' => 502]))->latestPatch('8.4', 'cli'));
    }
}
