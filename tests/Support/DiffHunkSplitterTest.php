<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Support\DiffHunkSplitter;
use PHPUnit\Framework\TestCase;

final class DiffHunkSplitterTest extends TestCase
{
    private const string DIFF = <<<'DIFF'
--- original
+++ fixed
@@ -8,7 +8,8 @@
     public function getName(): string
     {
-        return $this->data['name'];
+        /** @var string $name */
+        $name = $this->data['name'];
+        return $name;
     }
@@ -40,6 +41,6 @@
     public function getAll(): array
     {
-        return $this->items;
+        return array_values($this->items);
     }
DIFF;

    public function testAttributesEachHunkToTheIdentifierOnItsOldLine(): void
    {
        $result = DiffHunkSplitter::splitByIdentifier(self::DIFF, [10 => 'offsetAccess.notFound', 42 => 'return.type']);

        self::assertSame(['offsetAccess.notFound', 'return.type'], array_keys($result));
        self::assertStringContainsString('@var string $name', $result['offsetAccess.notFound']);
        self::assertStringContainsString('array_values', $result['return.type']);
    }

    public function testDropsAHunkWithNoErrorLineInIt(): void
    {
        $result = DiffHunkSplitter::splitByIdentifier(self::DIFF, [42 => 'return.type']);

        self::assertSame(['return.type'], array_keys($result));
    }

    public function testMergesTwoHunksSharingAnIdentifier(): void
    {
        $result = DiffHunkSplitter::splitByIdentifier(self::DIFF, [10 => 'return.type', 42 => 'return.type']);

        self::assertCount(1, $result);
        self::assertStringContainsString('@var string $name', $result['return.type']);
        self::assertStringContainsString('array_values', $result['return.type']);
    }

    public function testLowestLineWinsWhenTwoErrorsShareAHunk(): void
    {
        $result = DiffHunkSplitter::splitByIdentifier(self::DIFF, [11 => 'return.type', 10 => 'offsetAccess.notFound']);

        self::assertSame(['offsetAccess.notFound'], array_keys($result));
    }

    public function testEmptyDiffYieldsNothing(): void
    {
        self::assertSame([], DiffHunkSplitter::splitByIdentifier('', [10 => 'return.type']));
    }
}
