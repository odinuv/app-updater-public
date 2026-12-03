<?php

declare(strict_types=1);

namespace App\Tests\Step;

use App\Step\PhpUnitStep;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;

final class PhpUnitStepTest extends TestCase
{
    private function migrate(string $content, int $targetMajor): string
    {
        $instance = (new ReflectionClass(PhpUnitStep::class))->newInstanceWithoutConstructor();
        $method = new ReflectionMethod(PhpUnitStep::class, 'migrateRootAttributes');
        $result = $method->invoke($instance, $content, $targetMajor);
        return is_string($result) ? $result : '';
    }

    public function testDetectsMissingCoverageDriverRunnerWarning(): void
    {
        $xdebugOff = "There was 1 PHPUnit test runner warning:\n\n1) XDEBUG_MODE=coverage (environment variable)"
            . " or xdebug.mode=coverage (PHP configuration setting) has to be set\n\nOK, but there were issues!";

        self::assertTrue(PhpUnitStep::missingCoverageDriver($xdebugOff));
        self::assertTrue(PhpUnitStep::missingCoverageDriver('1) No code coverage driver available'));
        self::assertFalse(PhpUnitStep::missingCoverageDriver("There was 1 failure:\n1) FooTest::testBar"));
    }

    public function testStripsCoverageReportOptionsFromPhpunitScripts(): void
    {
        $scripts = [
            'tests'   => 'phpunit --coverage-clover ./build/logs/clover.xml',
            'phpunit' => ['phpunit --coverage-text --coverage-html=build/html --testsuite unit'],
            'ci'      => ['@composer validate', '@tests --coverage-xml build/xml'],
            'build'   => ['@phpcs', '@tests'],
        ];

        $stripped = PhpUnitStep::stripCoverageOptions($scripts, 'tests');

        self::assertSame([
            'tests'   => 'phpunit',
            // Not the script that runs the suite: left alone.
            'phpunit' => ['phpunit --coverage-text --coverage-html=build/html --testsuite unit'],
            'ci'      => ['@composer validate', '@tests'],
            'build'   => ['@phpcs', '@tests'],
        ], $stripped);
    }

    public function testRenamesAbstractTestClassesPhpunitWouldWarnAbout(): void
    {
        $dir = sys_get_temp_dir() . '/pus-' . bin2hex(random_bytes(6));
        mkdir($dir . '/tests/State', 0777, true);
        $files = [
            'tests/BaseControllerTest.php' => "<?php\nabstract class BaseControllerTest extends TestCase\n{\n}\n",
            'tests/HealthCheckTest.php'    => "<?php\nuse App\\Tests\\BaseControllerTest;\n"
                . "final class HealthCheckTest extends BaseControllerTest\n{\n}\n",
            // Its TestCase name is taken: left alone.
            'tests/State/BaseTest.php'     => "<?php\nabstract class BaseTest\n{\n}\n",
            'tests/State/BaseTestCase.php' => "<?php\nabstract class BaseTestCase\n{\n}\n",
        ];
        foreach ($files as $rel => $php) {
            file_put_contents("{$dir}/{$rel}", $php);
        }
        file_put_contents("{$dir}/phpstan-baseline.neon", "path: tests/BaseControllerTest.php\n");

        try {
            $renamed = PhpUnitStep::renameAbstractTestClasses(
                $dir,
                array_map(static fn (string $rel): string => "{$dir}/{$rel}", array_keys($files)),
            );

            self::assertSame(['BaseControllerTest' => 'BaseControllerTestCase'], $renamed);
            self::assertFileDoesNotExist("{$dir}/tests/BaseControllerTest.php");
            self::assertStringContainsString(
                'abstract class BaseControllerTestCase extends',
                (string) file_get_contents("{$dir}/tests/BaseControllerTestCase.php"),
            );
            self::assertStringContainsString(
                "use App\\Tests\\BaseControllerTestCase;\nfinal class HealthCheckTest extends BaseControllerTestCase",
                (string) file_get_contents("{$dir}/tests/HealthCheckTest.php"),
            );
            self::assertSame(
                "path: tests/BaseControllerTestCase.php\n",
                file_get_contents("{$dir}/phpstan-baseline.neon"),
            );
            self::assertFileExists("{$dir}/tests/State/BaseTest.php");
        } finally {
            exec('rm -rf ' . escapeshellarg($dir));
        }
    }

