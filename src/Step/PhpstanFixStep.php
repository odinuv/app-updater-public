<?php

declare(strict_types=1);

namespace App\Step;

use App\Agent\CodeFixerAgent;
use App\Support\DiffHunkSplitter;
use App\Support\FixMemory;
use App\Support\FixProposer;
use App\Support\ModelCatalog;
use App\Support\RuntimeBugIdentifiers;
use App\Support\ShellRunner;
use App\Support\StaleBaselinePruner;
use Nette\Neon\Neon;
use Psr\Log\LoggerInterface;
use SebastianBergmann\Diff\Differ;
use SebastianBergmann\Diff\Output\UnifiedDiffOutputBuilder;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Reads an existing phpstan-baseline.neon (so it must run after PhpstanStep) and iteratively
 * fixes the errors in the fixTarget scope (tests/ or src/) via the CodeFixerAgent. Each fix is
 * gated by phpstan, phpcs, an LLM behavior-change check and the mapped phpunit test; any failure
 * reverts the file to its pre-fix bytes.
 *
 * The unit of work is a **file**, in two modes. A *batch* pass sends the file plus all of its
 * current errors in one call and is accepted only when the file's total error count strictly
 * decreased ({@see batchGatePassed()}); at most MAX_PASSES_PER_FILE such passes. When a gate
 * rejects a batch pass the file is restored and drops to the *per-error* fallback
 * ({@see attemptPerErrorFix()}) — one baseline entry and one error instance per call, under the
 * looser {@see perErrorGatePassed()} pair, one attempt per entry. Both modes run the **pro model
 * only**: the cheap-then-pro ladder was removed after the logs put its second rung at 3 fixes per
 * 22 full verification chains, and every attempt pays the whole chain either way.
 */
final class PhpstanFixStep extends AbstractStep
{
    /**
     * Batch passes per file. A file that gets rejected in batch mode drops to the per-error
     * fallback instead of spending another batch pass.
     */
    private const int MAX_PASSES_PER_FILE = 2;


    public function __construct(
        ShellRunner $shell,
        #[Autowire(service: 'monolog.logger.agent')] LoggerInterface $logger,
        private readonly CodeFixerAgent $codeFixer,
        #[Autowire(service: 'app.fix_memory.phpstan')] private readonly FixMemory $fixMemory,
        private readonly FixProposer $proposer,
    ) {
        parent::__construct($shell, $logger);
    }

    public function run(StepContext $ctx): StepResult
    {
        $fixTarget = $ctx->fixTarget;

        if ($fixTarget !== 'source' && $fixTarget !== 'tests') {
            return StepResult::prerequisiteFailed(
                sprintf('fixTarget must be "source" or "tests". Got: "%s".', $fixTarget),
            );
        }

        $distNeonPath = $ctx->workDir . '/phpstan.neon.dist';
        if (!file_exists($distNeonPath)) {
            return StepResult::prerequisiteFailed(
                'phpstan.neon.dist not found — this step requires it as the canonical phpstan config.',
            );
        }

        // Stale .bak from an interrupted run of an older version that backed up by rename().
        $bakPath = $ctx->workDir . '/phpstan-baseline.neon.bak';
        if (file_exists($bakPath)) {
            $this->logger->warning(
                'PhpstanFixStep: removing stale .bak file from interrupted previous run',
                ['path' => $bakPath],
            );
            unlink($bakPath);
        }

        $baselinePath = $ctx->workDir . '/phpstan-baseline.neon';

        if (!file_exists($baselinePath)) {
            return StepResult::nothingToDo('phpstan-baseline.neon not found — nothing to fix.');
        }

        if ($this->countBaselineErrors($baselinePath, $fixTarget) === 0) {
            return StepResult::nothingToDo(sprintf('No PHPStan baseline errors in "%s" scope.', $fixTarget));
        }

        // Refresh first so the queue only holds entries whose errors still exist: the inherited
        // baseline is often stale (a fixed error doesn't make phpstan *fail*, so the
        // <module>-phpstan-regen step leaves it untouched) and every stale entry otherwise
        // costs a full ~20s single-file probe to discover there is nothing to do. On regen
        // failure the existing baseline stands and the per-file probes absorb the staleness.
        $this->logger->info('PhpstanFixStep: regenerating baseline before fix loop', ['scope' => $fixTarget]);
        if (!$this->regenerateBaseline($ctx)) {
            $this->logger->warning('PhpstanFixStep: pre-loop baseline regen failed, continuing with existing baseline');
        }

        $errorsBefore = $this->countBaselineErrors($baselinePath, $fixTarget);

        if ($errorsBefore > 0) {
            $this->runFixLoop($ctx, $baselinePath, $fixTarget);

            // One regen for the whole loop — per-fix regens could hang for hours on full-suite
            // analysis.
            $this->logger->info('PhpstanFixStep: regenerating baseline after fix loop', ['scope' => $fixTarget]);
            $this->regenerateBaseline($ctx);
        }

        $this->syncBaselineInclude($ctx, $distNeonPath);

        $changedFiles = $this->shell->getChangedFiles($ctx->workDir);

        if ($changedFiles === []) {
            return StepResult::nothingToDo(sprintf(
                'PHPStan fix loop made no net changes in "%s" scope.',
                $fixTarget,
            ));
        }

        $errorsAfter = $this->countBaselineErrors($baselinePath, $fixTarget);
        $fileList = implode("\n", array_map(fn ($f) => "  {$f}", $changedFiles));

        return StepResult::success(
            sprintf(
                "PHPStan fix complete.\nFiles changed:\n%s\nErrors in \"%s\" scope: %d → %d",
                $fileList,
                $fixTarget,
                $errorsBefore,
                $errorsAfter,
            ),
            $changedFiles,
        );
    }


