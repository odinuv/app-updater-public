<?php

declare(strict_types=1);

namespace App\Tests\Agent;

use App\Agent\CodeFixerAgent;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;

final class CodeFixerAgentPromptTest extends TestCase
{
    /** @param list<array{diff_hunk: string, reason: string, recorded_at: string}> $rejections */
    private function section(array $rejections): string
    {
        $instance = (new ReflectionClass(CodeFixerAgent::class))->newInstanceWithoutConstructor();
        $method = new ReflectionMethod(CodeFixerAgent::class, 'buildRejectionsSection');
        $result = $method->invoke($instance, $rejections);
        assert(is_string($result));
        return $result;
    }

    public function testEmptyRejectionsProduceNoSection(): void
    {
        self::assertSame('', $this->section([]));
    }

    public function testRejectionSectionNamesTheReason(): void
    {
        $section = $this->section([
            [
                'diff_hunk' => "-        return \$x ?? [];\n+        return \$x;",
                'reason' => 'verifier',
                'recorded_at' => '2026-09-21 10:00:00',
            ],
        ]);

        self::assertStringContainsString('Previously rejected', $section);
        self::assertStringContainsString('verifier', $section);
        self::assertStringContainsString('?? []', $section);
    }
}
