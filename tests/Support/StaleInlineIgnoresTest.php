<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Support\StaleInlineIgnores;
use PHPUnit\Framework\TestCase;

final class StaleInlineIgnoresTest extends TestCase
{
    public function testDropsTrailingIgnoreLine(): void
    {
        $php = "<?php\n\nreturn \$this->encryptor->encryptGeneric(\$data); // @phpstan-ignore-line\n";

        self::assertSame(
            "<?php\n\nreturn \$this->encryptor->encryptGeneric(\$data);\n",
            StaleInlineIgnores::remove($php, 3, null),
        );
    }

    public function testDeletesStandaloneIgnoreNextLineAboveTarget(): void
    {
        $php = "<?php\n    // @phpstan-ignore-next-line because reasons\n    \$a = 1;\n";

        self::assertSame("<?php\n    \$a = 1;\n", StaleInlineIgnores::remove($php, 3, null));
    }

    public function testDeletesIgnoreNextLineInsideMultiLineDocblock(): void
    {
        $php = "<?php\n/**\n * Something.\n * @phpstan-ignore-next-line\n */\n\$a = 1;\n";

        // The docblock's -next-line targets the line right after the comment line, i.e. ` */`.
        self::assertSame("<?php\n/**\n * Something.\n */\n\$a = 1;\n", StaleInlineIgnores::remove($php, 5, null));
    }

    public function testDropsOnlyTheUnmatchedIdentifier(): void
    {
        $php = "<?php\n\$a = f(); // @phpstan-ignore argument.type, return.type (legacy)\n";

        self::assertSame(
            "<?php\n\$a = f(); // @phpstan-ignore return.type (legacy)\n",
            StaleInlineIgnores::remove($php, 2, 'argument.type'),
        );
    }

    public function testDropsWholeIdentifierCommentWhenListEmpties(): void
    {
        $php = "<?php\n    /** @phpstan-ignore argument.type */\n    \$a = f();\n";

        self::assertSame("<?php\n    \$a = f();\n", StaleInlineIgnores::remove($php, 3, 'argument.type'));
    }

    public function testLeavesContentAloneWhenNoCommentFound(): void
    {
        $php = "<?php\n\$a = 1;\n\$b = 2;\n";

        self::assertSame($php, StaleInlineIgnores::remove($php, 3, null));
        self::assertSame($php, StaleInlineIgnores::remove($php, 3, 'argument.type'));
    }

    public function testRemoveAllWorksBottomUpSoDeletionsDontShiftLines(): void
    {
        $php = "<?php\n// @phpstan-ignore-next-line\n\$a = 1;\n// @phpstan-ignore-next-line\n\$b = 2;\n";

        self::assertSame(
            "<?php\n\$a = 1;\n\$b = 2;\n",
            StaleInlineIgnores::removeAll($php, [
                ['line' => 3, 'identifier' => null],
                ['line' => 5, 'identifier' => null],
            ]),
        );
    }
}