    private function runFixLoop(StepContext $ctx, string $baselinePath, string $fixTarget): void
    {
        /** @var array<string, int> $batchPasses path => batch passes spent */
        $batchPasses = [];
        /** @var list<string> $perErrorFiles paths that dropped out of batch mode */
        $perErrorFiles = [];
        /** @var list<string> $doneFiles paths that are finished (fixed, stale or given up) */
        $doneFiles = [];

        while (true) {
            $entries = $this->parseBaselineEntries($baselinePath, $fixTarget);
            $grouped = $this->groupEntriesByPath($entries);

            $path = null;
            foreach (array_keys($grouped) as $candidate) {
                if (!in_array($candidate, $doneFiles, true)) {
                    $path = $candidate;
                    break;
                }
            }
            if ($path === null) {
                break;
            }

            $absolutePath = $ctx->workDir . '/' . $path;
            if (!file_exists($absolutePath)) {
                $this->logger->warning('PhpstanFixStep: baseline file not found', ['path' => $path]);
                $doneFiles[] = $path;
                continue;
            }

            $allFileErrors = $this->getPhpstanJsonErrorsForFile($ctx, $path);
            if ($allFileErrors === null) {
                // phpstan can't analyse the file at all — more passes would only produce more
                // failing runs.
                $this->logger->warning('PhpstanFixStep: phpstan run failed, giving up on file', ['file' => $path]);
                $doneFiles[] = $path;
                continue;
            }
            if ($allFileErrors === []) {
                // No errors at all — every entry for this file is stale; the end-of-loop regen
                // drops them.
                $this->logger->info('PhpstanFixStep: file has no errors, entries are stale', ['file' => $path]);
                $doneFiles[] = $path;
                continue;
            }

            if (in_array($path, $perErrorFiles, true) || !$this->batchModeWorthwhile(count($allFileErrors))) {
                $this->attemptPerErrorFix($ctx, $path, $grouped[$path], $allFileErrors);
                $doneFiles[] = $path;
                continue;
            }

            $passes = ($batchPasses[$path] ?? 0) + 1;
            $batchPasses[$path] = $passes;

            $outcome = $this->attemptBatchFix($ctx, $path, $allFileErrors);

            if ($outcome === false) {
                // Rejected by a gate: the file is back to its pre-pass bytes, retry finer-grained.
                $perErrorFiles[] = $path;
                continue;
            }
            if ($outcome === null || $passes >= self::MAX_PASSES_PER_FILE) {
                // No usable response, or the pass budget is spent.
                $doneFiles[] = $path;
                continue;
            }
            // Accepted and errors may remain — loop round for one more batch pass.
        }
    }

