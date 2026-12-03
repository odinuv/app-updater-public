<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Support\PhpUnitFailureReport;
use PHPUnit\Framework\TestCase;

final class PhpUnitFailureReportTest extends TestCase
{
    public function testIgnoresAnsiColour(): void
    {
        $output = "\e[37;41mThere was 1 failure:\e[0m\n\n1) A\\BTest::testX\nboom\n\n\e[37;41mFAILURES!\e[0m\n";

        self::assertSame(['A\BTest' => ["1) A\\BTest::testX\nboom"]], PhpUnitFailureReport::byClass($output));
    }

    public function testIncludesPhpUnitErrorsButNotRunnerWarnings(): void
    {
        // PHPUnit 11 reports an invalid data provider under its own "PHPUnit error" heading.
        $output = <<<'OUT'
        There was 1 PHPUnit error:

        1) A\BTest::testX
        The data provider specified for A\BTest::testX is invalid
        Data Provider method A\BTest::provider() is not static

        /code/tests/BTest.php:20

        --

        There was 1 PHPUnit test runner warning:

        1) No tests found in class "A\BTest".

        ERRORS!
        OUT;

        self::assertSame(
            [
                'A\BTest' => [
                    "1) A\\BTest::testX\nThe data provider specified for A\\BTest::testX is invalid\n"
                    . "Data Provider method A\\BTest::provider() is not static\n\n/code/tests/BTest.php:20",
                ],
            ],
            PhpUnitFailureReport::byClass($output),
        );
    }

    public function testHasFailuresWhenAnInvalidDataProviderLeavesNoTestsToRun(): void
    {
        // A file whose only provider is invalid runs nothing, so there is no "Errors: N" totals line.
        $output = "There was 1 PHPUnit error:\n\n"
            . "1) A\\BTest::testX\n"
            . "Data Provider method A\\BTest::provider() is not static\n\n--\n\n"
            . "There was 1 PHPUnit test runner warning:\n\n"
            . "1) No tests found in class \"A\\BTest\".\n\n"
            . "No tests executed!\n";

        self::assertTrue(PhpUnitFailureReport::hasFailures($output));
    }

    public function testDeclaredClass(): void
    {
        $php = "<?php\n\ndeclare(strict_types=1);\n\nnamespace App\\Tests\\Credits;\n\n"
            . "use PHPUnit\\Framework\\TestCase;\n\nfinal class CalculatorTest extends TestCase\n{\n}\n";

        self::assertSame('App\Tests\Credits\CalculatorTest', PhpUnitFailureReport::declaredClass($php));
        self::assertNull(PhpUnitFailureReport::declaredClass("<?php\n\nfunction helper(): void\n{\n}\n"));
    }
}
