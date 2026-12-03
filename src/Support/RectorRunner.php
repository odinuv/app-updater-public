<?php

declare(strict_types=1);

namespace App\Support;

use App\Step\StepContext;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Thin wrapper around `rector process`, used by the upgrade steps as a pre-LLM stage. Each call
 * writes a step-scoped rector.php into the target, runs Rector, then deletes the config.
 * Verifying that the edits didn't make things worse is the caller's job — typically a
 * phpstan-only per-file check.
 *
 * Rector is installed lazily on first call: 2.x first (PHP 8.2+), 1.x for older targets.
 */
final readonly class RectorRunner
{
    public function __construct(
        private ShellRunner $shell,
        #[Autowire(service: 'monolog.logger.agent')] private LoggerInterface $logger,
    ) {
    }

    /**
     * False when rector can't be installed — callers treat that as "no pre-pass possible, fall
     * through to the LLM".
     */
    public function ensureInstalled(StepContext $ctx, bool $withPhpUnit = false): bool
    {
        $rectorBin = $ctx->workDir . '/vendor/bin/rector';
        // PHPUnitSetList comes either from the standalone rector-phpunit (1.x) or the copy 2.x
        // bundles under its own vendor dir.
        $phpUnitRulesPresent = is_dir($ctx->workDir . '/vendor/rector/rector-phpunit')
            || is_dir($ctx->workDir . '/vendor/rector/rector/vendor/rector/rector-phpunit');

        if (file_exists($rectorBin) && (!$withPhpUnit || $phpUnitRulesPresent)) {
            return true;
        }

        $packages2x = $this->rectorRequireSpecs('^2.0', $withPhpUnit);
        $packages1x = $this->rectorRequireSpecs('^1.2', $withPhpUnit);

        if ($this->tryRequire($ctx, $packages2x)) {
            return file_exists($rectorBin);
        }
        if ($this->tryRequire($ctx, $packages1x)) {
            return file_exists($rectorBin);
        }

        // Last resort: core only — the non-PHPUnit rule sets may still be worth something.
        if ($withPhpUnit) {
            if ($this->tryRequire($ctx, ['rector/rector:^1.2 || ^2.0'])) {
                $this->logger->warning(
                    'RectorRunner: rector-phpunit could not be installed; falling back to core rector only',
                );
                return file_exists($rectorBin);
            }
        }

        $this->logger->warning('RectorRunner: failed to install rector/rector');
        return false;
    }

    /**
     * @param string       $configBody PHP body of the rector.php config (excluding the opening <?php tag).
     *                                 Typically returns RectorConfig::configure()->withSets([...]).
     * @param list<string> $paths      File or directory paths relative to workDir.
     */
    public function run(StepContext $ctx, string $configBody, array $paths): RectorResult
    {
        if ($paths === []) {
            return new RectorResult(true, [], '(no paths)');
        }

        $configPath = $ctx->workDir . '/.app-updater-rector.php';
        file_put_contents(
            $configPath,
            "<?php\n\ndeclare(strict_types=1);\n\n" . self::withParallelTimeout(ltrim($configBody)),
        );

        try {
            $pathArgs = implode(' ', array_map('escapeshellarg', $paths));
            $result = $this->shell->run(
                $ctx->workDir,
                sprintf(
                    '%s exec rector -- process %s --config=%s --output-format=json --no-progress-bar --no-diffs 2>&1',
                    $ctx->composerCommand,
                    $pathArgs,
                    escapeshellarg('.app-updater-rector.php'),
                ),
            );
        } finally {
            @unlink($configPath);
        }

        $rectorResult = self::interpretProcess($result->exitCode, $result->output);
        $this->logger->info('RectorRunner: rector run complete', [
            'paths'         => $paths,
            'exit_code'     => $result->exitCode,
            'changed_count' => count($rectorResult->changedFiles),
        ]);
        if ($rectorResult->successful && $rectorResult->skippedFiles !== []) {
            $this->logger->warning('RectorRunner: rector errored on some files and left them unchanged', [
                'files' => $rectorResult->skippedFiles,
            ]);
        }

        return $rectorResult;
    }

    /**
     * `process` exits 0 even when it changed files, so non-zero means an error — but not
     * necessarily a failed run. Rector also exits 1 when it crashed on individual files
     * ("Failed to scan trailing parameter comment."), having
     * written every other file and left the crashed ones untouched. That is still a usable pass:
     * the caller's verification covers what changed. Only an error without a `file` (a config
     * error, a fatal) or no JSON report at all fails the run.
     */
    public static function interpretProcess(int $exitCode, string $output): RectorResult
    {
        $report = self::parseReport($output);
        $changed = $report === null ? [] : self::changedFilesFromReport($report);

        $skipped = [];
        $perFileErrorsOnly = $report !== null;
        $errors = $report['errors'] ?? [];
        foreach (is_array($errors) ? $errors : [] as $error) {
            if (is_array($error) && isset($error['file']) && is_string($error['file'])) {
                $skipped[] = $error['file'];
            } else {
                $perFileErrorsOnly = false;
            }
        }

        return new RectorResult(
            successful: $exitCode === 0 || ($perFileErrorsOnly && $skipped !== []),
            changedFiles: $changed,
            output: $output,
            skippedFiles: array_values(array_unique($skipped)),
        );
    }

    /**
     * Chains a parallel timeout onto the config's closing `;`. Rector's 120 s default per 16-file
     * job is too short and hits "Child process timed out after 120 seconds" errors and exited 1.
     */
    public static function withParallelTimeout(string $configBody): string
    {
        $body = rtrim($configBody);
        if (!str_ends_with($body, ';')) {
            return $configBody;
        }

        return substr($body, 0, -1) . "\n    ->withParallel(timeoutSeconds: 600);\n";
    }

    /** @return array<mixed>|null */
    private static function parseReport(string $output): ?array
    {
        // 2.x pretty-prints its JSON, older builds emit the compact form — anchor on `{` plus
        // whitespace plus a known top-level key so both match.
        if (!preg_match(
            '/\{\s*"(totals|changed_files|file_diffs|meta)"/',
            $output,
            $m,
            PREG_OFFSET_CAPTURE,
        )) {
            return null;
        }
        $jsonStart = (int) $m[0][1];
        // Cut at the last `}`: on a non-zero exit composer appends "Script rector handling the
        // __exec_command event returned with error code 1", which json_decode would reject.
        $jsonEnd = strrpos($output, '}');
        if ($jsonEnd === false || $jsonEnd < $jsonStart) {
            return null;
        }

        $data = json_decode(substr($output, $jsonStart, $jsonEnd - $jsonStart + 1), true);
        return is_array($data) ? $data : null;
    }

    /**
     * @param array<mixed> $data
     * @return list<string>
     */
    private static function changedFilesFromReport(array $data): array
    {
        // `changed_files` on 2.x with --no-diffs, `file_diffs` otherwise.
        $files = [];
        $changedFiles = $data['changed_files'] ?? null;
        if (is_array($changedFiles)) {
            foreach ($changedFiles as $f) {
                if (is_string($f)) {
                    $files[] = $f;
                }
            }
            return $files;
        }

        $fileDiffs = $data['file_diffs'] ?? null;
        if (is_array($fileDiffs)) {
            foreach ($fileDiffs as $diff) {
                if (is_array($diff) && isset($diff['file']) && is_string($diff['file'])) {
                    $files[] = $diff['file'];
                }
            }
        }
        return $files;
    }

    /**
     * The `composer require` specs for a rector/rector constraint.
     *
     * Rector 2.x bundles a vendored copy of rector-phpunit and declares a `conflict` with the
     * standalone package, so `PHPUnitSetList` is already there and requesting it separately can
     * never resolve. Only 1.x needs it, unpinned so `--with-all-dependencies` picks the match.
     *
     * @return list<string>
     */
    public function rectorRequireSpecs(string $rectorConstraint, bool $withPhpUnit): array
    {
        $specs = ['rector/rector:' . $rectorConstraint];
        if ($withPhpUnit && $this->constraintTargetsRector1($rectorConstraint)) {
            $specs[] = 'rector/rector-phpunit:*';
        }
        return $specs;
    }

    /** True below rector 2 — the only line needing the standalone rector-phpunit. */
    private function constraintTargetsRector1(string $rectorConstraint): bool
    {
        return preg_match('/(\d+)/', $rectorConstraint, $m) === 1 && (int) $m[1] < 2;
    }

    /**
     * @param list<string> $packages composer require specs (`name:constraint`)
     */
    private function tryRequire(StepContext $ctx, array $packages): bool
    {
        $args = implode(' ', array_map('escapeshellarg', $packages));
        $result = $this->shell->run(
            $ctx->workDir,
            sprintf(
                '%s require --dev --no-interaction --with-all-dependencies %s 2>&1',
                $ctx->composerCommand,
                $args,
            ),
        );
        return $result->successful();
    }
}
