<?php

declare(strict_types=1);

namespace App\Tests\Step;

use App\Step\UpdateRemainingStep;
use App\Support\ComposerJson;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

final class UpdateRemainingStepTest extends TestCase
{
    private function step(): UpdateRemainingStep
    {
        return (new ReflectionClass(UpdateRemainingStep::class))->newInstanceWithoutConstructor();
    }

    public function testLatestMajorConstraint(): void
    {
        $step = $this->step();
        self::assertSame('^3.10', $step->latestMajorConstraint('3.10.0'));
        self::assertSame('^2.5', $step->latestMajorConstraint('v2.5.1'));
        self::assertNull($step->latestMajorConstraint('dev-main'));
    }

    public function testParseOutdatedDirectSkipsPreambleAndExtractsNameLatest(): void
    {
        $output = <<<'OUT'
        Composer could not detect the root package (keboola/blitzschmiede) version, defaulting to '1.0.0'.
        {
            "installed": [
                {"name": "monolog/monolog", "version": "2.11.0", "latest": "3.10.0"},
                {"name": "symfony/config", "version": "7.0.8", "latest": "8.1.1"}
            ]
        }
        OUT;

        $packages = $this->step()->parseOutdatedDirect($output);

        self::assertCount(2, $packages);
        self::assertSame('monolog/monolog', $packages[0]['name']);
        self::assertSame('3.10.0', $packages[0]['latest']);
    }

    public function testParseOutdatedDirectReturnsEmptyWithoutJson(): void
    {
        self::assertSame([], $this->step()->parseOutdatedDirect('no json here'));
    }

    public function testResolveTargetsExcludesFamilyOwnedAndTransitivePackages(): void
    {
        $composer = ComposerJson::fromString(<<<'JSON'
        {
            "require": { "guzzlehttp/guzzle": "^6.5", "monolog/monolog": "^2.1" },
            "require-dev": { "phpunit/phpunit": "^9.5", "symfony/dotenv": "^6.2" }
        }
        JSON);

        $packages = [
            ['name' => 'guzzlehttp/guzzle', 'latest' => '7.10.0'], // unowned, direct → bump
            ['name' => 'monolog/monolog', 'latest' => '3.10.0'],   // owned (the monolog step) → skip
            ['name' => 'phpunit/phpunit', 'latest' => '13.2.1'],   // owned (phpunit/) → skip
            ['name' => 'symfony/dotenv', 'latest' => '8.1.0'],     // owned (symfony/) → skip
            ['name' => 'some/transitive', 'latest' => '5.0.0'],    // not in composer.json → skip
        ];

        $targets = $this->step()->resolveTargets($composer, $packages);

        self::assertArrayHasKey('guzzlehttp/guzzle', $targets);
        self::assertSame('require', $targets['guzzlehttp/guzzle']['section']);
        self::assertSame('^7.10', $targets['guzzlehttp/guzzle']['constraint']);
        self::assertArrayNotHasKey('monolog/monolog', $targets);
        self::assertArrayNotHasKey('phpunit/phpunit', $targets);
        self::assertArrayNotHasKey('symfony/dotenv', $targets);
        self::assertArrayNotHasKey('some/transitive', $targets);
    }

    public function testResolveTargetsSkipsTargetsThatWouldLowerTheFloor(): void
    {
        $composer = ComposerJson::fromString(<<<'JSON'
        {
            "require": { "microsoft/azure-storage-table": "^1.1.6", "guzzlehttp/guzzle": "^7.4.5" },
            "require-dev": { "mikey179/vfsstream": "^1.6.12" }
        }
        JSON);

        // `outdated --direct` lists abandoned packages even when they are up to date, and lists
        // minor-only updates; "^X.Y" from such a "latest" sits below a patch-pinned floor.
        $packages = [
            ['name' => 'microsoft/azure-storage-table', 'latest' => '1.1.6'],
            ['name' => 'mikey179/vfsstream', 'latest' => '1.6.12'],
            ['name' => 'guzzlehttp/guzzle', 'latest' => '7.10.0'],
        ];

        $targets = $this->step()->resolveTargets($composer, $packages);

        self::assertSame(['guzzlehttp/guzzle'], array_keys($targets));
        self::assertSame('^7.10', $targets['guzzlehttp/guzzle']['constraint']);
    }
}