    public function testRemovesAttributesPhpunit10Removed(): void
    {
        $xml = '<phpunit backupGlobals="false"'
            . ' convertErrorsToExceptions="true"'
            . ' convertNoticesToExceptions="true"'
            . ' convertWarningsToExceptions="true"'
            . ' cacheResultFile="/tmp/phpunit.result.cache"'
            . ' stopOnFailure="false">';

        $out = $this->migrate($xml, 13);

        self::assertStringNotContainsString('convertErrorsToExceptions', $out);
        self::assertStringNotContainsString('convertNoticesToExceptions', $out);
        self::assertStringNotContainsString('convertWarningsToExceptions', $out);
        self::assertStringNotContainsString('cacheResultFile', $out);
        // Untouched attributes survive.
        self::assertStringContainsString('backupGlobals="false"', $out);
        self::assertStringContainsString('stopOnFailure="false"', $out);
    }

    public function testRenamesBackupStaticAttributesPreservingValue(): void
    {
        $xml = '<phpunit backupStaticAttributes="true" colors="true">';

        $out = $this->migrate($xml, 13);

        self::assertStringNotContainsString('backupStaticAttributes', $out);
        self::assertStringContainsString('backupStaticProperties="true"', $out);
    }

    public function testLeavesConfigUntouchedBelowPhpunit10(): void
    {
        $xml = '<phpunit convertErrorsToExceptions="true" backupStaticAttributes="false">';

        $out = $this->migrate($xml, 9);

        self::assertSame($xml, $out);
    }

    private function removeListeners(string $content, int $targetMajor): string
    {
        $instance = (new ReflectionClass(PhpUnitStep::class))->newInstanceWithoutConstructor();
        $method = new ReflectionMethod(PhpUnitStep::class, 'removeListenersElement');
        $result = $method->invoke($instance, $content, $targetMajor);
        return is_string($result) ? $result : '';
    }

    public function testRemovesListenersElementForPhpunit10(): void
    {
        // PHPUnit 10 dropped <listeners> from the schema — a leftover block fails validation and
        // makes PHPUnit exit non-zero. SymfonyTestsListener is auto-registered by phpunit-bridge.
        $xml = "<phpunit>\n"
            . "  <testsuites><testsuite name=\"T\"><directory>tests</directory></testsuite></testsuites>\n"
            . "  <listeners>\n"
            . "    <listener class=\"Symfony\\Bridge\\PhpUnit\\SymfonyTestsListener\" />\n"
            . "  </listeners>\n"
            . "</phpunit>\n";

        $out = $this->removeListeners($xml, 11);

        self::assertStringNotContainsString('<listeners>', $out);
        self::assertStringNotContainsString('SymfonyTestsListener', $out);
        // Surrounding config preserved.
        self::assertStringContainsString('<testsuite name="T">', $out);
    }

    public function testLeavesListenersUntouchedBelowPhpunit10(): void
    {
        $xml = "<phpunit>\n  <listeners>\n    <listener class=\"X\" />\n  </listeners>\n</phpunit>\n";
        self::assertSame($xml, $this->removeListeners($xml, 9));
    }

    private function stripExcludeGlobs(string $content, int $targetMajor): string
    {
        $instance = (new ReflectionClass(PhpUnitStep::class))->newInstanceWithoutConstructor();
        $method = new ReflectionMethod(PhpUnitStep::class, 'stripTestsuiteExcludeGlobs');
        $result = $method->invoke($instance, $content, $targetMajor);
        return is_string($result) ? $result : '';
    }

    public function testStripsTrailingGlobFromTestsuiteExcludesForPhpunit10(): void
    {
        // on PHPUnit 13 `tests/Functional/*` still let a file sitting
        // directly in tests/Functional into the catch-all suite — a duplicate-suite runner warning.
        $xml = "<testsuite name=\"Uncategorized Tests\">\n"
            . "    <directory>tests</directory>\n"
            . "    <exclude>tests/Unit/*</exclude>\n"
            . "    <exclude>tests/Functional/*</exclude>\n"
            . "    <exclude>tests/fixtures</exclude>\n"
            . "</testsuite>\n";

        $out = $this->stripExcludeGlobs($xml, 13);

        self::assertStringContainsString('<exclude>tests/Unit</exclude>', $out);
        self::assertStringContainsString('<exclude>tests/Functional</exclude>', $out);
        self::assertStringContainsString('<exclude>tests/fixtures</exclude>', $out);
        self::assertStringNotContainsString('/*', $out);
    }

