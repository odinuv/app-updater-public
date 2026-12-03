<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Drops PHPStan baseline entries an upgrade made obsolete. With `reportUnmatchedIgnoredErrors`, an
 * error that disappears leaves an `ignore.unmatched` failure behind; regenerating the baseline only
 * removes entries for errors that no longer occur, so it can't hide anything. Pruned paths are
 * collected so the pipeline commits them with the step that caused them.
 */
final class StaleBaselinePruner
{
    public const string BASELINE = 'phpstan-baseline.neon';
    public const string DIST_NEON = 'phpstan.neon.dist';

    /** @var list<string> workDir-relative paths changed by prune() since the last drain */
    private array $pruned = [];

    public function __construct(private readonly ShellRunner $shell)
    {
    }

    /** True when the build failed on PHPStan and every reported error is an unmatched ignore pattern. */
    public static function onlyStaleBaselineEntries(string $output): bool
    {
        if (preg_match('/\[ERROR\] Found (\d+) errors?/', $output, $m) !== 1) {
            return false;
        }
        $reported = (int) $m[1];

        preg_match_all('/🪪\s+([\w.]+)/u', $output, $ids);
        if ($ids[1] !== []) {
            return count($ids[1]) === $reported && array_unique($ids[1]) === ['ignore.unmatched'];
        }

        // Older PHPStan prints no identifiers; the message wraps across table lines.
        $flat = (string) preg_replace('/\s+/', ' ', $output);

        return $reported > 0 && substr_count($flat, 'was not matched in reported errors') === $reported;
    }

    /** Regenerates the baseline and syncs its include; false when phpstan itself failed. */
    public function prune(string $workDir, string $composerCommand): bool
    {
        if (!file_exists($workDir . '/' . self::BASELINE)) {
            return false;
        }
        $result = $this->shell->run($workDir, self::regenerateCommand($composerCommand));
        if (!$result->successful()) {
            return false;
        }
        if (file_exists($workDir . '/' . self::DIST_NEON)) {
            self::syncBaselineInclude($workDir, $workDir . '/' . self::DIST_NEON);
        }
        $this->pruned = array_values(array_unique([...$this->pruned, self::BASELINE, self::DIST_NEON]));

        return true;
    }

    /**
     * The one baseline regeneration command. `--allow-empty-baseline`: when an upgrade fixed every
     * baselined error PHPStan otherwise refuses and leaves the old, stale file in place; an empty
     * baseline is what {@see syncBaselineInclude()} then removes.
     */
    public static function regenerateCommand(string $composerCommand): string
    {
        return sprintf(
            '%s phpstan -- --generate-baseline=%s --allow-empty-baseline 2>&1',
            $composerCommand,
            self::BASELINE,
        );
    }

    /** @return list<string> paths pruned since the last call */
    public function drainPrunedFiles(): array
    {
        $pruned       = $this->pruned;
        $this->pruned = [];

        return $pruned;
    }

    /**
     * Keeps the dist config's baseline include in sync with whether a real baseline exists.
     * `--generate-baseline` writes NO file when there are zero errors, so an unconditional include
     * leaves a dangling reference that fails every later phpstan run.
     */
    public static function syncBaselineInclude(string $workDir, string $distNeonPath): void
    {
        $baselinePath = $workDir . '/' . self::BASELINE;

        $meaningful = false;
        if (file_exists($baselinePath)) {
            $raw = trim((string) file_get_contents($baselinePath));
            // phpstan writes `ignoreErrors: []` for an --allow-empty-baseline; treat that as none.
            $meaningful = $raw !== '' && !str_contains($raw, 'ignoreErrors: []');
        }

        $neon = NeonFile::read($distNeonPath);
        if ($meaningful) {
            $neon->ensureBaselineIncluded();
        } else {
            $neon->removeBaselineInclude();
            if (file_exists($baselinePath)) {
                @unlink($baselinePath);
            }
        }
        $neon->write($distNeonPath);
    }
}
