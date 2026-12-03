<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Per-identifier fix examples (git diffs) for the LLM fix loops, one instance per scope
 * (phpstan, phpunit, phpcs) over its own directory under var/fix-memory/. Every fix attempt gets
 * the most recent examples for its identifier as few-shot context, which pays off when similar
 * errors repeat.
 *
 * One `{memoryDir}/{identifier}.json` per identifier, newest first, capped at
 * MAX_EXAMPLES_PER_IDENTIFIER.
 */
final class FixMemory
{
    private const int MAX_EXAMPLES_PER_IDENTIFIER = 5;

    /**
     * A diff this large is not a few-shot example, it is a whole rewritten file — recording it
     * poisons every later prompt for the identifier (var/fix-memory/phpunit/mock_object.json grew
     * to 5 examples at ~28 KB each this way).
     */
    public const int MAX_EXAMPLE_BYTES = 2048;

    private const int MAX_REJECTIONS_PER_IDENTIFIER = 3;

    public function __construct(private readonly string $memoryDir)
    {
    }

    /** @return list<array{diff_hunk: string, recorded_at: string}> */
    public function getExamples(string $identifier): array
    {
        $path = $this->getFilePath($identifier);
        if (!file_exists($path)) {
            return [];
        }

        $data = json_decode((string) file_get_contents($path), true);
        if (!is_array($data)) {
            return [];
        }

        $valid = [];
        foreach ($data as $entry) {
            if (is_array($entry) && isset($entry['diff_hunk']) && is_string($entry['diff_hunk'])) {
                if (!$this->withinSizeCap($entry['diff_hunk'])) {
                    continue;
                }
                $recordedAt = $entry['recorded_at'] ?? '';
                $valid[] = [
                    'diff_hunk' => $entry['diff_hunk'],
                    'recorded_at' => is_scalar($recordedAt) ? (string) $recordedAt : '',
                ];
            }
        }

        return $valid;
    }

    /** Records a successful fix diff, header-stripped, deduplicated and capped. */
    public function recordFix(string $identifier, string $diffHunk): void
    {
        $normalized = $this->normalizeDiff($diffHunk);
        if ($normalized === '' || strlen($normalized) > self::MAX_EXAMPLE_BYTES) {
            return;
        }

        $examples = $this->getExamples($identifier);

        // The same code change can recur across successive fix iterations.
        foreach ($examples as $example) {
            if ($example['diff_hunk'] === $normalized) {
                return;
            }
        }

        $examples[] = ['diff_hunk' => $normalized, 'recorded_at' => date('Y-m-d H:i:s')];

        if (count($examples) > self::MAX_EXAMPLES_PER_IDENTIFIER) {
            $examples = array_slice($examples, -self::MAX_EXAMPLES_PER_IDENTIFIER);
        }

        if (!is_dir($this->memoryDir)) {
            mkdir($this->memoryDir, 0777, true);
        }

        file_put_contents(
            $this->getFilePath($identifier),
            json_encode($examples, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES),
        );
    }

    /**
     * A fix that was produced and then thrown out by a gate. 55% of reverts are the behaviour
     * verifier objecting to the same few moves (a dropped `?? default`, a removed coercing cast),
     * so these are worth more as context than another success the model already reproduces.
     *
     * @param 'verifier'|'tests'|'phpstan'|'phpcs' $reason
     */
    public function recordRejection(string $identifier, string $diffHunk, string $reason): void
    {
        $normalized = $this->normalizeDiff($diffHunk);
        if ($normalized === '' || strlen($normalized) > self::MAX_EXAMPLE_BYTES) {
            return;
        }

        $rejections = $this->getRejections($identifier);
        foreach ($rejections as $rejection) {
            if ($rejection['diff_hunk'] === $normalized) {
                return;
            }
        }

        $rejections[] = [
            'diff_hunk' => $normalized,
            'reason' => $reason,
            'recorded_at' => date('Y-m-d H:i:s'),
        ];

        if (count($rejections) > self::MAX_REJECTIONS_PER_IDENTIFIER) {
            $rejections = array_slice($rejections, -self::MAX_REJECTIONS_PER_IDENTIFIER);
        }

        $path = $this->getRejectionFilePath($identifier);
        $dir = dirname($path);
        if (!is_dir($dir)) {
            mkdir($dir, 0777, true);
        }

        file_put_contents($path, json_encode($rejections, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    }

    /** @return list<array{diff_hunk: string, reason: string, recorded_at: string}> */
    public function getRejections(string $identifier): array
    {
        $path = $this->getRejectionFilePath($identifier);
        if (!file_exists($path)) {
            return [];
        }

        $data = json_decode((string) file_get_contents($path), true);
        if (!is_array($data)) {
            return [];
        }

        $valid = [];
        foreach ($data as $entry) {
            if (!is_array($entry) || !isset($entry['diff_hunk']) || !is_string($entry['diff_hunk'])) {
                continue;
            }
            if (!$this->withinSizeCap($entry['diff_hunk'])) {
                continue;
            }
            $reason = $entry['reason'] ?? '';
            $recordedAt = $entry['recorded_at'] ?? '';
            $valid[] = [
                'diff_hunk' => $entry['diff_hunk'],
                'reason' => is_scalar($reason) ? (string) $reason : '',
                'recorded_at' => is_scalar($recordedAt) ? (string) $recordedAt : '',
            ];
        }

        return $valid;
    }

    /**
     * The cap is enforced on read as well as on write, so entries recorded before it existed stop
     * reaching prompts (and age out of the file the next time it is rewritten). Batch mode pulls
     * several examples into one call, which makes a single 5 KB legacy entry expensive.
     */
    private function withinSizeCap(string $diffHunk): bool
    {
        return strlen($diffHunk) <= self::MAX_EXAMPLE_BYTES;
    }

    private function getRejectionFilePath(string $identifier): string
    {
        $safe = preg_replace('/[^a-zA-Z0-9._-]/', '_', $identifier) ?? 'unknown';
        return $this->memoryDir . '/rejected/' . $safe . '.json';
    }

    /**
     * Keeps only the +/-/context lines: the before/after code is what the LLM needs, and the
     * paths and line numbers mean nothing in a few-shot example.
     */
    private function normalizeDiff(string $diff): string
    {
        $lines = explode("\n", $diff);
        $kept = [];
        foreach ($lines as $line) {
            if (str_starts_with($line, 'diff --git')
                || str_starts_with($line, 'index ')
                || str_starts_with($line, '--- ')
                || str_starts_with($line, '+++ ')
                || str_starts_with($line, '@@ ')
            ) {
                continue;
            }
            $kept[] = $line;
        }
        return trim(implode("\n", $kept));
    }

    private function getFilePath(string $identifier): string
    {
        // e.g. 'argument.type', 'mock_object', 'Generic.Files.LineLength'.
        $safe = preg_replace('/[^a-zA-Z0-9._-]/', '_', $identifier) ?? 'unknown';
        return $this->memoryDir . '/' . $safe . '.json';
    }
}
