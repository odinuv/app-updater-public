<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Support\LockDiff;
use PHPUnit\Framework\TestCase;

final class LockDiffTest extends TestCase
{
    /**
     * @param array<string, string> $versions
     * @param array<string, string> $devVersions
     */
    private static function lock(array $versions, array $devVersions = []): string
    {
        $section = static function (array $v): array {
            $packages = [];
            foreach ($v as $name => $version) {
                $packages[] = ['name' => $name, 'version' => $version];
            }
            return $packages;
        };

        return (string) json_encode(['packages' => $section($versions), 'packages-dev' => $section($devVersions)]);
    }

    public function testFlagsDowngradesTransitiveMajorsAndSymfonyLagBehindTheAnchor(): void
    {
        $before = self::lock([
            'brick/math'                => '0.18.0',
            'symfony/framework-bundle'  => 'v7.4.13',
            'symfony/finder'            => 'v7.4.14',
            'symfony/messenger'         => 'v6.4.39',
        ]);
        $after = self::lock([
            'brick/math'                => '1.0.0',
            'symfony/framework-bundle'  => 'v7.4.20',
            'symfony/finder'            => 'v6.4.47',
            'symfony/messenger'         => 'v7.1.9',
        ]);

        self::assertSame([
            'brick/math 0.18.0 → 1.0.0 (transitive major)',
            'symfony/finder v7.4.14 → v6.4.47 (downgrade)',
            'symfony/messenger v6.4.39 → v7.1.9 (behind symfony/framework-bundle 7.4)',
        ], LockDiff::anomalies($before, $after, ['symfony/framework-bundle', 'symfony/messenger']));
    }

    public function testDirectMajorsAndInRangeMovesAreExpected(): void
    {
        $before = self::lock(
            ['doctrine/orm' => '2.20.0', 'guzzlehttp/guzzle' => '7.15.3'],
            ['phpunit/phpunit' => '9.6.34'],
        );
        $after = self::lock(
            ['doctrine/orm' => '3.7.4', 'guzzlehttp/guzzle' => '7.15.5'],
            ['phpunit/phpunit' => '12.5.0'],
        );

        self::assertSame([], LockDiff::anomalies($before, $after, ['doctrine/orm', 'phpunit/phpunit']));
    }

    public function testZeroMajorMinorIsABreakingBoundaryForTransitives(): void
    {
        $before = self::lock(['google/longrunning' => '0.7.1', 'google/gax' => 'v1.47.0']);
        $after = self::lock(['google/longrunning' => '0.8.5', 'google/gax' => 'v1.51.0']);

        self::assertSame(
            ['google/longrunning 0.7.1 → 0.8.5 (transitive major)'],
            LockDiff::anomalies($before, $after, []),
        );
    }

    public function testIgnoresAddedRemovedAndNonNumericVersions(): void
    {
        $before = self::lock(['symfony/ai-platform' => 'dev-main', 'old/gone' => '1.0.0']);
        $after = self::lock(['symfony/ai-platform' => 'dev-main', 'symfony/polyfill-php86' => 'v1.43.0']);

        self::assertSame([], LockDiff::anomalies($before, $after, []));
    }

    public function testNoAnchorMeansNoLagCheck(): void
    {
        // A library without framework-bundle has nothing to measure a Symfony line against.
        $before = self::lock(['symfony/console' => 'v7.1.0']);
        $after = self::lock(['symfony/console' => 'v7.1.9']);

        self::assertSame([], LockDiff::anomalies($before, $after, ['symfony/console']));
    }
}
