<?php

declare(strict_types=1);

namespace App\Tests\Step;

use App\Step\ReduceConstraintsStep;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

final class ReduceConstraintsStepTest extends TestCase
{
    private function step(): ReduceConstraintsStep
    {
        return (new ReflectionClass(ReduceConstraintsStep::class))->newInstanceWithoutConstructor();
    }

    public function testReducesThreeMajorsToLastTwo(): void
    {
        $step = $this->step();
        self::assertSame('^6.2|^7.0', $step->reduceToLastTwoMajors('^5.2|^6.2|^7.0'));
        self::assertSame('^2.0|^3.0', $step->reduceToLastTwoMajors('^1.1|^2.0|^3.0'));
    }

    public function testReducesFourMajorsToTopTwoPreservingOrder(): void
    {
        self::assertSame('^7.0|^8.0', $this->step()->reduceToLastTwoMajors('^5.2|^6.2|^7.0|^8.0'));
    }

    public function testLeavesTwoOrFewerMajorsUntouched(): void
    {
        $step = $this->step();
        self::assertSame('^6.2|^7.0', $step->reduceToLastTwoMajors('^6.2|^7.0'));
        self::assertSame('^7.0', $step->reduceToLastTwoMajors('^7.0'));
        // Two alternatives, same major → one distinct major → unchanged.
        self::assertSame('^7.0|^7.4', $step->reduceToLastTwoMajors('^7.0|^7.4'));
    }

    public function testLeavesConstraintWithUnparseableAlternativeUntouched(): void
    {
        $step = $this->step();
        self::assertSame('^1.0|^2.0|dev-main', $step->reduceToLastTwoMajors('^1.0|^2.0|dev-main'));
        self::assertSame('*', $step->reduceToLastTwoMajors('*'));
    }

    public function testHandlesTildeAndRangeForms(): void
    {
        $step = $this->step();
        self::assertSame('~6.0|~7.0', $step->reduceToLastTwoMajors('~5.0|~6.0|~7.0'));
        self::assertSame('^9.0|^10.0', $step->reduceToLastTwoMajors('^8.0|^9.0|^10.0'));
    }
}
