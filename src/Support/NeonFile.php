<?php

declare(strict_types=1);

namespace App\Support;

use Nette\Neon\Neon;
use RuntimeException;

final class NeonFile
{
    /**
     * Keys an `ignoreErrors` entry may carry and still be a blanket category suppressor. Anything
     * pinning a path or a message is a specific occurrence, which belongs in the baseline.
     *
     * @var list<string>
     */
    private const array BLANKET_IGNORE_KEYS = ['identifier', 'identifiers', 'reportUnmatched'];

    /** @var array<string, mixed> */
    private array $data;

    private function __construct(string $content)
    {
        $decoded = Neon::decode($content);
        /** @var array<string, mixed> $arr */
        $arr = is_array($decoded) ? $decoded : [];
        $this->data = $arr;
    }

    public static function read(string $path): self
    {
        if (!file_exists($path)) {
            throw new RuntimeException(sprintf('NEON file not found: %s', $path));
        }
        return new self((string) file_get_contents($path));
    }

    public static function empty(): self
    {
        return new self('');
    }

    public static function fromString(string $content): self
    {
        return new self($content);
    }

    public function write(string $path): void
    {
        $data = $this->data;

        // An empty key like a bare `ignoreErrors:` decodes to null and would re-encode as
        // `ignoreErrors: null`, which PHPStan rejects — it wants an array or nothing.
        if (isset($data['parameters']) && is_array($data['parameters'])) {
            $data['parameters'] = array_filter(
                $data['parameters'],
                static fn (mixed $v): bool => $v !== null,
            );
        }

        file_put_contents($path, self::toSpaceIndentedNeon($data));
    }

    /** Idempotently adds $path to `includes`; true when it wasn't already there. */
    public function addInclude(string $path): bool
    {
        $raw = $this->get('includes');
        $includes = is_array($raw) ? $raw : [];
        if (in_array($path, $includes, true)) {
            return false;
        }
        $includes[] = $path;
        $this->set('includes', $includes);
        return true;
    }

    /**
     * Block NEON with **space** indentation: `Neon::encode(BLOCK)` uses tabs, and NEON forbids
     * mixing the two. Converting the leading tabs wholesale is safe — only indentation uses them.
     *
     * @param array<string, mixed> $data
     */
    private static function toSpaceIndentedNeon(array $data): string
    {
        $neon = Neon::encode($data, Neon::BLOCK);

        return (string) preg_replace_callback(
            '/^\t+/m',
            static fn (array $m): string => str_repeat('    ', strlen($m[0])),
            $neon,
        );
    }

    public function has(string $key): bool
    {
        return array_key_exists($key, $this->data);
    }

    public function get(string $key): mixed
    {
        return $this->data[$key] ?? null;
    }

    public function set(string $key, mixed $value): void
    {
        $this->data[$key] = $value;
    }

    public function remove(string $key): void
    {
        unset($this->data[$key]);
    }

    /**
     * Removes the named keys from the nested `parameters` block; true if anything went. Used for
     * parameters a PHPStan major dropped, which otherwise abort the analyser with
     * "Unexpected item 'parameters › …'" before it runs.
     *
     * @param list<string> $names
     */
    public function removeParameters(array $names): bool
    {
        $params = $this->get('parameters');
        if (!is_array($params)) {
            return false;
        }

        $removed = false;
        foreach ($names as $name) {
            if (array_key_exists($name, $params)) {
                unset($params[$name]);
                $removed = true;
            }
        }

        if ($removed) {
            $this->set('parameters', $params);
        }

        return $removed;
    }

    /**
     * Drops `excludePaths` entries naming a file or directory that no longer exists under
     * `$baseDir` (the config file's directory, which PHPStan resolves them against); true if
     * anything went. PHPStan 1 skipped such entries, PHPStan 2 aborts with "Invalid entry in
     * excludePaths" before it analyses anything. Patterns, `%param%`-based paths and entries
     * already marked optional with `(?)` are left alone — PHPStan accepts those as they are.
     * Handles both the plain-list and the `analyse:` / `analyseAndScan:` forms.
     */
    public function removeMissingExcludePaths(string $baseDir): bool
    {
        $params = $this->get('parameters');
        if (!is_array($params) || !is_array($params['excludePaths'] ?? null)) {
            return false;
        }

        $excludes = $params['excludePaths'];
        $isMissing = static fn (mixed $entry): bool => is_string($entry)
            && strpbrk($entry, '*?[%') === false
            && !file_exists(str_starts_with($entry, '/') ? $entry : $baseDir . '/' . $entry);

        $removed = false;
        $prune = static function (array $list) use ($isMissing, &$removed): array {
            $kept = array_values(array_filter($list, static fn (mixed $entry): bool => !$isMissing($entry)));
            $removed = $removed || $kept !== array_values($list);
            return $kept;
        };

        if (array_is_list($excludes)) {
            $excludes = $prune($excludes);
        } else {
            foreach ($excludes as $key => $list) {
                if (is_array($list)) {
                    $excludes[$key] = $prune($list);
                }
            }
        }

        if ($removed) {
            $params['excludePaths'] = $excludes;
            $this->set('parameters', $params);
        }

        return $removed;
    }