    /**
     * One batch pass over a file: every current error in one LLM call, then the existing gate
     * chain. true = accepted, false = a gate rejected it (file restored), null = no usable
     * response.
     *
     * @param list<array{line: int, message: string, identifier: string}> $allFileErrors
     */
    private function attemptBatchFix(StepContext $ctx, string $path, array $allFileErrors): ?bool
    {
        $absolutePath = $ctx->workDir . '/' . $path;
        $errorsText = $this->formatJsonErrors($allFileErrors);

        // Old-file line numbers, from the pre-fix probe: DiffHunkSplitter attributes hunks by
        // their old-file range, so a post-fix probe would misattribute every stored hunk.
        $lineToIdentifier = [];
        foreach ($allFileErrors as $error) {
            if ($error['identifier'] !== '') {
                $lineToIdentifier[$error['line']] = $error['identifier'];
            }
        }
        $identifiers = array_values(array_unique(array_values($lineToIdentifier)));

        $memories = $this->collectMemories($identifiers);
        $rejections = $this->collectRejections($identifiers);

        $originalContent = (string) file_get_contents($absolutePath);

        // The phpcs gate below compares against this, so only violations the LLM *added* reject
        // the pass. Pre-existing ones are left to the post-block coding-standard pass.
        $phpcsBefore = $this->getPhpcsViolationCountForFile($ctx, $path);

        $this->logger->info('PhpstanFixStep: attempting batch fix', [
            'mode' => 'batch',
            'file' => $path,
            'errors' => count($allFileErrors),
            'identifiers' => $identifiers,
            'model' => ModelCatalog::PRO_MODEL,
            'memories' => count($memories),
            'rejections' => count($rejections),
        ]);

        $newContent = $this->proposer->propose(
            'PhpstanFixStep',
            $originalContent,
            fn (): string => $this->codeFixer->fixPhpstanErrors(
                $path,
                $originalContent,
                $errorsText,
                $memories,
                true,
                $rejections,
            ),
            ['mode' => 'batch', 'file' => $path],
        );
        if ($newContent === null) {
            return null;
        }

        file_put_contents($absolutePath, $newContent);
        $diff = $this->buildUnifiedDiff($originalContent, $newContent);

        $errorsAfterFix = $this->getPhpstanJsonErrorsForFile($ctx, $path);
        $totalBefore = count($allFileErrors);
        $totalAfter = $errorsAfterFix !== null ? count($errorsAfterFix) : PHP_INT_MAX;

        $gatePassed = $this->batchGatePassed($totalBefore, $totalAfter)
            && !self::introducesUnknownClass($allFileErrors, $errorsAfterFix ?? []);
        if (!$gatePassed) {
            // A failed post-fix probe is "unknown", not "rejected" — see rejectBatch().
            return $this->rejectBatch($ctx, $path, $originalContent, $diff, $lineToIdentifier, 'phpstan', [
                'total_before' => $totalBefore,
                'total_after' => $totalAfter,
            ], $errorsAfterFix !== null);
        }

        $rejection = $this->checkRemainingGates($ctx, $path, $phpcsBefore, $diff, $errorsText);
        if ($rejection !== null) {
            return $this->rejectBatch(
                $ctx,
                $path,
                $originalContent,
                $diff,
                $lineToIdentifier,
                $rejection['reason'],
                $rejection['context'],
            );
        }

        // $diff, not `git diff`: $lineToIdentifier holds the pre-fix probe's line numbers, which
        // live in $originalContent's line space. A git diff's old-file ranges are relative to HEAD,
        // so on a second batch pass (or after an earlier step touched the file) the two spaces
        // diverge and hunks get filed under the wrong identifier.
        foreach (DiffHunkSplitter::splitByIdentifier($diff, $lineToIdentifier) as $identifier => $hunks) {
            $this->fixMemory->recordFix($identifier, $hunks);
        }

        $this->logger->info('PhpstanFixStep: batch fix succeeded', [
            'mode' => 'batch',
            'file' => $path,
            'total_before' => $totalBefore,
            'total_after' => $totalAfter,
            'outcome' => 'accepted',
        ]);

        return true;
    }

