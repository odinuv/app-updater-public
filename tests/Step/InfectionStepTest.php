<?php

declare(strict_types=1);

namespace App\Tests\Step;

use App\Step\InfectionStep;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;

final class InfectionStepTest extends TestCase
{
    private function step(): InfectionStep
    {
        // Pure methods under test don't touch the constructor dependencies.
        return (new ReflectionClass(InfectionStep::class))->newInstanceWithoutConstructor();
    }

    public function testInfectionConstraintsStepsMinorsForZeroX(): void
    {
        $candidates = $this->step()->infectionConstraints('0.34.0', '^0.26');

        self::assertSame('^0.34', $candidates[0]);
        self::assertSame('^0.27', $candidates[array_key_last($candidates)]);
        self::assertContains('^0.30', $candidates);
        // Never proposes the current minor or lower.
        self::assertNotContains('^0.26', $candidates);
    }

    public function testInfectionConstraintsEmptyWhenAlreadyAtLatest(): void
    {
        self::assertSame([], $this->step()->infectionConstraints('0.26.0', '^0.26'));
    }

    public function testInfectionConstraintsHandlesNullCurrent(): void
    {
        $candidates = $this->step()->infectionConstraints('0.29.0', null);

        // No current floor: every minor from the latest down to 0.1.
        self::assertSame('^0.29', $candidates[0]);
        self::assertSame('^0.1', $candidates[array_key_last($candidates)]);
        self::assertCount(29, $candidates);
    }

    public function testParseLatestStableVersionPicksHighestStable(): void
    {
        $method = new ReflectionMethod(InfectionStep::class, 'parseLatestStableVersion');
        $output = "name     : infection/infection\nversions : * 0.34.0, 0.33.0, 0.29.0, 0.27.0, 0.26.21\n";
        self::assertSame('0.34.0', $method->invoke($this->step(), $output));
    }

    public function testParseLatestStableVersionIgnoresPrereleases(): void
    {
        $method = new ReflectionMethod(InfectionStep::class, 'parseLatestStableVersion');
        $output = "versions : 0.35.0-alpha1, 0.34.0, 0.33.0\n";
        self::assertSame('0.34.0', $method->invoke($this->step(), $output));
    }
}
