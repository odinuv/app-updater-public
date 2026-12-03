<?php

declare(strict_types=1);

namespace App\Support;

use App\Log\RunReport;
use FilesystemIterator;
use Psr\Log\LoggerInterface;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Runs a shell command and transparently retries on known-ephemeral failures — transient
 * external-state problems the pipeline can't fix in code, like the Storage API race "already
 * has the same display name" that clears itself on the next attempt.
 *
 * The regex patterns come from `config/ephemeral_test_errors.php` and are matched against the
 * command output AND every `*.log` under the target's var/log[s], since many such causes are
 * swallowed by the app and never reach the output. Those logs are wiped before each attempt so
 * a scan only ever sees the current one.
 *
 * A failure in which every failed test is listed in `config/ignored_tests.php` is returned as a
 * success without retrying: those are known-flaky tests of a target repo.
 *
 * Used by every step that runs the project's full build or test command, so one retry policy
 * covers the whole pipeline rather than just the pre-flight gate.
 */
final class EphemeralBuildRetry
{
    private const int MAX_RETRIES = 2;

    /** @var list<string> Target-repo log directories scanned for ephemeral matches and cleaned before each attempt. */
    private const array LOG_DIRS = ['var/log', 'var/logs'];

    /**
     * The backend needs a moment to clear (e.g. a Query API 403 while workspace credentials
     * propagate); retrying back-to-back just re-hits the same bad state.
     */
    private const int RETRY_BACKOFF_SECONDS = 60;

    /** @var list<non-empty-string> */
    private readonly array $patterns;

    /** @var list<string> Test ids from `config/ignored_tests.php`. */
    private readonly array $ignoredTests;

    public function __construct(
        private readonly ShellRunner $shell,
        #[Autowire(service: 'monolog.logger.agent')] private readonly LoggerInterface $logger,
        #[Autowire('%kernel.project_dir%')] string $projectDir,
        private readonly RunReport $runReport,
        private readonly StaleBaselinePruner $baselinePruner,
    ) {
        $file = $projectDir . '/config/ephemeral_test_errors.php';
        $patterns = file_exists($file) ? (require $file) : [];
        /** @var list<non-empty-string> $valid */
        $valid = is_array($patterns) ? array_values(array_filter($patterns, 'is_string')) : [];
        $this->patterns = $valid;

        $ignoredFile = $projectDir . '/config/ignored_tests.php';
        $ignored = file_exists($ignoredFile) ? (require $ignoredFile) : [];
        $this->ignoredTests = is_array($ignored) ? array_values(array_filter($ignored, 'is_string')) : [];
    }

    /**
     * Runs $command in $workDir with stderr folded into stdout so it can be pattern-matched, and
     * returns the first success or the last failure. $logContext prefixes the log lines —
     * typically the step name, so retries stay readable in the per-step logs.
     *
     * With $composerCommand, a failure caused only by PHPStan baseline entries the step made obsolete
     * is fixed once by pruning the baseline (see {@see StaleBaselinePruner}) and re-run. Pass it only
     * from builds that follow a change the step made, never from the pre-change tests-check.
     */
    public function run(
        string $workDir,
        string $command,
        string $logContext,
        ?string $composerCommand = null,
    ): ShellResult {
        $attempt = 0;
        $result = null;
        $priorFailedTests = [];
        $pruned = false;

        do {
            $attempt++;
            // So the post-run scan sees only this attempt, and a final failure leaves the last
            // attempt's logs rather than a pile-up.
            $this->cleanLogDirectories($workDir);

            $this->logger->info(sprintf('%s: running command', $logContext), [
                'command' => $command,
                'attempt' => $attempt,
            ]);

            $result = $this->shell->run($workDir, $command . ' 2>&1');

            if ($result->successful()) {
                if ($priorFailedTests !== []) {
                    $this->runReport->addFlakyTests($priorFailedTests);
                    $this->logger->info(sprintf('%s: tests recovered after ephemeral retry', $logContext), [
                        'recovered_count' => count($priorFailedTests),
                    ]);
                }
                return $result;
            }

            if ($composerCommand !== null
                && !$pruned
                && StaleBaselinePruner::onlyStaleBaselineEntries($result->output)
            ) {
                $pruned = true;
                if ($this->baselinePruner->prune($workDir, $composerCommand)) {
                    $this->logger->info(sprintf('%s: pruned stale PHPStan baseline entries, re-running', $logContext));
                    $attempt--;
                    continue;
                }
            }

            $failedTests = $this->parseFailedTests($result->output);

            // Known-flaky tests only: nothing a retry is guaranteed to fix, and nothing the
            // pipeline broke — pass the gate instead of halting on them.
            if ($this->onlyIgnoredTestsFailed($failedTests)) {
                $this->runReport->addIgnoredTests($failedTests);
                $this->logger->warning(sprintf('%s: only ignored tests failed, treating as passed', $logContext), [
                    'ignored' => $failedTests,
                ]);
                return new ShellResult(0, $result->output);
            }

            $priorFailedTests = array_merge($priorFailedTests, $failedTests);

            // Output AND log files — e.g. a workspace-credentials 403 the worker only surfaces
            // as a generic failure.
            $isEphemeral = $this->matchesAnyPattern($result->output)
                || $this->logsContainEphemeralMatch($workDir);

            if ($attempt <= self::MAX_RETRIES && $isEphemeral) {
                $this->logger->warning(sprintf('%s: ephemeral failure detected, retrying', $logContext), [
                    'attempt'   => $attempt,
                    'remaining' => self::MAX_RETRIES - $attempt + 1,
                    'backoff_s' => self::RETRY_BACKOFF_SECONDS,
                ]);
                sleep(self::RETRY_BACKOFF_SECONDS);
                continue;
            }

            return $result;
        } while (true);
    }

