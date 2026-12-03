<?php

declare(strict_types=1);

namespace App\Tests\Agent;

use App\Agent\CodeFixerAgent;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;

final class FileContentExtractionTest extends TestCase
{
    private function extract(string $raw): string
    {
        $instance = (new ReflectionClass(CodeFixerAgent::class))->newInstanceWithoutConstructor();
        $method = new ReflectionMethod(CodeFixerAgent::class, 'extractPhpContent');
        $result = $method->invoke($instance, $raw);
        self::assertIsString($result);
        return $result;
    }

    public function testUnchangedFileKeepsItsTrailingNewline(): void
    {
        $compose = "services:\n  dev:\n    build: .\nvolumes:\n  mysql_data:\n";

        self::assertSame($compose, $this->extract($compose));
        self::assertSame($compose, $this->extract("```yaml\n" . $compose . "```\n"));
    }

    public function testExtraBlankLinesCollapseToOneNewline(): void
    {
        self::assertSame("<?php\n\necho 1;\n", $this->extract("\n<?php\n\necho 1;\n\n\n"));
    }

    public function testEmptyAnswerStaysEmpty(): void
    {
        self::assertSame('', $this->extract("  \n"));
    }
}