    /**
     * Reverts the file, records the rejection per identifier and logs the reason. Always returns
     * false so call sites can `return $this->rejectBatch(...)`.
     *
     * Recording is deliberately conservative, because rejections feed a "do NOT repeat these"
     * prompt section — a mis-attributed one actively teaches the model to avoid a correct fix. It
     * is skipped when the pass covered more than one identifier (a whole-batch gate verdict is not
     * attributable to any individual hunk) and when $probeUsable is false (a failed phpstan probe
     * is "unknown", not "rejected": a docker hiccup must not become a negative example).
     *
     * @param array<int, string> $lineToIdentifier
     * @param 'verifier'|'tests'|'phpstan'|'phpcs' $reason
     * @param array<string, mixed> $logContext
     */
    private function rejectBatch(
        StepContext $ctx,
        string $path,
        string $originalContent,
        string $diff,
        array $lineToIdentifier,
        string $reason,
        array $logContext,
        bool $probeUsable = true,
    ): bool {
        file_put_contents($ctx->workDir . '/' . $path, $originalContent);

        $identifiers = array_values(array_unique(array_values($lineToIdentifier)));

        $skipped = null;
        if (!$probeUsable) {
            $skipped = 'phpstan_probe_failed';
        } elseif (count($identifiers) !== 1) {
            $skipped = 'not_attributable_to_one_identifier';
        }

        if ($skipped === null) {
            foreach (DiffHunkSplitter::splitByIdentifier($diff, $lineToIdentifier) as $identifier => $hunks) {
                $this->fixMemory->recordRejection($identifier, $hunks, $reason);
            }
        }

        $this->logger->warning('PhpstanFixStep: batch fix rejected, falling back to per-error', array_merge(
            [
                'mode' => 'batch',
                'file' => $path,
                'outcome' => 'rejected',
                'reason' => $reason,
                'identifiers' => count($identifiers),
                'rejection_recorded' => $skipped === null,
                'rejection_skipped_because' => $skipped,
            ],
            $logContext,
        ));

        return false;
    }

    /**
     * Accepted examples for the identifiers in play, round-robin so one identifier cannot fill the
     * whole budget.
     *
     * @param list<string> $identifiers
     * @return list<array{diff_hunk: string, recorded_at: string}>
     */
    private function collectMemories(array $identifiers): array
    {
        return $this->roundRobin(
            array_map(fn (string $id): array => $this->fixMemory->getExamples($id), $identifiers),
            5,
        );
    }

    /**
     * @param list<string> $identifiers
     * @return list<array{diff_hunk: string, reason: string, recorded_at: string}>
     */
    private function collectRejections(array $identifiers): array
    {
        return $this->roundRobin(
            array_map(fn (string $id): array => $this->fixMemory->getRejections($id), $identifiers),
            3,
        );
    }

    /**
     * The template is what keeps phpstan at level max happy: both callers hand in a list of
     * same-shaped example arrays and get the same shape back.
     *
     * @template T of array<string, string>
     * @param list<list<T>> $buckets
     * @return list<T>
     */
    private function roundRobin(array $buckets, int $limit): array
    {
        $out = [];
        $depth = 0;
        while (count($out) < $limit) {
            $tookAny = false;
            foreach ($buckets as $bucket) {
                if (!isset($bucket[$depth])) {
                    continue;
                }
                $out[] = $bucket[$depth];
                $tookAny = true;
                if (count($out) >= $limit) {
                    break;
                }
            }
            if (!$tookAny) {
                break;
            }
            $depth++;
        }
        return $out;
    }

