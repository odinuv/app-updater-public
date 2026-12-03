<?php

declare(strict_types=1);

namespace App\Tests\Step;

use App\Step\AbstractStep;
use App\Step\CodingStandardStep;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use ReflectionClass;
use ReflectionMethod;
use ReflectionProperty;

final class CodingStandardStepTest extends TestCase
{
    public function testPhpcbf4LeavingIssuesIsNotAFailure(): void
    {
        // Bitmask: 1 fixable, 2 non-fixable issues remain — the LLM loop's work, not a broken run.
        self::assertFalse(CodingStandardStep::phpcbfFailed(0, 4));
        self::assertFalse(CodingStandardStep::phpcbfFailed(1, 4));
        self::assertFalse(CodingStandardStep::phpcbfFailed(2, 4));
        self::assertFalse(CodingStandardStep::phpcbfFailed(3, 4));
        // A file failed to fix, or phpcbf itself errored.
        self::assertTrue(CodingStandardStep::phpcbfFailed(4, 4));
        self::assertTrue(CodingStandardStep::phpcbfFailed(6, 4));
        self::assertTrue(CodingStandardStep::phpcbfFailed(16, 4));
    }

    public function testPhpcbf3KeepsItsOwnCodes(): void
    {
        // 1 is "fixed something"; 2 a failed fix and 3 an error.
        self::assertFalse(CodingStandardStep::phpcbfFailed(0, 3));
        self::assertFalse(CodingStandardStep::phpcbfFailed(1, 3));
        self::assertTrue(CodingStandardStep::phpcbfFailed(2, 3));
        self::assertTrue(CodingStandardStep::phpcbfFailed(3, 3));
    }

    public function testScopeGuardAcceptsWrappingTheReportedLine(): void
    {
        $old = $this->classWithLongConstructor();
        $new = str_replace(
            "    public function __construct(private readonly Foo \$foo, private readonly Bar \$bar)\n    {\n",
            "    public function __construct(\n        private readonly Foo \$foo,\n"
            . "        private readonly Bar \$bar,\n    ) {\n",
            $old,
        );
        self::assertNotSame($old, $new);

        self::assertTrue($this->isOuterContentPreserved($old, $new, [5]));
    }

    private function classWithLongConstructor(): string
    {
        return "<?php\n\nclass Foo\n{\n"
            . "    public function __construct(private readonly Foo \$foo, private readonly Bar \$bar)\n"
            . "    {\n    }\n\n"
            . "    public static function constraints(): array\n    {\n        return [\n"
            . "            'a' => 1,\n            'b' => 2,\n            'c' => 3,\n"
            . "            new Assert\\NotBlank(),\n"
            . "            new Assert\\DateTime(DATE_ATOM),\n        ];\n    }\n}\n";
    }

    /** @param list<int> $violationLines */
    private function isOuterContentPreserved(string $old, string $new, array $violationLines): bool
    {
        $step = (new ReflectionClass(CodingStandardStep::class))->newInstanceWithoutConstructor();
        (new ReflectionProperty(AbstractStep::class, 'logger'))->setValue($step, new NullLogger());

        return (bool) (new ReflectionMethod(CodingStandardStep::class, 'isOuterContentPreserved'))
            ->invoke($step, $old, $new, $violationLines);
    }
}
