<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Step\StepContext;
use App\Support\ComposerOutcome;
use App\Support\ComposerRunner;
use App\Support\ComposerRunResult;
use App\Support\ComposerUpgradeTrial;
use App\Support\ShellResult;
use App\Support\ShellRunner;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class ComposerUpgradeTrialTest extends TestCase
{
    private string $tmpDir = '';

    protected function tearDown(): void
    {
        if ($this->tmpDir !== '' && is_dir($this->tmpDir)) {
            foreach ((array) glob($this->tmpDir . '/*') as $f) {
                if (is_string($f)) {
                    @unlink($f);
                }
            }
            @rmdir($this->tmpDir);
        }
        parent::tearDown();
    }

    /** @param array<string, ComposerOutcome> $scripted command-substring => outcome */
    private function engine(array $scripted): ComposerUpgradeTrial
    {
        $shell = new ShellRunner(new NullLogger());
        $runner = new ComposerRunner($shell, new NullLogger());

        return new class ($runner, $scripted) extends ComposerUpgradeTrial {
            /** @param array<string, ComposerOutcome> $scripted */
            public function __construct(ComposerRunner $runner, private array $scripted)
            {
                parent::__construct($runner, new NullLogger());
            }

            protected function runComposer(StepContext $ctx, string $command): ComposerRunResult
            {
                foreach ($this->scripted as $needle => $outcome) {
                    if (str_contains($command, $needle)) {
                        return new ComposerRunResult(
                            $outcome,
                            new ShellResult($outcome === ComposerOutcome::Success ? 0 : 1, "ran {$command}"),
                        );
                    }
                }
                return new ComposerRunResult(ComposerOutcome::Failure, new ShellResult(1, "unmatched {$command}"));
            }
        };
    }

    private function ctx(bool $isLibrary = false): StepContext
    {
        $this->tmpDir = sys_get_temp_dir() . '/cut-' . bin2hex(random_bytes(6));
        mkdir($this->tmpDir, 0777, true);
        file_put_contents($this->tmpDir . '/composer.json', '{"original":true}');

        // The engine only reads $ctx->workDir and $ctx->isLibrary.
        return new StepContext($this->tmpDir, 'composer', 'composer ci', '8.4', $isLibrary);
    }

    /** @return array{label: string, apply: callable(): void, command: string} */
    private function attempt(string $label, string $command, string $writes): array
    {
        return ['label' => $label, 'command' => $command, 'apply' => function () use ($writes): void {
            file_put_contents($this->tmpDir . '/composer.json', $writes);
        }];
    }

    public function testFirstSuccessWins(): void
    {
        $engine = $this->engine([
            'api-bundle:^5.0' => ComposerOutcome::Conflict,
            'api-bundle:^4.0' => ComposerOutcome::Success,
        ]);
        $result = $engine->attempt($this->ctx(), [
            $this->attempt('^5.0', 'require api-bundle:^5.0', '{"v":5}'),
            $this->attempt('^4.0', 'require api-bundle:^4.0', '{"v":4}'),
        ], 'Test');

        self::assertTrue($result->resolved);
        self::assertSame('^4.0', $result->label);
        self::assertSame('{"v":4}', file_get_contents($this->tmpDir . '/composer.json'));
    }

    public function testPostScriptFailureCountsAsResolved(): void
    {
        $engine = $this->engine(['x:^2.0' => ComposerOutcome::PostScriptFailure]);
        $result = $engine->attempt($this->ctx(), [$this->attempt('^2.0', 'require x:^2.0', '{"v":2}')], 'Test');
        self::assertTrue($result->resolved);
    }

    public function testExhaustionRestoresSnapshotAndReportsFailures(): void
    {
        $engine = $this->engine(['x:^9.0' => ComposerOutcome::Conflict, 'x:^8.0' => ComposerOutcome::Failure]);
        $result = $engine->attempt($this->ctx(), [
            $this->attempt('^9.0', 'require x:^9.0', '{"v":9}'),
            $this->attempt('^8.0', 'require x:^8.0', '{"v":8}'),
        ], 'Test');

        self::assertFalse($result->resolved);
        self::assertCount(2, $result->failedTrials);
        self::assertSame('Conflict', $result->failedTrials[0]['outcome']);
        self::assertSame('{"original":true}', file_get_contents($this->tmpDir . '/composer.json'));
    }

    public function testDeclinedCandidateRunsNothingAndAdvances(): void
    {
        $engine = $this->engine(['x:^8.0' => ComposerOutcome::Success, 'x:^7.0' => ComposerOutcome::Success]);
        $declined = ['label' => '^8.0', 'command' => 'require x:^8.0', 'apply' => fn (): bool => false];

        $fallback = $this->attempt('^7.0', 'require x:^7.0', '{"v":7}');

        $result = $engine->attempt($this->ctx(), [$declined, $fallback], 'Test');

        // ^8.0 would have resolved had composer run for it.
        self::assertSame('^7.0', $result->label);
    }

    public function testLibraryModeRunsFullUpdateInsteadOfPartialCommand(): void
    {
        // A lock-less library can't run the partial command — the engine must run a full
        // `composer update` after apply() writes the constraint. Here the attempt's own
        // partial command is scripted to Fail; only the full update Succeeds, so a resolved
        // result proves the full update ran in its place.
        $engine = $this->engine([
            'require x:^5.0'          => ComposerOutcome::Failure,
            'update --no-interaction' => ComposerOutcome::Success,
        ]);
        $result = $engine->attempt($this->ctx(isLibrary: true), [
            $this->attempt('^5.0', 'require x:^5.0', '{"v":5}'),
        ], 'Test');

        self::assertTrue($result->resolved);
        self::assertSame('^5.0', $result->label);
        // apply() still wrote the new constraint to composer.json.
        self::assertSame('{"v":5}', file_get_contents($this->tmpDir . '/composer.json'));
    }

    public function testDescendingMajorsFromLatestDownToCurrentPlusOne(): void
    {
        // api-bundle case: repo ^3.10, latest 5.0.0 -> [^5.0, ^4.0]
        self::assertSame(['^5.0', '^4.0'], $this->engine([])->descendingMajorConstraints('5.0.0', '^3.10'));
    }

    public function testDescendingMajorsTopUsesLatestMinor(): void
    {
        self::assertSame(['^5.2', '^4.0', '^3.0'], $this->engine([])->descendingMajorConstraints('5.2.7', '^2.0'));
    }

    public function testAlreadyOnLatestMajorYieldsLatestMinorBump(): void
    {
        // latest major == current major -> only the latest major.minor (a real upward bump)
        self::assertSame(['^5.3'], $this->engine([])->descendingMajorConstraints('5.3.0', '^5.1'));
    }

    public function testNoCurrentConstraintEmitsFullDescent(): void
    {
        self::assertSame(['^3.0', '^2.0', '^1.0'], $this->engine([])->descendingMajorConstraints('3.0.0', null));
    }
}
