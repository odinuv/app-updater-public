<?php

declare(strict_types=1);

namespace App\Tests\Orchestration;

use App\Orchestration\StepRow;
use PHPUnit\Framework\TestCase;

final class StepRowTest extends TestCase
{
    public function testFromStateSkipsMalformedCheckpoints(): void
    {
        $rows = StepRow::fromState(['checkpoints' => [
            ['step' => 'a', 'status' => 'success', 'commit_before' => 'x', 'commit_after' => 'y', 'duration_s' => 2.5],
            'junk',
            ['status' => 'no step'],
        ]]);

        self::assertEquals([new StepRow('a', 'success', 2.5, 'y', 'x')], $rows);
        self::assertSame([], StepRow::fromState([]));
    }
}
