<?php

declare(strict_types=1);

namespace App\Tests\Agent;

use App\Agent\CodeFixerAgent;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;

final class VerdictParsingTest extends TestCase
{
    private function parse(string $raw): bool
    {
        $instance = (new ReflectionClass(CodeFixerAgent::class))->newInstanceWithoutConstructor();
        $method = new ReflectionMethod(CodeFixerAgent::class, 'parseVerdict');
        return (bool) $method->invoke($instance, $raw);
    }

    public function testRejectVerdictReturnsFalse(): void
    {
        self::assertFalse($this->parse("VERDICT: REJECT\nREASON: drops the ?? [] default"));
    }

    public function testAcceptVerdictReturnsTrue(): void
    {
        self::assertTrue($this->parse("VERDICT: ACCEPT\nREASON: type-only change"));
    }

    public function testUnparseableFailsOpen(): void
    {
        self::assertTrue($this->parse('the model rambled without a verdict'));
    }
}
