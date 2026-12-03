<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Support\TextTail;
use PHPUnit\Framework\TestCase;

final class TextTailTest extends TestCase
{
    public function testShortTextIsUnchanged(): void
    {
        self::assertSame('abc', TextTail::tail('abc', 3));
    }

    public function testLongTextKeepsTheTailWithMarker(): void
    {
        self::assertSame(TextTail::MARKER . "\nefg", TextTail::tail('abcdefg', 3));
    }

    public function testMultibyteIsNotSplit(): void
    {
        self::assertSame(TextTail::MARKER . "\nžšč", TextTail::tail('ěřžšč', 3));
    }
}
