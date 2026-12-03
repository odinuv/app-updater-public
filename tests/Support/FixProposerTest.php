<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Support\FixProposer;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use RuntimeException;

final class FixProposerTest extends TestCase
{
    private const string ORIGINAL = "<?php\n\n\$a = 1;\n";

    private function propose(callable $fixer): ?string
    {
        return (new FixProposer(new NullLogger()))->propose('Test', self::ORIGINAL, $fixer, []);
    }

    public function testAcceptsChangedValidPhp(): void
    {
        self::assertSame("<?php\n\n\$a = 2;\n", $this->propose(fn (): string => "<?php\n\n\$a = 2;\n"));
    }

    public function testRestoresADroppedFinalNewline(): void
    {
        self::assertSame("<?php\n\n\$a = 2;\n", $this->propose(fn (): string => "<?php\n\n\$a = 2;"));
    }

    public function testAnUnchangedAnswerIsUnusableEvenWithoutItsFinalNewline(): void
    {
        self::assertNull($this->propose(fn (): string => "<?php\n\n\$a = 1;"));
    }

    public function testRejectsUnusableAnswers(): void
    {
        self::assertNull($this->propose(fn (): string => ''));
        self::assertNull($this->propose(fn (): string => "Here is the fix:\n<?php\n\$a = 2;\n"));
        self::assertNull($this->propose(fn (): string => "<?php\n\n\$a = ;\n"));
    }

    public function testAThrowingFixerYieldsNull(): void
    {
        self::assertNull($this->propose(fn (): string => throw new RuntimeException('429')));
    }
}
