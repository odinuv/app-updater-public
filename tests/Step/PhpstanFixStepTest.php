<?php

declare(strict_types=1);

namespace App\Tests\Step;

use App\Step\PhpstanFixStep;
use App\Support\DiffHunkSplitter;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;

final class PhpstanFixStepTest extends TestCase
{
    private function step(): PhpstanFixStep
    {
        return (new ReflectionClass(PhpstanFixStep::class))->newInstanceWithoutConstructor();
    }

    public function testGroupsEntriesByPathPreservingOrder(): void
    {
        $grouped = $this->step()->groupEntriesByPath([
            ['message' => '#a#', 'count' => 1, 'path' => 'tests/OneTest.php'],
            ['message' => '#b#', 'count' => 2, 'path' => 'tests/TwoTest.php'],
            ['message' => '#c#', 'count' => 1, 'path' => 'tests/OneTest.php'],
        ]);

        self::assertSame(['tests/OneTest.php', 'tests/TwoTest.php'], array_keys($grouped));
        self::assertCount(2, $grouped['tests/OneTest.php']);
    }

    public function testBatchGateRequiresAStrictDecrease(): void
    {
        $step = $this->step();

        self::assertTrue($step->batchGatePassed(5, 2));
        self::assertFalse($step->batchGatePassed(5, 5), 'trading one error for another must not pass');
        self::assertFalse($step->batchGatePassed(5, 7));
    }

    public function testPerErrorGateKeepsTodaysLooserPair(): void
    {
        $step = $this->step();

        // matching decreased, total unchanged: accepted.
        self::assertTrue($step->perErrorGatePassed(1, 0, 2, 2));
        // matching unchanged: no progress.
        self::assertFalse($step->perErrorGatePassed(1, 1, 2, 2));
        // matching decreased but the file got worse overall.
        self::assertFalse($step->perErrorGatePassed(1, 0, 2, 3));
    }

    public function testAFixNamingAMissingClassIsRejected(): void
    {
        $mixed = ['line' => 63, 'message' => 'Cannot call get() on mixed.', 'identifier' => 'method.nonObject'];
        $unknown = ['line' => 64, 'message' => 'Unknown class Foo.', 'identifier' => 'class.notFound'];
        $other = ['line' => 70, 'message' => 'Expects string, mixed given.', 'identifier' => 'argument.type'];

        // Totals stay flat, so the count gates alone would accept this trade.
        self::assertTrue(PhpstanFixStep::introducesUnknownClass([$mixed, $other], [$unknown, $other]));
        // One that was already there is not the fix's doing.
        self::assertFalse(PhpstanFixStep::introducesUnknownClass([$mixed, $unknown], [$unknown]));
    }

    public function testBatchModeIsNotWorthwhileForASingleErrorFile(): void
    {
        $step = $this->step();

        // One error: the batch call and the per-error call are the same request, so a batch pass
        // only buys a second full verification chain for an identical attempt.
        self::assertFalse($step->batchModeWorthwhile(1));
        // Two or more: one call and one chain replace N of each — the point of the mode.
        self::assertTrue($step->batchModeWorthwhile(2));
        self::assertTrue($step->batchModeWorthwhile(9));
    }

