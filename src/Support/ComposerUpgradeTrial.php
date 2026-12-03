<?php

declare(strict_types=1);

namespace App\Support;

use App\Step\StepContext;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Shared "try candidate composer constraints until one resolves" engine for the major-upgrade
 * steps. Snapshots composer.json, then per candidate restores the snapshot, applies the
 * candidate's edits, runs its composer command and classifies the outcome. The first Success or
 * PostScriptFailure wins; Conflict and Failure advance. On exhaustion the snapshot is restored
 * and an unresolved {@see TrialResult} returned, which callers turn into a non-fatal NothingToDo
 * so a later run can retry once deps catch up.
 *
 * Library mode: composer rejects a partial `update <pkg>` with no lock present, so for a
 * lock-less library the engine ignores each attempt's `command` and runs one full
 * `composer update` after `apply()` wrote the constraint — which both proves it resolves and
 * refreshes vendor for the following build.
 *
 * An `apply()` that returns false declines its candidate: no composer run, and the candidate
 * counts as unresolved (outcome `Declined`).
 *
 * Not final: tests subclass it to override {@see runComposer()}.
 *
 * @phpstan-type Attempt array{label: string, apply: callable(): mixed, command: string}
 */
class ComposerUpgradeTrial
{
    private const int DETAIL_TAIL = 1500;

    /** Full update used for libraries in place of each attempt's partial command. */
    private const string LIBRARY_UPDATE_COMMAND = 'update --no-interaction 2>&1';

    public function __construct(
        private readonly ComposerRunner $composerRunner,
        #[Autowire(service: 'monolog.logger.agent')] private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * @param list<Attempt> $attempts
     */
    public function attempt(StepContext $ctx, array $attempts, string $logContext): TrialResult
    {
        $composerPath = $ctx->workDir . '/composer.json';
        $snapshot = (string) file_get_contents($composerPath);

        /** @var list<array{label: string, outcome: string, detail: string, unmatched?: list<string>}> $failed */
        $failed = [];

        foreach ($attempts as $a) {
            file_put_contents($composerPath, $snapshot); // every attempt starts from the clean baseline
            if (($a['apply'])() === false) {
                $failed[] = ['label' => $a['label'], 'outcome' => 'Declined', 'detail' => ''];
                $this->logger->warning(sprintf('%s: candidate declined, advancing', $logContext), [
                    'label' => $a['label'],
                ]);
                continue;
            }

            // See "Library mode" above.
            $command = $ctx->isLibrary ? self::LIBRARY_UPDATE_COMMAND : $a['command'];
            $result = $this->runComposer($ctx, $command);
            $outcome = $result->outcome;

            if ($outcome === ComposerOutcome::Success || $outcome === ComposerOutcome::PostScriptFailure) {
                $this->logger->info(sprintf('%s: candidate resolved', $logContext), [
                    'label'   => $a['label'],
                    'outcome' => $outcome->name,
                ]);
                return TrialResult::resolved($a['label'], $result);
            }

            $detail = $this->tail($result->shell->output);
            $failed[] = [
                'label'     => $a['label'],
                'outcome'   => $outcome->name,
                'detail'    => $detail,
                // From the full output: the detail tail can cut off the problem list.
                'unmatched' => $result->requirementsWithNoMatchingRelease(),
            ];
            $this->logger->warning(sprintf('%s: candidate did not resolve, advancing', $logContext), [
                'label'   => $a['label'],
                'outcome' => $outcome->name,
            ]);
        }

        file_put_contents($composerPath, $snapshot); // nothing resolved — leave the tree clean
        return TrialResult::exhausted($failed);
    }

    /**
     * Constraints to try for a single-package major upgrade: the latest major.minor, then each
     * lower whole major down to currentMajor + 1, every one monotonicity-guarded against
     * $currentConstraint. [] when the repo is already at the latest major with no higher minor.
     *
     * @return list<string>
     */
    public function descendingMajorConstraints(string $latestStableVersion, ?string $currentConstraint): array
    {
        $latest = ltrim($latestStableVersion, 'v');
        $parts = explode('.', $latest);
        $latestMajor = (int) $parts[0];
        $latestMinor = (int) ($parts[1] ?? 0);

        $currentMajor = 0;
        if ($currentConstraint !== null && preg_match('/(\d+)/', $currentConstraint, $m) === 1) {
            $currentMajor = (int) $m[1];
        }

        $candidates = [];
        for ($major = $latestMajor; $major > $currentMajor; $major--) {
            $candidates[] = $major === $latestMajor ? "^{$latestMajor}.{$latestMinor}" : "^{$major}.0";
        }

        // On the latest major already — still offer its newest minor if that's an upward bump.
        if ($candidates === [] && $latestMajor === $currentMajor) {
            $candidates[] = "^{$latestMajor}.{$latestMinor}";
        }

        if ($currentConstraint !== null) {
            $candidates = array_values(array_filter(
                $candidates,
                static fn (string $c): bool => ConstraintPolicy::isMonotonic($currentConstraint, $c),
            ));
        }

        return $candidates;
    }

    /** Test seam: real runs go through ComposerRunner; tests override this. */
    protected function runComposer(StepContext $ctx, string $command): ComposerRunResult
    {
        return $this->composerRunner->run($ctx, $command);
    }

    private function tail(string $output): string
    {
        return strlen($output) <= self::DETAIL_TAIL ? $output : '...' . substr($output, -self::DETAIL_TAIL);
    }
}