    /**
     * The fallback: today's loop, one baseline entry and one error instance at a time, one pro
     * attempt per entry. Runs over every entry of a file whose batch pass was rejected.
     *
     * @param list<array{message: string, count: int, path: string}> $entries
     * @param list<array{line: int, message: string, identifier: string}> $allFileErrors
     */
    private function attemptPerErrorFix(StepContext $ctx, string $path, array $entries, array $allFileErrors): void
    {
        $absolutePath = $ctx->workDir . '/' . $path;
        $fileErrors = $allFileErrors;

        foreach ($entries as $index => $entry) {
            // Re-probe per entry: a fix landed for the previous one changes the file's errors.
            // The caller's probe covers the first entry.
            if ($index > 0) {
                $reprobed = $this->getPhpstanJsonErrorsForFile($ctx, $path);
                if ($reprobed === null) {
                    // phpstan can't analyse the file at all — its other entries would only
                    // produce more failing runs.
                    $this->logger->warning('PhpstanFixStep: phpstan run failed, giving up all entries for file', [
                        'mode' => 'per_error',
                        'file' => $path,
                    ]);
                    return;
                }
                if ($reprobed === []) {
                    // No errors at all — every remaining entry for this file is stale; the
                    // end-of-loop regen drops them.
                    $this->logger->info('PhpstanFixStep: file has no errors, marking all entries stale', [
                        'mode' => 'per_error',
                        'file' => $path,
                    ]);
                    return;
                }
                $fileErrors = $reprobed;
            }

            // Non-null here, so this never returns null — coalesce anyway to keep the type a
            // plain list and the `[0]` access below provably in-bounds.
            $targetErrors = $this->filterErrorsForEntry($fileErrors, $entry['message']) ?? [];

            if ($targetErrors === []) {
                // Already resolved — the next regen cleans the entry up.
                continue;
            }

            $identifier = $this->extractIdentifier($targetErrors);
            $memories = $identifier !== '' ? $this->fixMemory->getExamples($identifier) : [];
            $rejections = $identifier !== '' ? $this->fixMemory->getRejections($identifier) : [];

            // One error at a time.
            $errorsText = $this->formatJsonErrors([$targetErrors[0]]);

            $originalContent = (string) file_get_contents($absolutePath);

            // The phpcs gate below compares against this, so only violations the LLM *added*
            // reject the fix. Pre-existing ones are left to the post-block coding-standard pass;
            // counting them would burn the attempt of every entry that lives in the file.
            $phpcsBefore = $this->getPhpcsViolationCountForFile($ctx, $path);

            $this->logger->info('PhpstanFixStep: attempting fix', [
                'mode' => 'per_error',
                'file' => $path,
                'identifier' => $identifier,
                'model' => ModelCatalog::PRO_MODEL,
                'memories' => count($memories),
                'rejections' => count($rejections),
                'errors' => $errorsText,
            ]);

            $newContent = $this->proposer->propose(
                'PhpstanFixStep',
                $originalContent,
                fn (): string => $this->codeFixer->fixPhpstanErrors(
                    $path,
                    $originalContent,
                    $errorsText,
                    $memories,
                    true,
                    $rejections,
                ),
                ['mode' => 'per_error', 'file' => $path],
            );
            if ($newContent === null) {
                continue;
            }

            file_put_contents($absolutePath, $newContent);
            $diff = $this->buildUnifiedDiff($originalContent, $newContent);

            $errorsAfterFix = $this->getPhpstanJsonErrorsForFile($ctx, $path);
            $matchingBefore = count($targetErrors);
            $matchingAfter = $this->countMatchingErrors($errorsAfterFix ?? [], $entry['message']);
            $totalBefore = count($fileErrors);
            $totalAfter = $errorsAfterFix !== null ? count($errorsAfterFix) : PHP_INT_MAX;

            $gatePassed = $this->perErrorGatePassed($matchingBefore, $matchingAfter, $totalBefore, $totalAfter)
                && !self::introducesUnknownClass($fileErrors, $errorsAfterFix ?? []);
            if (!$gatePassed) {
                // A failed post-fix probe is "unknown", not "rejected": recording it would teach
                // the model to avoid a fix a docker hiccup happened to interrupt.
                $probeUsable = $errorsAfterFix !== null;
                $this->revertPerErrorFix($absolutePath, $originalContent, $identifier, $diff, 'phpstan', $probeUsable);
                $this->logger->warning('PhpstanFixStep: fix made no progress or introduced regressions, reverting', [
                    'mode' => 'per_error',
                    'file' => $path,
                    'matching_before' => $matchingBefore,
                    'matching_after' => $matchingAfter,
                    'total_before' => $totalBefore,
                    'total_after' => $totalAfter,
                    'outcome' => 'rejected',
                    'reason' => 'phpstan',
                    'rejection_recorded' => $probeUsable && $identifier !== '',
                ]);
                continue;
            }

            $rejection = $this->checkRemainingGates($ctx, $path, $phpcsBefore, $diff, $errorsText);
            if ($rejection !== null) {
                $this->revertPerErrorFix($absolutePath, $originalContent, $identifier, $diff, $rejection['reason']);
                $this->logger->warning('PhpstanFixStep: fix rejected, reverting', array_merge(
                    [
                        'mode' => 'per_error',
                        'file' => $path,
                        'outcome' => 'rejected',
                        'reason' => $rejection['reason'],
                    ],
                    $rejection['context'],
                ));
                continue;
            }

            if ($identifier !== '' && trim($diff) !== '') {
                // The pass-local diff, not `git diff`: a cumulative diff since HEAD would carry an
                // accepted batch pass's hunks (reachable as pass 1 accepted → pass 2 rejected →
                // fallback) into this entry's single-identifier example. No hunk splitting is
                // needed because one entry's one error produced this diff on its own.
                $this->fixMemory->recordFix($identifier, $diff);
            }

            $this->logger->info('PhpstanFixStep: fix succeeded', [
                'mode' => 'per_error',
                'file' => $path,
                'identifier' => $identifier,
                'model' => ModelCatalog::PRO_MODEL,
                'matching_before' => $matchingBefore,
                'matching_after' => $matchingAfter,
                'outcome' => 'accepted',
            ]);
        }
    }

