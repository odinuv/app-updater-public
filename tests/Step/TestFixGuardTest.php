<?php

declare(strict_types=1);

namespace App\Tests\Step;

use App\Step\TestFixGuard;
use PHPUnit\Framework\TestCase;

final class TestFixGuardTest extends TestCase
{
    private const string ORIGINAL = <<<'PHP'
        <?php

        final class FooTest extends TestCase
        {
            public function testOne(): void
            {
                $repo = $this->createMock(Repo::class);
                $repo->expects(self::once())->method('save')
                    ->with(self::callback(fn (iterable $items): bool => [...$items] === []));
                self::assertSame(1, run($repo));
            }

            #[Test]
            public function itWorks(): void
            {
                $this->expectException(RuntimeException::class);
                run(null);
            }
        }
        PHP;

    public function testAcceptsAFixThatKeepsWhatTheTestsCheck(): void
    {
        $fixed = str_replace(
            'fn (iterable $items): bool => [...$items] === []',
            'function (iterable $items) use (&$seen): bool { $seen ??= [...$items]; return $seen === []; }',
            self::ORIGINAL,
        );

        self::assertSame([], TestFixGuard::violations(self::ORIGINAL, $fixed));
    }

    public function testRejectsARemovedTest(): void
    {
        $fixed = (string) preg_replace('/    #\[Test\].*?\n    }\n/s', '', self::ORIGINAL);

        self::assertContains(
            'Test methods were removed; keep every test.',
            TestFixGuard::violations(self::ORIGINAL, $fixed),
        );
    }

    public function testRejectsASkippedTest(): void
    {
        $fixed = str_replace(
            '$this->expectException(RuntimeException::class);',
            "\$this->markTestSkipped('PHPUnit 11');\n        \$this->expectException(RuntimeException::class);",
            self::ORIGINAL,
        );

        self::assertContains(
            'Tests were skipped or marked incomplete; fix them instead.',
            TestFixGuard::violations(self::ORIGINAL, $fixed),
        );
    }

    public function testRejectsARemovedAssertion(): void
    {
        $fixed = str_replace("        self::assertSame(1, run(\$repo));\n", "        run(\$repo);\n", self::ORIGINAL);

        self::assertContains(
            'Assertions or expectations were removed; keep what each test checks.',
            TestFixGuard::violations(self::ORIGINAL, $fixed),
        );
    }
}
