<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Support\NeonFile;
use PHPUnit\Framework\TestCase;

final class NeonFileTest extends TestCase
{
    public function testMergePreservesMissingTypeIterableValueButDropsSpecificIgnores(): void
    {
        $target = NeonFile::fromString(<<<'NEON'
parameters:
    level: max
    paths:
        - src
        - tests
    ignoreErrors:
        - identifier: missingType.iterableValue
        -
            message: '#^Property X\:\:\$y is never read\.$#'
            identifier: property.onlyWritten
            count: 1
            path: src/Foo.php

includes:
    - vendor/phpstan/phpstan-phpunit/extension.neon
NEON);

        $skeleton = NeonFile::fromString(<<<'NEON'
parameters:
    level: max
    paths:
        - src
        - tests

includes:
    - vendor/phpstan/phpstan-phpunit/extension.neon
    - vendor/phpstan/phpstan-symfony/extension.neon
NEON);

        $target->mergeFromSkeleton($skeleton);

        $params = $target->get('parameters');
        self::assertIsArray($params);
        self::assertArrayHasKey('ignoreErrors', $params);
        $errors = $params['ignoreErrors'];
        self::assertIsArray($errors);
        $identifiers = array_column($errors, 'identifier');
        self::assertContains('missingType.iterableValue', $identifiers);
        self::assertNotContains('property.onlyWritten', $identifiers);
    }

    public function testMergeAddsNoIgnoreErrorsWhenNonePreserved(): void
    {
        $target = NeonFile::fromString(<<<'NEON'
parameters:
    level: max
    paths:
        - src
NEON);

        $skeleton = NeonFile::fromString(<<<'NEON'
parameters:
    level: max
    paths:
        - src
        - tests
NEON);

        $target->mergeFromSkeleton($skeleton);

        $params = $target->get('parameters');
        self::assertIsArray($params);
        self::assertArrayNotHasKey('ignoreErrors', $params);
    }

    public function testRemoveBaselineIncludeDropsOnlyTheBaselineEntry(): void
    {
        $neon = NeonFile::fromString(<<<'NEON'
includes:
    - vendor/phpstan/phpstan-phpunit/extension.neon
    - phpstan-baseline.neon
NEON);

        $neon->removeBaselineInclude();

        self::assertSame(['vendor/phpstan/phpstan-phpunit/extension.neon'], $neon->get('includes'));
    }

    public function testRemoveBaselineIncludeDropsIncludesKeyWhenBaselineWasOnlyEntry(): void
    {
        $neon = NeonFile::fromString(<<<'NEON'
includes:
    - phpstan-baseline.neon
NEON);

        $neon->removeBaselineInclude();

        self::assertFalse($neon->has('includes'));
    }

    public function testRemoveBaselineIncludeIsNoOpWhenAbsent(): void
    {
        $neon = NeonFile::fromString(<<<'NEON'
includes:
    - vendor/phpstan/phpstan-phpunit/extension.neon
NEON);

        $neon->removeBaselineInclude();

        self::assertSame(['vendor/phpstan/phpstan-phpunit/extension.neon'], $neon->get('includes'));
    }

    public function testRemoveParametersDropsNamedKeysAndReportsChange(): void
    {
        $neon = NeonFile::fromString(<<<'NEON'
parameters:
    level: max
    checkMissingIterableValueType: false
    checkGenericClassInNonGenericObjectType: false
    paths:
        - src
NEON);

        $removed = $neon->removeParameters([
            'checkMissingIterableValueType',
            'checkGenericClassInNonGenericObjectType',
        ]);

        self::assertTrue($removed);
        /** @var array<string, mixed> $params */
        $params = $neon->get('parameters');
        self::assertArrayNotHasKey('checkMissingIterableValueType', $params);
        self::assertArrayNotHasKey('checkGenericClassInNonGenericObjectType', $params);
        self::assertSame('max', $params['level']);
        self::assertSame(['src'], $params['paths']);
    }

    public function testRemoveParametersIsNoOpWhenKeysAbsent(): void
    {
        $neon = NeonFile::fromString(<<<'NEON'
parameters:
    level: max
NEON);

        self::assertFalse($neon->removeParameters(['checkMissingIterableValueType']));
    }