    /**
     * The producer/consumer contract for fix memory, end to end: the real diff the step builds fed
     * to the real splitter. DiffHunkSplitterTest covers the splitter against a hand-authored diff,
     * which is how a headerless `buildUnifiedDiff()` (UnifiedDiffOutputBuilder defaults to
     * `addLineNumbers: false`, emitting a bare `@@ @@`) went unnoticed: the splitter matched no
     * hunks and every memory write in the step became a silent no-op. Needs no docker, no mocks
     * and no API calls.
     */
    public function testStepDiffIsSplitByIdentifierWithOldFileLineNumbers(): void
    {
        $lines = ['<?php'];
        for ($i = 2; $i <= 24; $i++) {
            $lines[] = "// line {$i}";
        }
        $original = implode("\n", $lines) . "\n";

        // Two edits far enough apart to land in separate hunks (3 lines of context each side).
        $fixed = $lines;
        $fixed[4] = '$a = (string) $first; // line 5 fixed';
        $fixed[19] = '$b = (int) $second; // line 20 fixed';
        $new = implode("\n", $fixed) . "\n";

        $method = new ReflectionMethod(PhpstanFixStep::class, 'buildUnifiedDiff');
        $diff = $method->invoke($this->step(), $original, $new);
        self::assertIsString($diff);

        // Without line-numbered headers the splitter has nothing to parse.
        self::assertMatchesRegularExpression(
            '/^@@ -\d+(?:,\d+)? \+\d+(?:,\d+)? @@/m',
            $diff,
            'buildUnifiedDiff() must emit line-numbered hunk headers or DiffHunkSplitter sees no hunks',
        );

        // The keys are the pre-fix probe's line numbers, which is the space $diff's old-file
        // ranges live in.
        $byIdentifier = DiffHunkSplitter::splitByIdentifier($diff, [
            5 => 'argument.type',
            20 => 'return.type',
        ]);

        self::assertSame(['argument.type', 'return.type'], array_keys($byIdentifier));
        self::assertStringContainsString('+$a = (string) $first;', $byIdentifier['argument.type']);
        self::assertStringNotContainsString('$b = (int) $second;', $byIdentifier['argument.type']);
        self::assertStringContainsString('+$b = (int) $second;', $byIdentifier['return.type']);
        self::assertStringNotContainsString('$a = (string) $first;', $byIdentifier['return.type']);
    }

    /**
     * Only a *Test.php under tests/ is a phpunit target. tests/console-application.php and
     * tests/object-manager.php are PHPStan loaders: running them through phpunit fails with "Class
     * console-application cannot be found", which rejected every correct fix to them in every
     * check block of the 2026-09-27 run.
     */
    public function testOnlyTestCaseFilesUnderTestsAreTheirOwnPhpunitTarget(): void
    {
        $workDir = sys_get_temp_dir() . '/phpstan-fix-step-' . bin2hex(random_bytes(4));
        mkdir($workDir . '/tests/Foo', 0777, true);
        touch($workDir . '/tests/Foo/BarTest.php');

        try {
            $step = $this->step();

            $resolve = fn (string $path): array => $step->resolveAffectedTestFiles($workDir, $path);

            self::assertSame(['tests/Foo/BarTest.php'], $resolve('tests/Foo/BarTest.php'));
            self::assertSame([], $resolve('tests/console-application.php'));
            self::assertSame([], $resolve('tests/bootstrap.php'));
            self::assertSame([], $resolve('tests/Foo/BarTestCase.php'));
            self::assertSame(['tests/Foo/BarTest.php'], $resolve('src/Foo/Bar.php'));
            self::assertSame([], $resolve('src/Foo/Baz.php'));
        } finally {
            unlink($workDir . '/tests/Foo/BarTest.php');
            rmdir($workDir . '/tests/Foo');
            rmdir($workDir . '/tests');
            rmdir($workDir);
        }
    }

    public function testRuntimeBugErrorsAreTaggedForTheFixerAndTheVerifier(): void
    {
        $text = $this->step()->formatJsonErrors([
            [
                'line' => 45,
                'message' => 'Property $attributes type mapping mismatch.',
                'identifier' => 'doctrine.columnType',
            ],
            ['line' => 90, 'message' => 'Return type has no value type.', 'identifier' => 'missingType.iterableValue'],
        ]);

        self::assertSame(
            "Line 45: Property \$attributes type mapping mismatch. [doctrine.columnType] [runtime bug]\n"
            . 'Line 90: Return type has no value type. [missingType.iterableValue]',
            $text,
        );
    }
}
