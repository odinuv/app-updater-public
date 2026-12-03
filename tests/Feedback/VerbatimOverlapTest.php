<?php

declare(strict_types=1);

namespace App\Tests\Feedback;

use App\Feedback\VerbatimOverlap;
use PHPUnit\Framework\TestCase;

final class VerbatimOverlapTest extends TestCase
{
    private const string SECRET = 'the quarterly ledger reconciler drops every third invoice when '
        . 'the tenant switches currency midway';

    /**
     * @param list<array{label: string, text: string}> $sources
     * @return list<string>
     */
    private static function find(string $output, array $sources): array
    {
        return VerbatimOverlap::find([['label' => 'src/A.php', 'text' => $output]], $sources);
    }

    public function testCopiedRunOfMinimumLengthIsFound(): void
    {
        $copy = substr(self::SECRET, 17, VerbatimOverlap::MIN_RUN);

        $v = self::find('// note: ' . $copy . ' (general)', [['label' => 'comment 7', 'text' => self::SECRET]]);

        self::assertSame(['verbatim text from comment 7 in src/A.php'], $v);
    }

    public function testNearMissUnderThresholdPasses(): void
    {
        $copy = substr(self::SECRET, 17, VerbatimOverlap::MIN_RUN - 1);

        self::assertSame([], self::find('// ' . $copy . ' //', [['label' => 'comment 7', 'text' => self::SECRET]]));
    }

    public function testEveryOffsetIsCaught(): void
    {
        $source = ['label' => 'comment 7', 'text' => self::SECRET];
        for ($start = 0; $start + VerbatimOverlap::MIN_RUN <= strlen(self::SECRET); $start++) {
            $copy = substr(self::SECRET, $start, VerbatimOverlap::MIN_RUN);
            self::assertCount(1, self::find('x ' . $copy . ' y', [$source]), 'offset ' . $start);
        }
    }

    public function testCaseAndWhitespaceAreNormalised(): void
    {
        $copy = strtoupper(str_replace(' ', "\n   \t", substr(self::SECRET, 0, 70)));

        self::assertCount(1, self::find($copy, [['label' => 'comment 7', 'text' => self::SECRET]]));
    }

    public function testMessageNamesSourceNotText(): void
    {
        $v = VerbatimOverlap::find(
            [['label' => 'session output', 'text' => self::SECRET]],
            [['label' => 'target diff', 'text' => self::SECRET]],
        );

        self::assertSame(['verbatim text from target diff in session output'], $v);
        self::assertStringNotContainsString('ledger', implode(' ', $v));
    }

    public function testAddedBlocksSkipHeadersAndSplitOnContext(): void
    {
        $diff = "diff --git a/x b/x\n--- a/x\n+++ b/x\n@@ -1,2 +1,4 @@\n+one\n+two\n keep\n++++ plus\n";

        self::assertSame(["one\ntwo", '+++ plus'], VerbatimOverlap::addedBlocks($diff));
    }

    public function testHunkTextDropsHeaderAndMarkers(): void
    {
        self::assertSame("a\nb\nc", VerbatimOverlap::hunkText("@@ -1,2 +1,2 @@\n a\n-b\n+c"));
    }
}