    public function testWriteDropsNullValuedParameters(): void
    {
        // An empty `ignoreErrors:` decodes to null; it must not re-encode as `ignoreErrors: null`.
        $neon = NeonFile::fromString("parameters:\n    level: max\n    ignoreErrors:\n");
        $path = sys_get_temp_dir() . '/neon-' . bin2hex(random_bytes(6)) . '.neon';

        try {
            $neon->write($path);
            $written = (string) file_get_contents($path);
            self::assertStringNotContainsString('ignoreErrors', $written);
            self::assertStringContainsString('level: max', $written);
        } finally {
            @unlink($path);
        }
    }

    public function testAddIncludeAppendsOnceAndReportsChange(): void
    {
        $neon = NeonFile::fromString("parameters:\n    level: max\n");

        self::assertTrue($neon->addInclude('vendor/phpstan/phpstan-phpunit/extension.neon'));
        self::assertFalse($neon->addInclude('vendor/phpstan/phpstan-phpunit/extension.neon'));

        $includes = $neon->get('includes');
        self::assertSame(['vendor/phpstan/phpstan-phpunit/extension.neon'], $includes);
    }

    public function testWriteUsesSpaceIndentationNeverTabs(): void
    {
        // Input deliberately tab-indented; the written file must come out space-indented.
        $neon = NeonFile::fromString("parameters:\n\tlevel: max\n\tpaths:\n\t\t- src\n");
        $path = sys_get_temp_dir() . '/neon-' . bin2hex(random_bytes(6)) . '.neon';

        try {
            $neon->write($path);
            $written = (string) file_get_contents($path);

            self::assertStringNotContainsString("\t", $written);
            self::assertStringContainsString("\n    level: max", $written);   // 1 level = 4 spaces
            self::assertStringContainsString("\n        - src", $written);     // 2 levels = 8 spaces
        } finally {
            @unlink($path);
        }
    }

    public function testRemoveSpecificIgnoresKeepsOnlyIdentifierOnlyEntries(): void
    {
        $neon = NeonFile::fromString(<<<'NEON'
parameters:
    ignoreErrors:
        - identifier: missingType.iterableValue
        -
            identifiers: [missingType.generics]
            reportUnmatched: false
        - '#^Call to an undefined method#'
        -
            message: '#^Access to an undefined property#'
        -
            identifier: class.notFound
            path: src/ConfigDefinition.php
        -
            identifier: return.type
            paths: [src/A.php, src/B.php]
NEON);

        self::assertTrue($neon->removeSpecificIgnores());

        $params = $neon->get('parameters');
        self::assertIsArray($params);
        self::assertSame([
            ['identifier' => 'missingType.iterableValue'],
            ['identifiers' => ['missingType.generics'], 'reportUnmatched' => false],
        ], $params['ignoreErrors']);
        self::assertFalse($neon->removeSpecificIgnores());
    }

    public function testRemoveSpecificIgnoresDropsTheKeyWhenNothingIsLeft(): void
    {
        $neon = NeonFile::fromString(<<<'NEON'
parameters:
    level: max
    ignoreErrors:
        -
            identifier: method.nonObject
            path: src/ConfigDefinition.php
NEON);

        self::assertTrue($neon->removeSpecificIgnores());

        self::assertSame(['level' => 'max'], $neon->get('parameters'));
    }

    public function testMergeUnionsBlanketIgnoresInsteadOfLettingTheSkeletonReplaceThem(): void
    {
        $target = NeonFile::fromString(<<<'NEON'
parameters:
    ignoreErrors:
        - identifier: missingType.iterableValue
NEON);
        $skeleton = NeonFile::fromString(<<<'NEON'
parameters:
    level: max
    ignoreErrors:
        - identifier: missingType.generics
        -
            identifier: property.onlyWritten
            path: src/Kernel.php
NEON);

        $target->mergeFromSkeleton($skeleton);

        $params = $target->get('parameters');
        self::assertIsArray($params);
        self::assertSame([
            ['identifier' => 'missingType.iterableValue'],
            ['identifier' => 'missingType.generics'],
        ], $params['ignoreErrors']);
    }
}
