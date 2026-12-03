<?php

declare(strict_types=1);

namespace App\Tests\Log;

use App\Log\RunReport;
use PHPUnit\Framework\TestCase;

final class RunReportTest extends TestCase
{
    public function testAddFlakyTestsAggregatesCounts(): void
    {
        $r = new RunReport();
        $r->addFlakyTests(['A::t1', 'A::t1', 'B::t2']);
        $r->addFlakyTests(['A::t1']);

        self::assertSame(['A::t1' => 3, 'B::t2' => 1], $r->getFlakyTests());
    }

    public function testFlakyTestsEmptyByDefault(): void
    {
        self::assertSame([], (new RunReport())->getFlakyTests());
    }

    public function testOutdatedOutputRoundTrips(): void
    {
        $r = new RunReport();
        self::assertNull($r->getOutdatedOutput());
        $r->setOutdatedOutput("pkg/a  1.0  2.0\n");
        self::assertSame("pkg/a  1.0  2.0\n", $r->getOutdatedOutput());
    }
}
