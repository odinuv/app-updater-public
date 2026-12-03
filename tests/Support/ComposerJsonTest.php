<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Support\ComposerJson;
use PHPUnit\Framework\TestCase;

final class ComposerJsonTest extends TestCase
{
    public function testSortsRequireLikeComposerUnderSortPackages(): void
    {
        $composer = ComposerJson::fromString((string) json_encode([
            'require' => [
                'webmozart/assert' => '^1.11',
                'ext-json'         => '*',
                'nyholm/psr7'      => '^1.8',
                'php'              => '^8.4',
                'composer-runtime-api' => '^2.2',
            ],
            'config' => ['sort-packages' => true],
        ]));

        $composer->sortRequireIfConfigured();

        self::assertSame(
            ['php', 'ext-json', 'composer-runtime-api', 'nyholm/psr7', 'webmozart/assert'],
            array_keys($composer->getRequire()),
        );
    }

    public function testKeepsTheOrderWithoutSortPackages(): void
    {
        $composer = ComposerJson::fromString('{"require": {"b/b": "^1.0", "a/a": "^1.0"}}');

        $composer->sortRequireIfConfigured();

        self::assertSame(['b/b', 'a/a'], array_keys($composer->getRequire()));
    }
}
