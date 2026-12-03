<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Support\FixMemory;
use PHPUnit\Framework\TestCase;

final class FixMemoryTest extends TestCase
{
    private string $dir = '';

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/fix-memory-' . uniqid('', true);
    }

    protected function tearDown(): void
    {
        foreach ((array) glob($this->dir . '/*/*.json') as $f) {
            if (is_string($f)) {
                @unlink($f);
            }
        }
        foreach ((array) glob($this->dir . '/*.json') as $f) {
            if (is_string($f)) {
                @unlink($f);
            }
        }
        foreach ((array) glob($this->dir . '/*', GLOB_ONLYDIR) as $d) {
            if (is_string($d)) {
                @rmdir($d);
            }
        }
        @rmdir($this->dir);
    }

    public function testRecordsASmallExample(): void
    {
        $memory = new FixMemory($this->dir);
        $memory->recordFix('argument.type', "-        return \$x;\n+        return (int) \$x;");

        self::assertCount(1, $memory->getExamples('argument.type'));
    }

    public function testSkipsAnOversizedExample(): void
    {
        $memory = new FixMemory($this->dir);
        $memory->recordFix('argument.type', '+' . str_repeat('x', FixMemory::MAX_EXAMPLE_BYTES));

        self::assertSame([], $memory->getExamples('argument.type'));
    }

    public function testRecordsARejectionWithItsReason(): void
    {
        $memory = new FixMemory($this->dir);
        $memory->recordRejection('argument.type', "-        return \$x ?? [];\n+        return \$x;", 'verifier');

        $rejections = $memory->getRejections('argument.type');
        self::assertCount(1, $rejections);
        self::assertSame('verifier', $rejections[0]['reason']);
        self::assertStringContainsString('?? []', $rejections[0]['diff_hunk']);
    }

    public function testRejectionsAreCappedAtThreeNewest(): void
    {
        $memory = new FixMemory($this->dir);
        foreach (['a', 'b', 'c', 'd'] as $marker) {
            $memory->recordRejection('return.type', '+' . $marker, 'tests');
        }

        $rejections = $memory->getRejections('return.type');
        self::assertCount(3, $rejections);
        self::assertSame('+d', $rejections[2]['diff_hunk']);
    }

    public function testRejectionsAreSeparateFromAcceptedExamples(): void
    {
        $memory = new FixMemory($this->dir);
        $memory->recordFix('return.type', '+good');
        $memory->recordRejection('return.type', '+bad', 'phpstan');

        self::assertCount(1, $memory->getExamples('return.type'));
        self::assertCount(1, $memory->getRejections('return.type'));
    }
}
