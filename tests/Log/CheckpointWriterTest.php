<?php

declare(strict_types=1);

namespace App\Tests\Log;

use App\Log\CheckpointWriter;
use PHPUnit\Framework\TestCase;

final class CheckpointWriterTest extends TestCase
{
    private string $dir = '';

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/checkpoint-' . uniqid('', true);
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        @unlink($this->dir . '/state.json');
        @unlink($this->dir . '/state.json.tmp');
        @rmdir($this->dir);
    }

    public function testRecordSurvivesInvalidUtf8InNote(): void
    {
        $writer = new CheckpointWriter();
        $writer->init($this->dir, '/work', 'r1');
        $writer->record('symfony', 'build-failed', 'a', 'b', null, [], [], 1.0, 'bad ' . hex2bin('B1') . ' note');

        $data = json_decode((string) file_get_contents($this->dir . '/state.json'), true);
        self::assertIsArray($data);
        self::assertIsArray($data['checkpoints']);
        self::assertCount(1, $data['checkpoints']);
        self::assertIsArray($data['checkpoints'][0]);
        self::assertSame('symfony', $data['checkpoints'][0]['step']);
        self::assertSame("bad \u{FFFD} note", $data['checkpoints'][0]['note']);
    }
}
