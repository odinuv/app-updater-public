<?php

declare(strict_types=1);

namespace App\Tests\Step;

use App\Step\PhpUnitNoticesFixStep;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;

final class PhpUnitNoticesFixStepTest extends TestCase
{
    private function toRelativePath(string $workDir, string $absolutePath): string
    {
        $instance = (new ReflectionClass(PhpUnitNoticesFixStep::class))->newInstanceWithoutConstructor();
        $method = new ReflectionMethod(PhpUnitNoticesFixStep::class, 'toRelativePath');
        $result = $method->invoke($instance, $workDir, $absolutePath);
        return is_string($result) ? $result : '';
    }

    private function phpunitRunHasFailures(string $output): bool
    {
        $instance = (new ReflectionClass(PhpUnitNoticesFixStep::class))->newInstanceWithoutConstructor();
        $method = new ReflectionMethod(PhpUnitNoticesFixStep::class, 'phpunitRunHasFailures');
        return (bool) $method->invoke($instance, $output);
    }

    public function testDetectsRealFailuresInColouredSummary(): void
    {
        // The exact coloured summary shape PHPUnit 12 emits — a mock-expectation mismatch is a
        // Failure (not an Error), so this must be caught (the bug: outputHasErrors missed it).
        $out = "\u{1b}[37;41mTests: 497\u{1b}[0m\u{1b}[37;41m, Assertions: 5464\u{1b}[0m"
            . "\u{1b}[37;41m, Failures: 2\u{1b}[0m\u{1b}[37;41m, Deprecations: 6\u{1b}[0m.";
        self::assertTrue($this->phpunitRunHasFailures($out));
    }

    public function testDetectsErrors(): void
    {
        self::assertTrue($this->phpunitRunHasFailures('Tests: 10, Errors: 1.'));
    }

    public function testIgnoresNoticesAndDeprecationsOnly(): void
    {
        // A clean run that only triggered notices/deprecations must NOT count as failing —
        // otherwise the notices-fix loop would wrongly revert files it should hand to the LLM.
        self::assertFalse($this->phpunitRunHasFailures(
            'Tests: 10, Assertions: 40, Failures: 0, Errors: 0, PHPUnit Notices: 7, Deprecations: 3.',
        ));
    }

    public function testDetectsFatalAndTypeErrors(): void
    {
        self::assertTrue($this->phpunitRunHasFailures('PHP Fatal error:  Uncaught TypeError: ...'));
    }

    public function testStripsWorkDirPrefixAndLeadingSeparators(): void
    {
        $rel = $this->toRelativePath('/code', '/code/tests/Foo/BarTest.php');
        self::assertSame('tests/Foo/BarTest.php', $rel);
    }

    public function testAlreadyRelativeForwardSlashPathUnchanged(): void
    {
        $rel = $this->toRelativePath('/code', '/code/src/Foo.php');
        self::assertSame('src/Foo.php', $rel);
    }
}
