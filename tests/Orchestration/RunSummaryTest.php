<?php

declare(strict_types=1);

namespace App\Tests\Orchestration;

use App\Orchestration\RunArtifacts;
use App\Orchestration\RunSummary;
use PHPUnit\Framework\TestCase;

final class RunSummaryTest extends TestCase
{
    private string $dir = '';

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/run-summary-' . uniqid('', true);
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        foreach (['run.json', 'state.json'] as $f) {
            @unlink($this->dir . '/' . $f);
        }
        @rmdir($this->dir);
    }

    /** @return array<string, mixed> */
    private function selection(?int $parentPr = null): array
    {
        return [
            'repo'       => 'keboola/walzwerk',
            'unitPath'   => 'libs/blitzschmiede',
            'slug'       => 'walzwerk-blitzschmiede',
            'baseBranch' => 'main',
            'parentPr'   => $parentPr,
        ];
    }

    private function writeRun(string $status, ?string $failedStep = null): void
    {
        file_put_contents($this->dir . '/run.json', (string) json_encode([
            'status'      => $status,
            'failed_step' => $failedStep,
            'failed_note' => 'SECRET target output',
            'duration_s'  => 3725.0,
            'cost_usd'    => 1.234,
        ]));
        file_put_contents($this->dir . '/state.json', (string) json_encode(['checkpoints' => [
            self::checkpoint('tests-check', 'Success', 61.0),
            self::checkpoint('symfony', 'BuildFailed', 12.5),
        ]]));
    }

    /** @return array<string, mixed> */
    private static function checkpoint(string $step, string $status, float $duration): array
    {
        return [
            'step'          => $step,
            'status'        => $status,
            'duration_s'    => $duration,
            'commit_before' => 'a',
            'commit_after'  => 'a',
        ];
    }

    public function testRendersTargetOutcomeStepsAndRun(): void
    {
        $this->writeRun('halted', 'symfony');
        $md = RunSummary::render(
            $this->selection(42),
            RunArtifacts::load($this->dir),
            ['outcome' => 'partial', 'prUrl' => 'https://github.com/keboola/walzwerk/pull/7'],
            false,
        );

        self::assertStringContainsString('keboola/walzwerk', $md);
        self::assertStringContainsString('`libs/blitzschmiede`', $md);
        self::assertStringContainsString('stacked on #42', $md);
        self::assertStringContainsString('**partial**', $md);
        self::assertStringContainsString('https://github.com/keboola/walzwerk/pull/7', $md);
        self::assertStringContainsString('Halted at `symfony`', $md);
        self::assertStringContainsString('| symfony | BuildFailed | 13s |', $md);
        self::assertStringContainsString('1h 2m', $md);
        self::assertStringContainsString('$1.23', $md);
        // Halt notes are target data and must not reach the public summary.
        self::assertStringNotContainsString('SECRET', $md);
    }

    public function testRootUnitAndDryRun(): void
    {
        $this->writeRun('completed');
        $selection = ['unitPath' => ''] + $this->selection();
        $openPr    = ['outcome' => 'success', 'prUrl' => null];
        $md        = RunSummary::render($selection, RunArtifacts::load($this->dir), $openPr, true);

        self::assertStringContainsString('repo root', $md);
        self::assertStringContainsString('Dry run', $md);
        self::assertStringNotContainsString('Halted at', $md);
    }

    public function testNoSelection(): void
    {
        $md = RunSummary::render(null, RunArtifacts::load($this->dir), null, false);

        self::assertStringContainsString('No target was selected', $md);
    }

    public function testNoStateMeansNoStepsTable(): void
    {
        $openPr = ['outcome' => 'crashed', 'prUrl' => null];
        $md     = RunSummary::render($this->selection(), RunArtifacts::load($this->dir), $openPr, false);

        self::assertStringContainsString('**crashed**', $md);
        self::assertStringContainsString('No pipeline steps ran', $md);
    }
}