    /**
     * The gates after phpstan, identical in both modes: phpcs delta, behaviour verifier, mapped
     * test. Only the phpstan gate differs between batch and per-error, and so do the reactions to
     * a rejection (hunk-split vs. single-identifier recording), so this returns the verdict and
     * leaves reverting and recording to the caller. Null means every gate passed.
     *
     * @return array{reason: 'phpcs'|'verifier'|'tests', context: array<string, mixed>}|null
     */
    private function checkRemainingGates(
        StepContext $ctx,
        string $path,
        ?int $phpcsBefore,
        string $diff,
        string $errorsText,
    ): ?array {
        $phpcsAfter = $this->getPhpcsViolationCountForFile($ctx, $path);
        if ($this->phpcsRegressed($ctx, $path, $phpcsBefore, $phpcsAfter)) {
            return ['reason' => 'phpcs', 'context' => ['phpcs_before' => $phpcsBefore, 'phpcs_after' => $phpcsAfter]];
        }

        // A fix can be type-correct and still change runtime behavior (dropping a `?? default`,
        // removing a coercing cast) in a way tests may not catch. The verifier fails open, and
        // runs before phpunit so a rejection short-circuits the slow part.
        if (!$this->codeFixer->verifyBehaviorPreserved($path, $diff, $errorsText)) {
            return ['reason' => 'verifier', 'context' => []];
        }

        // Only the 1:1 mapped test; cross-file regressions are the regression-fix step's job.
        foreach ($this->resolveAffectedTestFiles($ctx->workDir, $path) as $testFile) {
            $phpunitResult = $this->shell->run(
                $ctx->workDir,
                sprintf('%s exec phpunit -- %s 2>&1', $ctx->composerCommand, escapeshellarg($testFile)),
            );
            if (!$phpunitResult->successful()) {
                return ['reason' => 'tests', 'context' => [
                    'test_file' => $testFile,
                    'phpunit_output_tail' => $this->tailOutput($phpunitResult->output, 500),
                ]];
            }
        }

        return null;
    }

    /**
     * The phpcs gate, shared by both modes so they cannot drift apart. Only a strict increase in
     * the file's violation count rejects, so pre-existing violations are tolerated — they belong
     * to the post-block coding-standard pass. When either count can't be parsed, fall back to a
     * binary check rather than accept blindly: batch mode rewrites the whole file, so an
     * unconditional accept there is the widest blast radius in the step.
     */
    private function phpcsRegressed(StepContext $ctx, string $path, ?int $phpcsBefore, ?int $phpcsAfter): bool
    {
        if ($phpcsBefore !== null && $phpcsAfter !== null) {
            return $phpcsAfter > $phpcsBefore;
        }

        return !$this->shell->run(
            $ctx->workDir,
            sprintf(
                '%s exec phpcs -- --extensions=php %s 2>&1',
                $ctx->composerCommand,
                escapeshellarg($path),
            ),
        )->successful();
    }

    /**
     * Restores the file's pre-fix bytes and files the discarded diff under its identifier, so the
     * next prompt for that identifier carries "this was tried and thrown out". Attribution is safe
     * here without hunk splitting — one entry, one error, one identifier — but the caller can pass
     * $recordRejection: false to revert without recording, which the phpstan gate does when its
     * post-fix probe failed (that verdict is "unknown", not "rejected").
     *
     * @param 'verifier'|'tests'|'phpstan'|'phpcs' $reason
     */
    private function revertPerErrorFix(
        string $absolutePath,
        string $originalContent,
        string $identifier,
        string $diff,
        string $reason,
        bool $recordRejection = true,
    ): void {
        file_put_contents($absolutePath, $originalContent);

        if ($recordRejection && $identifier !== '') {
            $this->fixMemory->recordRejection($identifier, $diff, $reason);
        }
    }