    /** @return list<string> */
    public function getTopLevelKeys(): array
    {
        return array_keys($this->data);
    }

    /**
     * Layers the skeleton over this neon file — the skeleton wins where both set a key, and
     * everything only the target sets survives:
     * - 'parameters': per-parameter overlay (the skeleton's `level` / `paths` win; the target's
     *   `doctrine.objectManagerLoader`, `symfony.consoleApplicationLoader`, … stay). The two
     *   `ignoreErrors` lists are unioned, then cut down to blanket entries
     *   ({@see removeSpecificIgnores()}).
     * - 'includes': the skeleton's list, then the target's entries it lacks (the baseline, a
     *   `rules.neon`, a strict-rules include).
     * - any other top-level key: the skeleton's value if it has one, else the target's
     *   (a custom `services:` block keeps its rules).
     *
     * The overlay is one level deep on purpose: a recursive merge would splice list values
     * like `paths` index by index.
     */
    public function mergeFromSkeleton(NeonFile $skeleton): void
    {
        foreach ($skeleton->getTopLevelKeys() as $key) {
            $value = $skeleton->get($key);
            if ($key === 'includes') {
                $this->mergeIncludes(is_array($value) ? $value : []);
            } elseif ($key === 'parameters' && is_array($value)) {
                $this->mergeParameters($value);
            } else {
                $this->set($key, $value);
            }
        }

        $this->removeSpecificIgnores();
    }

    /**
     * Drops every `ignoreErrors` entry that pins a path or a message, keeping only blanket
     * category suppressors such as `- identifier: missingType.iterableValue`. The specific ones
     * belong in the baseline — the regen that follows a config change pins them there, where the
     * fix steps can see and work them off. A blanket one stays: a baseline only pins today's
     * occurrences, while new code re-triggers the category. True when anything went.
     */
    public function removeSpecificIgnores(): bool
    {
        $params = $this->get('parameters');
        if (!is_array($params) || !array_key_exists('ignoreErrors', $params)) {
            return false;
        }

        $entries = is_array($params['ignoreErrors']) ? $params['ignoreErrors'] : [];
        $kept = array_values(array_filter($entries, self::isBlanketIgnore(...)));
        if ($kept === $entries) {
            return false;
        }

        if ($kept === []) {
            unset($params['ignoreErrors']);
        } else {
            $params['ignoreErrors'] = $kept;
        }
        $this->set('parameters', $params);

        return true;
    }

    private static function isBlanketIgnore(mixed $entry): bool
    {
        return is_array($entry)
            && (isset($entry['identifier']) || isset($entry['identifiers']))
            && array_diff(array_keys($entry), self::BLANKET_IGNORE_KEYS) === [];
    }

    /**
     * @param array<mixed> $skeletonParams
     */
    private function mergeParameters(array $skeletonParams): void
    {
        $raw = $this->get('parameters');
        $params = is_array($raw) ? $raw : [];

        $ignores = is_array($params['ignoreErrors'] ?? null) ? $params['ignoreErrors'] : [];
        $skeletonIgnores = is_array($skeletonParams['ignoreErrors'] ?? null) ? $skeletonParams['ignoreErrors'] : [];
        foreach ($skeletonIgnores as $entry) {
            if (!in_array($entry, $ignores, true)) {
                $ignores[] = $entry;
            }
        }

        $merged = array_replace($params, $skeletonParams);
        if ($ignores === []) {
            unset($merged['ignoreErrors']);
        } else {
            $merged['ignoreErrors'] = $ignores;
        }
        $this->set('parameters', $merged);
    }

    /**
     * @param array<mixed> $skeletonIncludes
     */
    private function mergeIncludes(array $skeletonIncludes): void
    {
        $existingRaw = $this->get('includes');
        $existing = is_array($existingRaw) ? $existingRaw : [];

        $merged = $skeletonIncludes;
        foreach ($existing as $entry) {
            if (!in_array($entry, $merged, true)) {
                $merged[] = $entry;
            }
        }

        $this->set('includes', $merged);
    }

    public function ensureBaselineIncluded(): void
    {
        if ($this->isBaselineIncluded()) {
            return;
        }
        $raw = $this->get('includes');
        $includes = is_array($raw) ? $raw : [];
        $includes[] = 'phpstan-baseline.neon';
        $this->set('includes', $includes);
    }

    /**
     * Drops the phpstan-baseline.neon entry from `includes`, and `includes` itself if that was
     * the only one. Keeps the config valid when phpstan wrote no baseline (zero errors).
     */
    public function removeBaselineInclude(): void
    {
        $raw = $this->get('includes');
        if (!is_array($raw)) {
            return;
        }
        $filtered = [];
        foreach ($raw as $entry) {
            if (is_string($entry) && str_contains($entry, 'phpstan-baseline.neon')) {
                continue;
            }
            $filtered[] = $entry;
        }
        if ($filtered === []) {
            $this->remove('includes');
        } else {
            $this->set('includes', $filtered);
        }
    }

    private function isBaselineIncluded(): bool
    {
        $raw = $this->get('includes');
        $includes = is_array($raw) ? $raw : [];
        foreach ($includes as $entry) {
            if (is_string($entry) && str_contains($entry, 'phpstan-baseline.neon')) {
                return true;
            }
        }
        return false;
    }
}
