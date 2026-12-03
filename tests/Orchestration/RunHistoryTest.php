<?php

declare(strict_types=1);

namespace App\Tests\Orchestration;

use App\Orchestration\RunHistory;
use App\Orchestration\UpgradeUnit;
use PHPUnit\Framework\TestCase;

final class RunHistoryTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/run-history-' . bin2hex(random_bytes(4));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/*') ?: [] as $f) {
            unlink($f);
        }
        rmdir($this->dir);
    }

    private function unit(string $slug = 'platform-libraries-alpha'): UpgradeUnit
    {
        return new UpgradeUnit(
            'keboola/platform-libraries',
            'platform-libraries',
            'https://x/y.git',
            'main',
            'libs/alpha',
            $slug,
        );
    }

    public function testMissingFileIsEmpty(): void
    {
        self::assertSame([], RunHistory::load($this->dir . '/nope.json')->units());
    }

    public function testInvalidJsonIsEmpty(): void
    {
        file_put_contents($this->dir . '/h.json', '{not json');
        self::assertSame([], RunHistory::load($this->dir . '/h.json')->units());

        file_put_contents($this->dir . '/h.json', '{"version":1,"units":{"a":"str","b":{"repo":1}}}');
        self::assertSame([], RunHistory::load($this->dir . '/h.json')->units());
    }

    public function testAttemptThenOutcomeRoundTrip(): void
    {
        $h = new RunHistory();
        self::assertNull($h->lastAttemptAt('platform-libraries-alpha'));
        $h->recordAttempt($this->unit(), '2026-10-04T10:00:00+00:00');
        $h->recordOutcome('platform-libraries-alpha', 'pr-opened', 'https://github.com/a/b/pull/1', 1.25, 300);
        $path = $this->dir . '/h.json';
        $h->save($path);

        $loaded = RunHistory::load($path);
        self::assertSame($h->units(), $loaded->units());
        self::assertSame('2026-10-04T10:00:00+00:00', $loaded->lastAttemptAt('platform-libraries-alpha'));
        self::assertSame([
            'platform-libraries-alpha' => [
                'repo' => 'keboola/platform-libraries',
                'unitPath' => 'libs/alpha',
                'lastAttemptAt' => '2026-10-04T10:00:00+00:00',
                'lastOutcome' => 'pr-opened',
                'lastPrUrl' => 'https://github.com/a/b/pull/1',
                'lastCostUsd' => 1.25,
                'lastDurationSec' => 300,
            ],
        ], $loaded->units());
        self::assertFileDoesNotExist($path . '.tmp');
    }

    public function testPruneDropsUnknownSlugs(): void
    {
        $h = new RunHistory();
        $h->recordAttempt($this->unit('a'), '2026-10-04T10:00:00+00:00');
        $h->recordAttempt($this->unit('b'), '2026-10-04T10:00:00+00:00');
        $h->prune(['b']);

        self::assertSame(['b'], array_keys($h->units()));
    }

    public function testRecordOutcomeForUnknownSlugCreatesEntry(): void
    {
        $h = new RunHistory();
        $h->recordOutcome('ghost', 'failed', null, 0.5, 10);

        $units = $h->units();
        self::assertSame('', $units['ghost']['repo']);
        self::assertSame('', $units['ghost']['unitPath']);
        self::assertNull($units['ghost']['lastAttemptAt']);
        self::assertSame('failed', $units['ghost']['lastOutcome']);
    }
}
