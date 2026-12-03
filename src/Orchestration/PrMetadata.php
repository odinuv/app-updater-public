<?php

declare(strict_types=1);

namespace App\Orchestration;

/**
 * The `<!-- app-updater: {...} -->` block ending an automated PR body, parsed by the feedback loop.
 * JSON_HEX_TAG keeps `-->` out of the payload.
 */
final readonly class PrMetadata
{
    private const int VERSION = 1;

    public function __construct(
        public string $updaterSha,
        public string $runUrl,
        public string $slug,
        public string $unitPath,
        public string $outcome,
    ) {
    }

    public function toComment(): string
    {
        $json = json_encode(
            [
                'v'           => self::VERSION,
                'updater_sha' => $this->updaterSha,
                'run_url'     => $this->runUrl,
                'slug'        => $this->slug,
                'unit_path'   => $this->unitPath,
                'outcome'     => $this->outcome,
            ],
            JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE,
        );

        return '<!-- app-updater: ' . $json . ' -->';
    }

    public static function parse(string $prBody): ?self
    {
        // Only the last line is trusted; an earlier block could be forged.
        if (preg_match_all('/<!-- app-updater: ([^<>]*) -->/', $prBody, $m) < 1) {
            return null;
        }

        $data = json_decode((string) end($m[1]), true);
        if (!is_array($data) || ($data['v'] ?? null) !== self::VERSION) {
            return null;
        }

        $fields = [];
        foreach (['updater_sha', 'run_url', 'slug', 'unit_path', 'outcome'] as $key) {
            if (!is_string($data[$key] ?? null)) {
                return null;
            }
            $fields[] = $data[$key];
        }

        return new self(...$fields);
    }
}