    /**
     * False when the command failed — notably when phpstan found no errors at all, which older
     * versions refuse to write a baseline for. The existing baseline is then left as-is.
     */
    private function regenerateBaseline(StepContext $ctx): bool
    {
        return $this->shell->run(
            $ctx->workDir,
            StaleBaselinePruner::regenerateCommand($ctx->composerCommand),
        )->successful();
    }


    /**
     * Batch mode's unit of work. Insertion order is preserved so the queue stays deterministic.
     *
     * @param list<array{message: string, count: int, path: string}> $entries
     * @return array<string, list<array{message: string, count: int, path: string}>>
     */
    public function groupEntriesByPath(array $entries): array
    {
        $grouped = [];
        foreach ($entries as $entry) {
            $grouped[$entry['path']][] = $entry;
        }
        return $grouped;
    }

    /**
     * Batch mode exists to collapse N LLM calls and N verification chains into one. With a single
     * error there is nothing to collapse: the batch request and the per-error request carry the
     * same file and the same one error to the same model, so a batch pass buys only a second full
     * chain (phpstan + phpcs + verifier + phpunit) for an identical attempt. The 2026-09-21 run
     * did exactly that ten times — every batch pass held one error, every one was followed by a
     * duplicate fallback attempt, and none of the twenty was accepted.
     */
    public function batchModeWorthwhile(int $errorCount): bool
    {
        return $errorCount > 1;
    }

    /**
     * Batch mode targets the file's whole error set, so the only acceptable outcome is fewer
     * errors than before. This subsumes "total did not increase": a fix that trades error A for
     * error C leaves the count flat and is rejected here, where the per-error pair would take it.
     */
    public function batchGatePassed(int $totalBefore, int $totalAfter): bool
    {
        return $totalAfter < $totalBefore;
    }

    /**
     * The fallback's gate, unchanged: progress on the targeted message, and no new errors
     * elsewhere in the file. Looser than the batch gate on purpose — the target is one error, so
     * a flat total with a fixed target is real progress.
     */
    public function perErrorGatePassed(int $matchingBefore, int $matchingAfter, int $totalBefore, int $totalAfter): bool
    {
        return $matchingAfter < $matchingBefore && $totalAfter <= $totalBefore;
    }

    /**
     * True when the fix names a class PHPStan can't find — a guessed `@var` type, never a fix. The
     * count gates alone take it whenever another error goes away with it
     *
     * @param list<array{line: int, message: string, identifier: string}> $before
     * @param list<array{line: int, message: string, identifier: string}> $after
     */
    public static function introducesUnknownClass(array $before, array $after): bool
    {
        $count = static fn (array $errors): int => count(array_keys(
            array_column($errors, 'identifier'),
            'class.notFound',
            true,
        ));

        return $count($after) > $count($before);
    }


    /**
     * Filters to the errors matching the baseline entry's regex; null in, null out.
     *
     * @param list<array{line: int, message: string, identifier: string}>|null $allErrors
     * @return list<array{line: int, message: string, identifier: string}>|null
     */
    private function filterErrorsForEntry(?array $allErrors, string $messagePattern): ?array
    {
        if ($allErrors === null) {
            return null;
        }
        return array_values(array_filter(
            $allErrors,
            fn (array $error) => (bool) @preg_match($messagePattern, $error['message']),
        ));
    }

    /** @param list<array{line: int, message: string, identifier: string}> $errors */
    private function countMatchingErrors(array $errors, string $messagePattern): int
    {
        $count = 0;
        foreach ($errors as $error) {
            if (@preg_match($messagePattern, $error['message'])) {
                $count++;
            }
        }
        return $count;
    }

    /**
     * The PHPStan identifier of the first error that carries one, or ''.
     *
     * @param list<array{line: int, message: string, identifier: string}>|null $targetErrors
     */
    private function extractIdentifier(?array $targetErrors): string
    {
        if ($targetErrors !== null) {
            foreach ($targetErrors as $error) {
                if ($error['identifier'] !== '') {
                    return $error['identifier'];
                }
            }
        }
        return '';
    }



