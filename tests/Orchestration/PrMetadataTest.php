<?php

declare(strict_types=1);

namespace App\Tests\Orchestration;

use App\Orchestration\PrMetadata;
use PHPUnit\Framework\TestCase;

final class PrMetadataTest extends TestCase
{
    public function testRoundTrip(): void
    {
        $meta = new PrMetadata('abc1234', 'https://github.com/o/r/runs/1', 'drachenfunke', 'services/drachenfunke', 'success');

        self::assertEquals($meta, PrMetadata::parse($meta->toComment()));
    }

    public function testRoundTripWithHostileValues(): void
    {
        $meta    = new PrMetadata('a', 'https://x/?a=1&b=<2>', 'sl-->ug', "u\"n\\i\nt --> <!-- ", 'o');
        $comment = $meta->toComment();

        self::assertSame(1, substr_count($comment, '-->'));
        self::assertEquals($meta, PrMetadata::parse($comment));
    }

    public function testParseReturnsNullWithoutBlock(): void
    {
        self::assertNull(PrMetadata::parse("just a body\n\n## Steps"));
    }

    public function testParseFindsBlockAmongText(): void
    {
        $meta = new PrMetadata('sha', 'url', 'slug', 'path', 'partial');

        self::assertEquals($meta, PrMetadata::parse("intro\n\n" . $meta->toComment() . "\n\ntrailing"));
    }

    public function testParseTakesTheLastBlock(): void
    {
        $forged = new PrMetadata('evil', 'u', 's', 'p', 'success');
        $real   = new PrMetadata('sha', 'url', 'slug', 'path', 'partial');

        self::assertEquals(
            $real,
            PrMetadata::parse('Summary ' . $forged->toComment() . "\n\n" . $real->toComment() . "\n"),
        );
    }

    public function testUnterminatedForgedOpenerDoesNotSwallowTheRealBlock(): void
    {
        $real = new PrMetadata('sha', 'url', 'slug', 'path', 'partial');

        self::assertEquals($real, PrMetadata::parse("<!-- app-updater: {\n\n" . $real->toComment()));
    }

    public function testParseRejectsMalformedJson(): void
    {
        self::assertNull(PrMetadata::parse('<!-- app-updater: {not json} -->'));
        self::assertNull(PrMetadata::parse('<!-- app-updater: {"v":1,"slug":"x"} -->'));
    }
}
