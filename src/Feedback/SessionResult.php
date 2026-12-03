<?php

declare(strict_types=1);

namespace App\Feedback;

/**
 * The feedback session's `out.json`. It is LLM-written, so malformed input degrades to "no change"
 * instead of throwing.
 */
final readonly class SessionResult
{
    /**
     * @param list<array{commentId: int, rule: string, files: list<string>}> $rules
     * @param list<array{commentId: int, reason: string}> $ignored
     */
    public function __construct(
        public bool $changed,
        public string $title,
        public array $rules,
        public array $ignored,
        public ?string $newFixerNeeded,
        public bool $touchesStepLogic,
    ) {
    }

    public static function noChange(): self
    {
        return new self(false, '', [], [], null, false);
    }

    public static function load(string $path): self
    {
        $raw  = is_file($path) ? file_get_contents($path) : false;
        $data = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($data)
            || !is_bool($data['changed'] ?? null)
            || !is_string($data['title'] ?? null)
            || !is_array($data['rules'] ?? null)
            || !is_array($data['ignored'] ?? null)
        ) {
            return self::noChange();
        }

        $fixer = $data['newFixerNeeded'] ?? null;
        $steps = $data['touchesStepLogic'] ?? false;
        if (($fixer !== null && !is_string($fixer)) || !is_bool($steps)) {
            return self::noChange();
        }

        $rules = [];
        foreach ($data['rules'] as $rule) {
            if (!is_array($rule) || !is_int($rule['commentId'] ?? null) || !is_string($rule['rule'] ?? null)
                || !is_array($rule['files'] ?? null)
            ) {
                return self::noChange();
            }
            $files = [];
            foreach ($rule['files'] as $file) {
                if (!is_string($file)) {
                    return self::noChange();
                }
                $files[] = $file;
            }
            $rules[] = ['commentId' => $rule['commentId'], 'rule' => $rule['rule'], 'files' => $files];
        }

        $ignored = [];
        foreach ($data['ignored'] as $item) {
            if (!is_array($item) || !is_int($item['commentId'] ?? null) || !is_string($item['reason'] ?? null)) {
                return self::noChange();
            }
            $ignored[] = ['commentId' => $item['commentId'], 'reason' => $item['reason']];
        }

        return new self($data['changed'], $data['title'], $rules, $ignored, $fixer, $steps);
    }

    /** @return list<string> every free-text field */
    public function texts(): array
    {
        $texts = [$this->title];
        foreach ($this->rules as $rule) {
            $texts[] = $rule['rule'];
            array_push($texts, ...$rule['files']);
        }
        foreach ($this->ignored as $item) {
            $texts[] = $item['reason'];
        }
        if ($this->newFixerNeeded !== null) {
            $texts[] = $this->newFixerNeeded;
        }

        return $texts;
    }
}
