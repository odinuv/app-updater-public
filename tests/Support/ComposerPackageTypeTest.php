<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Support\ComposerPackageType;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class ComposerPackageTypeTest extends TestCase
{
    /** @return iterable<string, array{array<string, mixed>, bool}> */
    public static function types(): iterable
    {
        yield 'library'         => [['type' => 'library'], true];
        yield 'symfony-bundle'  => [['type' => 'symfony-bundle'], true];
        yield 'project'         => [['type' => 'project'], false];
        yield 'missing (composer default)' => [['name' => 'keboola/x'], true];
    }

    /** @param array<string, mixed> $composer */
    #[DataProvider('types')]
    public function testClassifies(array $composer, bool $isLibrary): void
    {
        self::assertSame($isLibrary, ComposerPackageType::isLibrary($composer));
    }

    public function testUnknownTypeIsRejected(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('"metapackage"');
        ComposerPackageType::isLibrary(['type' => 'metapackage']);
    }

    public function testEmptyTypeIsRejected(): void
    {
        $this->expectException(RuntimeException::class);
        ComposerPackageType::isLibrary(['type' => '']);
    }
}
