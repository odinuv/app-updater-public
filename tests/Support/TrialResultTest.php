<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Support\ComposerOutcome;
use App\Support\ComposerRunResult;
use App\Support\ShellResult;
use App\Support\TrialResult;
use PHPUnit\Framework\TestCase;

final class TrialResultTest extends TestCase
{
    public function testResolvedCarriesLabelAndResult(): void
    {
        $run = new ComposerRunResult(ComposerOutcome::Success, new ShellResult(0, 'ok'));
        $r = TrialResult::resolved('^5.0', $run);

        self::assertTrue($r->resolved);
        self::assertSame('^5.0', $r->label);
        self::assertSame($run, $r->result);
        self::assertSame([], $r->failedTrials);
    }

    public function testExhaustedCarriesFailedTrials(): void
    {
        $failed = [['label' => '^5.0', 'outcome' => 'Conflict', 'detail' => 'requires X']];
        $r = TrialResult::exhausted($failed);

        self::assertFalse($r->resolved);
        self::assertNull($r->label);
        self::assertNull($r->result);
        self::assertSame($failed, $r->failedTrials);
    }
}