    /**
     * @return list<array{message: string, count: int, path: string}>
     */
    private function parseBaselineEntries(string $baselinePath, string $fixTarget): array
    {
        $raw = Neon::decode((string) file_get_contents($baselinePath));
        if (!is_array($raw)) {
            return [];
        }

        $parameters = $raw['parameters'] ?? [];
        if (!is_array($parameters)) {
            return [];
        }
        $ignoreErrors = $parameters['ignoreErrors'] ?? [];
        if (!is_array($ignoreErrors)) {
            return [];
        }

        $entries = [];
        foreach ($ignoreErrors as $item) {
            if (!is_array($item) || !isset($item['path']) || !is_string($item['path'])) {
                continue;
            }
            if (!$this->isInFixTarget($item['path'], $fixTarget)) {
                continue;
            }
            $entries[] = [
                'message' => isset($item['message']) && is_string($item['message']) ? $item['message'] : '',
                'count' => isset($item['count']) && is_int($item['count']) ? $item['count'] : 1,
                'path' => $item['path'],
            ];
        }

        return $entries;
    }

    private function countBaselineErrors(string $baselinePath, string $fixTarget): int
    {
        if (!file_exists($baselinePath)) {
            return 0;
        }
        $entries = $this->parseBaselineEntries($baselinePath, $fixTarget);
        return array_sum(array_column($entries, 'count'));
    }

    private function isInFixTarget(string $path, string $fixTarget): bool
    {
        $isTestPath = (bool) preg_match('#(^|/)tests?/#i', $path);
        return $fixTarget === 'tests' ? $isTestPath : !$isTestPath;
    }

    /**
     * The error list both the fixer and the behaviour verifier read. A runtime-bug identifier
     * carries {@see RuntimeBugIdentifiers::MARKER}, which both prompts treat as permission to change
     * behaviour for that error alone.
     *
     * @param list<array{line: int, message: string, identifier: string}> $errors
     */
    public function formatJsonErrors(array $errors): string
    {
        $lines = [];
        foreach ($errors as $error) {
            $id = $error['identifier'] !== '' ? sprintf(' [%s]', $error['identifier']) : '';
            if (RuntimeBugIdentifiers::contains($error['identifier'])) {
                $id .= ' ' . RuntimeBugIdentifiers::MARKER;
            }
            $lines[] = sprintf('Line %d: %s%s', $error['line'], $error['message'], $id);
        }
        return implode("\n", $lines);
    }

    /**
     * The test file(s) exercising the modified file: itself for a test, the 1:1 mapped
     * tests/Foo/BarTest.php for src/Foo/Bar.php. Anything else yields [], leaving wider
     * regressions to the post-block regression-fix and *-tests steps.
     *
     * "A test" means a *Test.php, not anything under tests/: bootstraps, PHPStan loaders
     * (tests/console-application.php) and fixtures make phpunit fail with "Class … cannot be
     * found", which would reject every fix to them however correct.
     *
     * @return list<string>
     */
    public function resolveAffectedTestFiles(string $workDir, string $relativePath): array
    {
        if (str_starts_with($relativePath, 'tests/')) {
            return str_ends_with($relativePath, 'Test.php') ? [$relativePath] : [];
        }
        if (str_starts_with($relativePath, 'src/')) {
            $candidate = (string) preg_replace('/\.php$/', 'Test.php', 'tests/' . substr($relativePath, 4));
            if (file_exists($workDir . '/' . $candidate)) {
                return [$candidate];
            }
        }
        return [];
    }

    private function tailOutput(string $output, int $maxLen): string
    {
        if (strlen($output) <= $maxLen) {
            return $output;
        }
        return '...' . substr($output, -$maxLen);
    }

    /**
     * `addLineNumbers: true` is load-bearing, not cosmetic: without it the builder emits bare
     * `@@ @@` hunk headers, {@see DiffHunkSplitter::splitByIdentifier()} finds no `@@ -a,b +c,d @@`
     * to parse and returns [] for every input — so every memory write silently became a no-op.
     */
    private function buildUnifiedDiff(string $original, string $new): string
    {
        $differ = new Differ(new UnifiedDiffOutputBuilder("--- original\n+++ fixed\n", true));
        return $differ->diff($original, $new);
    }
}
