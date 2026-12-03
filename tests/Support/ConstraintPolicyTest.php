<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Support\ConstraintPolicy;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class ConstraintPolicyTest extends TestCase
{
    public function testAcceptsSinglePipeCompound(): void
    {
        // Composer treats a single `|` as OR (deprecated but valid); SymfonyStep writes it.
        $this->expectNotToPerformAssertions();
        ConstraintPolicy::validateFormat('^6.2|^8.0');
        ConstraintPolicy::validateFormat('^5.2|^6.2|^7.0|^8.0');
    }

    public function testAcceptsDoublePipeCompound(): void
    {
        $this->expectNotToPerformAssertions();
        ConstraintPolicy::validateFormat('^6.2 || ^8.0');
        ConstraintPolicy::validateFormat('^2.0||^3.0');
    }

    public function testAcceptsSingleForms(): void
    {
        $this->expectNotToPerformAssertions();
        ConstraintPolicy::validateFormat('^7.4');
        ConstraintPolicy::validateFormat('~6.2.1');
        ConstraintPolicy::validateFormat('1.2.3');
    }

    public function testRejectsBareNumberInCompound(): void
    {
        $this->expectException(InvalidArgumentException::class);
        // A single bad alternative fails the whole constraint.
        ConstraintPolicy::validateFormat('^6.2|7.4');
    }

    public function testRejectsBareNumber(): void
    {
        $this->expectException(InvalidArgumentException::class);
        ConstraintPolicy::validateFormat('7.4');
    }

    public function testRejectsWildcard(): void
    {
        $this->expectException(InvalidArgumentException::class);
        ConstraintPolicy::validateFormat('7.4.*');
    }

    public function testMonotonicAcrossSinglePipeCompound(): void
    {
        // Floor of the compound is the lowest alternative (6.2.0), so appending ^8.0 to an
        // existing ^6.2 does not lower the floor.
        self::assertTrue(ConstraintPolicy::isMonotonic('^6.2', '^6.2|^8.0'));
        // Dropping the low major raises the floor — still monotonic.
        self::assertTrue(ConstraintPolicy::isMonotonic('^5.2|^6.2|^7.0', '^6.2|^7.0'));
    }

    public function testRejectsFloorLowering(): void
    {
        self::assertFalse(ConstraintPolicy::isMonotonic('^4.2', '^4.0'));
    }

    public function testCaretConstraintForLatestUsesMajorFloorForStableMajors(): void
    {
        self::assertSame('^3.0', ConstraintPolicy::caretConstraintForLatest('3.4.1'));
        self::assertSame('^10.0', ConstraintPolicy::caretConstraintForLatest('v10.2.0'));
    }

    public function testCaretConstraintForLatestUsesMinorFloorForZeroMajor(): void
    {
        // The regression: a 0.x package must not collapse to "^0.0" (floor 0.0.0), which
        // loosens almost any real 0.x floor and is rejected by the monotonicity rule.
        $constraint = ConstraintPolicy::caretConstraintForLatest('0.2.5');
        self::assertSame('^0.2', $constraint);
        // And the produced constraint does not lower an existing 0.x floor.
        self::assertTrue(ConstraintPolicy::isMonotonic('^0.2.0', (string) $constraint));
    }

    public function testCaretConstraintForLatestReturnsNullWhenUnparseable(): void
    {
        self::assertNull(ConstraintPolicy::caretConstraintForLatest('dev-main'));
        self::assertNull(ConstraintPolicy::caretConstraintForLatest('7'));
    }
}
