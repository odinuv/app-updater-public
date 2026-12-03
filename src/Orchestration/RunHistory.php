<?php

declare(strict_types=1);

namespace App\Orchestration;

/**
 * Per-unit record of the last upgrade attempt; corrupt data yields less history, not an error.
 *
 * @phpstan-type Entry array{
 *     repo: string,
 *     unitPath: string,
 *     lastAttemptAt: ?string,
 *     lastOutcome: ?string,
 *     lastPrUrl: ?string,
 *     lastCostUsd: ?float,
 *     lastDurationSec: ?int,
 * }
 */
final class RunHistory
{
    /** @var array<string, Entry> */
    private array $units = [];

    public static function load(string $path): self
    {
        $history = new self();
        $raw     = is_file($path) ? file_get_contents($path) : false;
        if ($raw === false) {
            return $history;
        }

        $data = json_decode($raw, true);
        if (!is_array($data) || !isset($data['units']) || !is_array($data['units'])) {
            return $history;
        }

        foreach ($data['units'] as $slug => $entry) {
            if (!is_string($slug) || !is_array($entry)) {
                continue;
            }
            $repo     = $entry['repo'] ?? null;
            $unitPath = $entry['unitPath'] ?? null;
            if (!is_string($repo) || !is_string($unitPath)) {
                continue;
            }
            $cost = $entry['lastCostUsd'] ?? null;
            $dur  = $entry['lastDurationSec'] ?? null;

            $history->units[$slug] = [
                'repo'            => $repo,
                'unitPath'        => $unitPath,
                'lastAttemptAt'   => self::optString($entry['lastAttemptAt'] ?? null),
                'lastOutcome'     => self::optString($entry['lastOutcome'] ?? null),
                'lastPrUrl'       => self::optString($entry['lastPrUrl'] ?? null),
                'lastCostUsd'     => is_int($cost) || is_float($cost) ? (float) $cost : null,
                'lastDurationSec' => is_int($dur) ? $dur : null,
            ];
        }

        return $history;
    }

    public function save(string $path): void
    {
        $payload = (string) json_encode(
            ['version' => 1, 'units' => $this->units],
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
        );

        $tmp = $path . '.tmp';
        file_put_contents($tmp, $payload);
        rename($tmp, $path);
    }

    public function lastAttemptAt(string $slug): ?string
    {
        return $this->units[$slug]['lastAttemptAt'] ?? null;
    }

    public function recordAttempt(UpgradeUnit $unit, string $at): void
    {
        $entry                 = $this->units[$unit->slug] ?? self::blank();
        $entry['repo']          = $unit->repo;
        $entry['unitPath']      = $unit->unitPath;
        $entry['lastAttemptAt'] = $at;
        $this->units[$unit->slug] = $entry;
    }

    public function recordOutcome(string $slug, string $outcome, ?string $prUrl, float $costUsd, int $durationSec): void
    {
        $entry                    = $this->units[$slug] ?? self::blank();
        $entry['lastOutcome']     = $outcome;
        $entry['lastPrUrl']       = $prUrl;
        $entry['lastCostUsd']     = $costUsd;
        $entry['lastDurationSec'] = $durationSec;
        $this->units[$slug]       = $entry;
    }

    /** @param list<string> $liveSlugs */
    public function prune(array $liveSlugs): void
    {
        $this->units = array_intersect_key($this->units, array_flip($liveSlugs));
    }

    /** @return array<string, Entry> */
    public function units(): array
    {
        return $this->units;
    }

    /** @return Entry */
    private static function blank(): array
    {
        return [
            'repo'            => '',
            'unitPath'        => '',
            'lastAttemptAt'   => null,
            'lastOutcome'     => null,
            'lastPrUrl'       => null,
            'lastCostUsd'     => null,
            'lastDurationSec' => null,
        ];
    }

    private static function optString(mixed $value): ?string
    {
        return is_string($value) ? $value : null;
    }
}