    /**
     * Failing test identifiers from PHPUnit/paratest output — only the numbered entries inside
     * "There was/were N error(s)/failure(s):" blocks, never the notices/deprecations/risky lists.
     * `@dataset` suffixes are stripped so provider variants collapse to `Class::method`.
     *
     * @return list<string>
     */
    private function parseFailedTests(string $output): array
    {
        $clean = (string) preg_replace('/\x1b\[[0-9;]*m/', '', $output);
        $ids = [];
        $capture = false;

        foreach (preg_split('/\R/', $clean) ?: [] as $line) {
            // "PHPUnit error(s)" is PHPUnit 11's heading for an invalid data provider.
            if (preg_match('/^There (was|were) \d+ (?:PHPUnit )?(error|failure)s?:/i', $line) === 1) {
                $capture = true;
                continue;
            }
            if (preg_match('/^--$/', $line) === 1
                || preg_match('/^\d+ tests? triggered/', $line) === 1
                || preg_match('/^(OK\b|OK \(|FAILURES!|ERRORS!|WARNINGS!|Tests: )/', $line) === 1
            ) {
                $capture = false;
                continue;
            }
            if ($capture && preg_match('/^\s*\d+\)\s+(\S+)/', $line, $m) === 1) {
                $ids[] = (string) preg_replace('/@.*$/', '', $m[1]);
            }
        }

        return $ids;
    }

    /** @param list<string> $failedTests */
    private function onlyIgnoredTestsFailed(array $failedTests): bool
    {
        return $failedTests !== [] && array_diff($failedTests, $this->ignoredTests) === [];
    }

    private function matchesAnyPattern(string $text): bool
    {
        foreach ($this->patterns as $pattern) {
            if (preg_match($pattern, $text) === 1) {
                return true;
            }
        }
        return false;
    }

    private function logsContainEphemeralMatch(string $workDir): bool
    {
        foreach ($this->logFiles($workDir) as $file) {
            $content = @file_get_contents($file);
            if (is_string($content) && $this->matchesAnyPattern($content)) {
                return true;
            }
        }
        return false;
    }

    /** Best-effort *.log deletion under the target's log dirs; never throws, keeps the dirs. */
    private function cleanLogDirectories(string $workDir): void
    {
        foreach ($this->logFiles($workDir) as $file) {
            if (!@unlink($file)) {
                $this->logger->debug('EphemeralBuildRetry: could not delete log file before run', ['file' => $file]);
            }
        }
    }

    /**
     * Absolute paths of every *.log file (recursively) under the target's var/log[s] dirs.
     *
     * @return list<string>
     */
    private function logFiles(string $workDir): array
    {
        $files = [];
        foreach (self::LOG_DIRS as $rel) {
            $dir = $workDir . '/' . $rel;
            if (!is_dir($dir)) {
                continue;
            }
            $iterator = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
            );
            foreach ($iterator as $entry) {
                if ($entry instanceof SplFileInfo && $entry->isFile() && strtolower($entry->getExtension()) === 'log') {
                    $files[] = $entry->getPathname();
                }
            }
        }
        return $files;
    }
}
