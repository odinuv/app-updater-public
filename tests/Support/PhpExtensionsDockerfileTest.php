<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Support\PhpExtensionsDockerfile;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PhpExtensionsDockerfileTest extends TestCase
{
    private const string VERSION = '2.13.2';
    private const array BASE = ['@composer', 'pcntl', 'pdo_mysql', 'sockets'];
    private const string PINNED = 'COPY --from=ghcr.io/mlocati/php-extension-installer:2.13.2'
        . ' /usr/bin/install-php-extensions /usr/local/bin/';

    private static function normalize(string $dockerfile): string
    {
        return PhpExtensionsDockerfile::normalize($dockerfile, self::VERSION, self::BASE);
    }

    private static function fixture(string $name): string
    {
        return (string) file_get_contents(dirname(__DIR__) . '/Step/fixtures/php-extensions-' . $name . '.Dockerfile');
    }

    /** @return iterable<string, array{string}> */
    public static function services(): iterable
    {
        yield 'drachenfunke-service' => ['drachenfunke-api'];
    }

    #[DataProvider('services')]
    public function testServiceDockerfileReachesTheStandard(string $service): void
    {
        $normalized = self::normalize(self::fixture($service));

        self::assertSame(self::fixture($service . '.expected'), $normalized);
        self::assertSame($normalized, self::normalize($normalized), 'normalizing twice changes nothing');
    }

    public function testBaseWithExtensionBuildFlagsKeepsItsInstalls(): void
    {
        // install-php-extensions would drop the configure flags, so the base stage is left alone.
        $base = <<<'DOCKERFILE'
            FROM php:8.4-cli AS base
            RUN apt-get update && apt-get install -y libpng-dev
            RUN docker-php-ext-configure gd --with-jpeg \
             && docker-php-ext-install gd sockets

            DOCKERFILE;
        $dockerfile = $base . "FROM base AS dev\nRUN pecl install xdebug && docker-php-ext-enable xdebug\n";

        $normalized = self::normalize($dockerfile);

        self::assertStringContainsString('docker-php-ext-configure gd --with-jpeg', $normalized);
        self::assertStringContainsString('php-extension-installer:2.13.2', $normalized);
        self::assertStringContainsString("FROM base AS dev\nRUN install-php-extensions xdebug\n", $normalized);
    }

    public function testInstallerIsPinnedWhereverItIsTaggedAndDuplicatesDropped(): void
    {
        $dockerfile = "FROM php:8.4-cli AS base\n"
            . "COPY --from=ghcr.io/mlocati/php-extension-installer:2.1.0 /usr/bin/install-php-extensions /usr/bin/\n"
            . 'RUN apt-get update && apt-get install -y git'
            . " && install-php-extensions @composer pcntl pdo_mysql sockets\n"
            . "FROM base AS dev\n"
            . "COPY --from=ghcr.io/mlocati/php-extension-installer /usr/bin/install-php-extensions /usr/local/bin/\n"
            . "RUN install-php-extensions xdebug\n";

        $normalized = self::normalize($dockerfile);

        self::assertSame(1, substr_count($normalized, 'mlocati/php-extension-installer'));
        self::assertStringContainsString(
            "FROM php:8.4-cli AS base\n" . self::PINNED . "\n",
            $normalized,
        );
    }

    public function testDockerfileWithoutAPhpStageIsUntouched(): void
    {
        $dockerfile = "FROM node:22 AS build\nRUN npm ci\n";

        self::assertSame($dockerfile, self::normalize($dockerfile));
    }
}
