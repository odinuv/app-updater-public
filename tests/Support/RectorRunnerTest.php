<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Support\RectorRunner;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;

final class RectorRunnerTest extends TestCase
{
    /**
     * @return list<string>
     */
    private function specs(string $rectorConstraint, bool $withPhpUnit): array
    {
        $instance = (new ReflectionClass(RectorRunner::class))->newInstanceWithoutConstructor();
        $method = new ReflectionMethod(RectorRunner::class, 'rectorRequireSpecs');
        /** @var list<string> $result */
        $result = $method->invoke($instance, $rectorConstraint, $withPhpUnit);
        return $result;
    }

    public function testCoreOnlySpecs(): void
    {
        self::assertSame(['rector/rector:^2.0'], $this->specs('^2.0', false));
    }

    public function testRector2xDoesNotRequestPhpUnitExtension(): void
    {
        // Rector 2.x bundles the rector-phpunit rules (vendored + conflicts with the standalone
        // package), so PHPUnitSetList is already in core — requesting rector/rector-phpunit on
        // 2.x can never resolve and is unnecessary.
        $specs = $this->specs('^2.0', true);

        self::assertSame(['rector/rector:^2.0'], $specs);
    }

    public function testPhpUnitExtensionUnpinnedForRector1xToo(): void
    {
        $specs = $this->specs('^1.2', true);

        self::assertContains('rector/rector:^1.2', $specs);
        self::assertContains('rector/rector-phpunit:*', $specs);
        self::assertNotContains('rector/rector-phpunit:^1.2', $specs);
    }

    public function testChainsParallelTimeoutOntoTheConfig(): void
    {
        $body = "return RectorConfig::configure()\n    ->withSets([SetList::DEAD_CODE]);\n";

        self::assertSame(
            "return RectorConfig::configure()\n    ->withSets([SetList::DEAD_CODE])"
            . "\n    ->withParallel(timeoutSeconds: 600);\n",
            RectorRunner::withParallelTimeout($body),
        );
    }

    public function testAnErrorNotTiedToAFileFailsTheRun(): void
    {
        $output = '{"totals":{"changed_files":0,"errors":1},"errors":[{"message":"Class \"Foo\" not found"}]}';

        self::assertFalse(RectorRunner::interpretProcess(1, $output)->successful);
    }

    public function testNonZeroExitWithoutAReportFailsTheRun(): void
    {
        $output = 'PHP Fatal error: Allowed memory size exhausted';

        self::assertFalse(RectorRunner::interpretProcess(255, $output)->successful);
    }
}
