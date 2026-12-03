<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Support\RuntimeBugIdentifiers;
use PHPUnit\Framework\TestCase;

final class RuntimeBugIdentifiersTest extends TestCase
{
    private string $path = '';

    protected function tearDown(): void
    {
        if ($this->path !== '') {
            @unlink($this->path);
        }
    }

    public function testListsOnlyRuntimeBugEntriesOfTheBaseline(): void
    {
        $this->path = sys_get_temp_dir() . '/baseline-' . bin2hex(random_bytes(6)) . '.neon';
        file_put_contents($this->path, <<<'NEON'
parameters:
    ignoreErrors:
        -
            message: '#^Property App\\Entity\\Variable\:\:\$attributes type mapping mismatch#'
            identifier: doctrine.columnType
            count: 1
            path: src/Entity/Variable.php
        -
            message: '#^Method App\\Foo\:\:bar\(\) return type has no value type#'
            identifier: missingType.iterableValue
            count: 3
            path: src/Foo.php
        -
            message: '#^Method App\\Baz\:\:qux\(\) invoked with 1 parameter, 2 required\.$#'
            identifier: arguments.count
            count: 2
            path: src/Baz.php
NEON);

        self::assertSame([
            'doctrine.columnType src/Entity/Variable.php (×1)',
            'arguments.count src/Baz.php (×2)',
        ], RuntimeBugIdentifiers::inBaseline($this->path));
    }

    public function testNoBaselineMeansNothingToReport(): void
    {
        self::assertSame([], RuntimeBugIdentifiers::inBaseline(sys_get_temp_dir() . '/does-not-exist.neon'));
    }
}