    public function testLeavesTestsuiteExcludeGlobsBelowPhpunit10(): void
    {
        $xml = "<testsuite name=\"T\"><exclude>tests/Unit/*</exclude></testsuite>\n";
        self::assertSame($xml, $this->stripExcludeGlobs($xml, 9));
    }

    private function moveSource(string $content): string
    {
        $instance = (new ReflectionClass(PhpUnitStep::class))->newInstanceWithoutConstructor();
        $method = new ReflectionMethod(PhpUnitStep::class, 'moveSourceAfterTestsuites');
        $result = $method->invoke($instance, $content);
        return is_string($result) ? $result : '';
    }

    public function testMovesSourceAfterTestsuiteForPhpunit10Order(): void
    {
        // <source> before <testsuite> is what the in-place coverage->source swap leaves; the
        // PHPUnit 10 XSD requires it after (infection validates against the schema strictly).
        $xml = "<phpunit>\n"
            . "  <source><include><directory>src</directory></include></source>\n"
            . "  <testsuite name=\"Tests\"><directory>tests/</directory></testsuite>\n"
            . "</phpunit>\n";

        $out = $this->moveSource($xml);

        $srcPos = strpos($out, '<source>');
        $tsClose = strpos($out, '</testsuite>');
        self::assertNotFalse($srcPos);
        self::assertNotFalse($tsClose);
        self::assertGreaterThan($tsClose, $srcPos, '<source> must come after the testsuite block');
        // Content preserved.
        self::assertStringContainsString('<directory>src</directory>', $out);
    }

    public function testLeavesSourceAlreadyAfterTestsuiteUntouched(): void
    {
        $xml = "<phpunit>\n"
            . "  <testsuite name=\"Tests\"><directory>tests/</directory></testsuite>\n"
            . "  <source><include><directory>src</directory></include></source>\n"
            . "</phpunit>\n";

        self::assertSame($xml, $this->moveSource($xml));
    }

    public function testMoveSourceNoOpWithoutSource(): void
    {
        $xml = "<phpunit>\n  <testsuite name=\"Tests\"><directory>tests/</directory></testsuite>\n</phpunit>\n";
        self::assertSame($xml, $this->moveSource($xml));
    }

    public function testPhpunitSchemaVersionUsesSourceCapableMinorForTen(): void
    {
        $instance = (new ReflectionClass(PhpUnitStep::class))->newInstanceWithoutConstructor();
        $method = new ReflectionMethod(PhpUnitStep::class, 'phpunitSchemaVersion');

        // <source> exists only from the 10.1 schema; 10.0 would make infection reject the config.
        self::assertSame('10.5', $method->invoke($instance, 10));
        self::assertSame('11.0', $method->invoke($instance, 11));
        self::assertSame('12.0', $method->invoke($instance, 12));
    }

    public function testCreateMockToStubLeavesMethodDeclarationsAlone(): void
    {
        $instance = (new ReflectionClass(PhpUnitStep::class))->newInstanceWithoutConstructor();
        $method = new ReflectionMethod(PhpUnitStep::class, 'migrateCreateMockToStub');

        // A non-static createStub() declaration clashes with TestCase's static one and fatals.
        $trait = "trait T\n{\n"
            . "    abstract protected function createMock(string \$className): MockObject;\n\n"
            . "    protected function fake(): void\n    {\n"
            . "        \$a = \$this->createMock(A::class);\n"
            . "        \$b = self::createMock(B::class);\n"
            . "    }\n}\n";

        self::assertSame(
            "trait T\n{\n"
            . "    abstract protected function createMock(string \$className): MockObject;\n\n"
            . "    protected function fake(): void\n    {\n"
            . "        \$a = \$this->createStub(A::class);\n"
            . "        \$b = self::createStub(B::class);\n"
            . "    }\n}\n",
            $method->invoke($instance, $trait),
        );
    }
}
