<?php

declare(strict_types=1);

namespace App\Tests\Log;

use App\Log\RunStatusWriter;
use PHPUnit\Framework\TestCase;

final class RunStatusWriterTest extends TestCase
{
    private string $dir = '';

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/run-status-' . uniqid('', true);
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        @unlink($this->dir . '/run.json');
        @unlink($this->dir . '/run.json.tmp');
        @rmdir($this->dir);
    }

    /** @return array<string, mixed> */
    private function read(): array
    {
        $data = json_decode((string) file_get_contents($this->dir . '/run.json'), true);
        self::assertIsArray($data);
        /** @var array<string, mixed> $data */
        return $data;
    }

    public function testInitWritesRunningStatus(): void
    {
        $writer = new RunStatusWriter();
        $writer->init($this->dir, 'r1');

        $data = $this->read();
        self::assertSame('r1', $data['run_id']);
        self::assertSame('running', $data['status']);
        self::assertNull($data['ended_at']);
    }

    public function testFinishRecordsHaltCostAndOutdated(): void
    {
        $writer = new RunStatusWriter();
        $writer->init($this->dir, 'r1');
        $writer->finish(
            'halted',
            'symfony',
            'build failed',
            1.25,
            ['commit' => ['input' => 10, 'output' => 2, 'thinking' => 0, 'calls' => 1]],
            'pkg 1.0 2.0',
        );

        $data = $this->read();
        self::assertSame('halted', $data['status']);
        self::assertSame('symfony', $data['failed_step']);
        self::assertSame('build failed', $data['failed_note']);
        self::assertSame(1.25, $data['cost_usd']);
        self::assertSame('pkg 1.0 2.0', $data['composer_outdated']);
        self::assertIsString($data['ended_at']);
        self::assertIsNumeric($data['duration_s']);
    }

    public function testFinishSurvivesInvalidUtf8InNote(): void
    {
        $writer = new RunStatusWriter();
        $writer->init($this->dir, 'r1');
        $writer->finish('halted', 'symfony', 'bad ' . hex2bin('B1') . ' note', 0.0, [], null);

        $data = $this->read();
        self::assertSame('halted', $data['status']);
        self::assertIsString($data['failed_note']);
    }

    public function testFinishWithoutInitIsNoop(): void
    {
        (new RunStatusWriter())->finish('completed', null, null, 0.0, [], null);
        self::assertFileDoesNotExist($this->dir . '/run.json');
    }

    public function testFinishRecordsFindings(): void
    {
        $writer = new RunStatusWriter();
        $writer->init($this->dir, 'r1');
        $writer->finish('completed', null, null, 0.0, [], null, ['a/b 2.0.0 → 1.0.0 (downgrade)'], ['x']);

        $data = $this->read();
        self::assertSame(['a/b 2.0.0 → 1.0.0 (downgrade)'], $data['lock_anomalies']);
        self::assertSame(['x'], $data['runtime_bugs']);
    }
}
