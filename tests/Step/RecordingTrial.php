<?php

declare(strict_types=1);

namespace App\Tests\Step;

use App\Step\StepContext;
use App\Support\ComposerOutcome;
use App\Support\ComposerRunner;
use App\Support\ComposerRunResult;
use App\Support\ComposerUpgradeTrial;
use App\Support\ShellResult;
use Closure;
use Psr\Log\NullLogger;

/**
 * A trial whose every composer run conflicts, recording each command with the `require` it ran against.
 *
 * @internal
 */
final class RecordingTrial extends ComposerUpgradeTrial
{
    /** @var list<array{command: string, require: array<string, mixed>}> */
    public array $runs = [];

    /**
     * @param array<string, string> $outputs
     * @param Closure(): string $composerJson
     */
    public function __construct(
        ComposerRunner $runner,
        private readonly array $outputs,
        private readonly Closure $composerJson,
    ) {
        parent::__construct($runner, new NullLogger());
    }

    protected function runComposer(StepContext $ctx, string $command): ComposerRunResult
    {
        /** @var array{require?: array<string, mixed>} $json */
        $json = json_decode(($this->composerJson)(), true);
        $this->runs[] = ['command' => $command, 'require' => $json['require'] ?? []];

        $output = 'Your requirements could not be resolved.';
        foreach ($this->outputs as $needle => $text) {
            if (str_contains($command, $needle)) {
                $output = $text;
            }
        }
        return new ComposerRunResult(ComposerOutcome::Conflict, new ShellResult(2, $output));
    }
}
