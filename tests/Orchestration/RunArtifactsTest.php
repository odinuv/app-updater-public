<?php

declare(strict_types=1);

namespace App\Tests\Orchestration;

use App\Orchestration\RunArtifacts;
use App\Orchestration\StepRow;
use PHPUnit\Framework\TestCase;

final class RunArtifactsTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/run-artifacts-' . bin2hex(random_bytes(4));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->dir);
    }

    public function testReadsStepsVersionChangesAndRunFacts(): void
    {
        file_put_contents($this->dir . '/state.json', json_encode([
            'header' => ['run_id' => 'r1'],
            'checkpoints' => [
                [
                    'step' => 'phpunit', 'status' => 'success', 'commit_before' => 'aaa', 'commit_after' => 'bbb',
                    'version_changes' => ['phpunit/phpunit' => ['from' => '^9.0', 'to' => '^11.0']],
                    'duration_s' => 12.5,
                ],
                [
                    'step' => 'symfony', 'status' => 'nothing-to-do',
                    'commit_before' => 'bbb', 'commit_after' => 'bbb',
                    'version_changes' => [], 'duration_s' => 1.0,
                ],
            ],
        ]));
        file_put_contents($this->dir . '/run.json', json_encode([
            'status' => 'halted', 'failed_step' => 'symfony', 'failed_note' => 'boom',
            'duration_s' => 99.5, 'cost_usd' => 1.25, 'composer_outdated' => 'foo/bar 1.0 2.0',
        ]));

        $a = RunArtifacts::load($this->dir);

        self::assertTrue($a->stateExists());
        self::assertSame('halted', $a->runJson()['status'] ?? null);
        self::assertEquals(
            [
                new StepRow('phpunit', 'success', 12.5, 'bbb', 'aaa'),
                new StepRow('symfony', 'nothing-to-do', 1.0, 'bbb', 'bbb'),
            ],
            $a->steps(),
        );
        self::assertSame(
            ['phpunit' => ['phpunit/phpunit' => ['from' => '^9.0', 'to' => '^11.0']]],
            $a->versionChangesByStep(),
        );
        self::assertSame('symfony', $a->failedStep());
        self::assertSame('boom', $a->failedNote());
        self::assertSame(1.25, $a->costUsd());
        self::assertSame(99.5, $a->durationS());
        self::assertSame('foo/bar 1.0 2.0', $a->composerOutdated());
    }

    public function testMissingFilesAreTolerated(): void
    {
        $a = RunArtifacts::load($this->dir);

        self::assertNull($a->runJson());
        self::assertFalse($a->stateExists());
        self::assertSame([], $a->steps());
        self::assertSame([], $a->versionChangesByStep());
        self::assertSame(0.0, $a->costUsd());
        self::assertNull($a->durationS());
        self::assertNull($a->failedStep());
        self::assertNull($a->failedNote());
        self::assertNull($a->composerOutdated());
    }

    public function testInvalidJsonIsTolerated(): void
    {
        file_put_contents($this->dir . '/run.json', '{not json');
        file_put_contents($this->dir . '/state.json', '[[');

        $a = RunArtifacts::load($this->dir);

        self::assertNull($a->runJson());
        self::assertSame([], $a->steps());
        self::assertSame(0.0, $a->costUsd());
    }

    public function testReadsFindingListsAndDropsNonStrings(): void
    {
        file_put_contents($this->dir . '/run.json', json_encode([
            'lock_anomalies' => ['a/b 2.0.0 → 1.0.0 (downgrade)', 42],
            'runtime_bugs'   => ['doctrine.columnType src/Entity/Variable.php (×1)'],
        ]));

        $a = RunArtifacts::load($this->dir);

        self::assertSame(['a/b 2.0.0 → 1.0.0 (downgrade)'], $a->lockAnomalies());
        self::assertSame(['doctrine.columnType src/Entity/Variable.php (×1)'], $a->runtimeBugs());
    }
}
