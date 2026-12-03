<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Support\ComposerJson;
use App\Support\SymfonyVersionLine;
use PHPUnit\Framework\TestCase;

final class SymfonyVersionLineTest extends TestCase
{
    private const string LOCK = <<<'JSON'
{
    "packages": [
        {"name": "symfony/framework-bundle", "version": "v6.4.46"},
        {"name": "symfony/property-info", "version": "v6.4.46"},
        {"name": "symfony/flex", "version": "v2.11.0"},
        {"name": "symfony/polyfill-mbstring", "version": "v1.33.0"},
        {"name": "symfony/cache-contracts", "version": "v3.7.1"},
        {"name": "masterminds/html5", "version": "2.10.1"}
    ],
    "packages-dev": [
        {"name": "symfony/browser-kit", "version": "v6.4.42"}
    ]
}
JSON;

    private const string DRY_RUN = <<<'OUT'
Lock file operations: 1 install, 2 updates, 1 removal
  - Removing masterminds/html5 (2.10.1)
  - Upgrading symfony/browser-kit (v6.4.42 => v8.1.5)
  - Upgrading symfony/property-info (v6.4.46 => v8.1.7)
  - Locking symfony/type-info (v8.1.5)
OUT;

    public function testPredictsDrachenfunkeMixFromDryRun(): void
    {
        $locked = SymfonyVersionLine::lockedVersions(self::LOCK);
        $predicted = SymfonyVersionLine::predictFromDryRun($locked, self::DRY_RUN);

        self::assertSame('v8.1.7', $predicted['symfony/property-info']);
        self::assertSame('v8.1.5', $predicted['symfony/type-info']);
        self::assertSame('v8.1.5', $predicted['symfony/browser-kit']);
        self::assertSame('v6.4.46', $predicted['symfony/framework-bundle']);
        self::assertArrayNotHasKey('masterminds/html5', $predicted);

        self::assertTrue(SymfonyVersionLine::isMixed($predicted));
        self::assertSame('^6.4', SymfonyVersionLine::pinFor($predicted));
    }

    public function testIndependentlyVersionedPackagesDontCountAsMixed(): void
    {
        // flex 2.x, contracts 3.x, polyfills 1.x next to framework-bundle 6.4.
        self::assertFalse(SymfonyVersionLine::isMixed(SymfonyVersionLine::lockedVersions(self::LOCK)));
    }

    public function testNoFrameworkBundleIsNeverMixedAndHasNoPin(): void
    {
        $versions = ['symfony/console' => 'v6.4.1', 'symfony/yaml' => 'v8.1.0'];

        self::assertFalse(SymfonyVersionLine::isMixed($versions));
        self::assertNull(SymfonyVersionLine::pinFor($versions));
    }

    public function testPinBelowALockedMajorIsADowngrade(): void
    {
        $locked = [
            'symfony/framework-bundle' => 'v6.4.47',
            'symfony/routing' => 'v7.4.20',
            'symfony/flex' => 'v2.4.0',
        ];

        self::assertTrue(SymfonyVersionLine::pinDowngrades($locked, '^6.4'));
        self::assertFalse(SymfonyVersionLine::pinDowngrades($locked, '^7.4'));
        // flex's 2.x is its own cycle, not a line below the pin.
        self::assertFalse(SymfonyVersionLine::pinDowngrades(['symfony/flex' => 'v2.4.0'], '^6.4'));
    }

    public function testComposerJsonSymfonyRequireRoundTrip(): void
    {
        $path = sys_get_temp_dir() . '/svl-' . bin2hex(random_bytes(6)) . '.json';
        file_put_contents($path, (string) json_encode(['extra' => ['symfony' => ['allow-contrib' => false]]]));

        try {
            $composer = ComposerJson::read($path);
            self::assertNull($composer->getSymfonyRequire());

            $composer->setSymfonyRequire('^6.4');
            $composer->write();
            self::assertSame('^6.4', ComposerJson::read($path)->getSymfonyRequire());

            // Removing the pin keeps the rest of extra.symfony.
            $composer->setSymfonyRequire(null);
            $composer->write();
            /** @var array{extra: array{symfony: array<string, mixed>}} $data */
            $data = json_decode((string) file_get_contents($path), true);
            self::assertSame(['allow-contrib' => false], $data['extra']['symfony']);
        } finally {
            @unlink($path);
        }
    }
}
