<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Log\RunReport;
use App\Support\EphemeralBuildRetry;
use App\Support\ShellRunner;
use App\Support\StaleBaselinePruner;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use ReflectionMethod;

final class EphemeralBuildRetryFlakyTest extends TestCase
{
    private function retry(): EphemeralBuildRetry
    {
        $projectDir = dirname(__DIR__, 2);
        $shell = new ShellRunner(new NullLogger());
        $pruner = new StaleBaselinePruner($shell);
        return new EphemeralBuildRetry($shell, new NullLogger(), $projectDir, new RunReport(), $pruner);
    }

    /** @return list<string> */
    private function parse(string $output): array
    {
        $m = new ReflectionMethod(EphemeralBuildRetry::class, 'parseFailedTests');
        /** @var list<string> $r */
        $r = $m->invoke($this->retry(), $output);
        return $r;
    }

    public function testCapturesErrorsAndFailuresBlocksAndNormalizesDataset(): void
    {
        $out = "There were 1 error:\n\n"
            . "1) App\\Tests\\A::testErr\n\n"
            . "--\n\n"
            . "There were 2 failures:\n\n"
            . "1) App\\Tests\\B::testForwards@protected-default-branch only with data ([], true)\n"
            . "2) App\\Tests\\C::testPlain\n\n"
            . "FAILURES!\n";

        self::assertSame(
            ['App\\Tests\\A::testErr', 'App\\Tests\\B::testForwards', 'App\\Tests\\C::testPlain'],
            $this->parse($out),
        );
    }

    public function testStripsAnsiColorCodes(): void
    {
        $out = "\x1b[37;41mThere was 1 error:\x1b[0m\n\n1) App\\Tests\\A::testAnsi\n\n\x1b[37;41mERRORS!\x1b[0m\n";
        self::assertSame(['App\\Tests\\A::testAnsi'], $this->parse($out));
    }

    public function testNoFailuresReturnsEmpty(): void
    {
        self::assertSame([], $this->parse("OK (492 tests, 6398 assertions)\n"));
    }
}
