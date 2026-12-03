<?php

declare(strict_types=1);

namespace App\Tests\Orchestration;

use App\Orchestration\RunOutcome;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class RunOutcomeTest extends TestCase
{
    /** @param ?array<string, mixed> $runJson */
    #[DataProvider('cases')]
    public function testDecide(
        ?array $runJson,
        bool $stateExists,
        int $commits,
        string $outcome,
        bool $openPr,
        bool $draft,
    ): void {
        $decided = RunOutcome::decide($runJson, $stateExists, $commits);

        self::assertSame($outcome, $decided->outcome);
        self::assertSame($openPr, $decided->openPr);
        self::assertSame($draft, $decided->draft);
    }

    /** @return iterable<string, array{?array<string, mixed>, bool, int, string, bool, bool}> */
    public static function cases(): iterable
    {
        yield 'no run.json' => [null, true, 3, RunOutcome::CRASHED, false, false];
        yield 'no state.json' => [['status' => 'completed'], false, 3, RunOutcome::CRASHED, false, false];
        yield 'running with commits' => [['status' => 'running'], true, 2, RunOutcome::TIMEOUT, true, true];
        yield 'running without commits' => [['status' => 'running'], true, 0, RunOutcome::TIMEOUT, false, true];
        yield 'halted with commits' => [['status' => 'halted'], true, 2, RunOutcome::PARTIAL, true, true];
        yield 'halted without commits' => [['status' => 'halted'], true, 0, RunOutcome::FAILED, false, false];
        yield 'completed with commits' => [['status' => 'completed'], true, 2, RunOutcome::SUCCESS, true, false];
        yield 'completed without commits' => [['status' => 'completed'], true, 0, RunOutcome::NO_CHANGES, false, false];
        yield 'unknown status' => [['status' => 'weird'], true, 2, RunOutcome::CRASHED, false, false];
        yield 'missing status' => [[], true, 2, RunOutcome::CRASHED, false, false];
    }
}
