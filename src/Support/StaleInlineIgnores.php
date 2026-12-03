<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Removes inline `phpstan-ignore*` comments that PHPStan reports as matching nothing. An upgrade
 * that sharpens inference (PHPStan 1→2 resolving a `@template T` return, say) leaves such a comment
 * failing as `ignore.unmatchedLine` / `ignore.unmatchedIdentifier`. Both are non-ignorable, so
 * `--generate-baseline` can't absorb them ("Some errors could not be put into baseline") and the
 * baseline-driven fix steps never see them: the build stays red until a full `composer ci`.
 *
 * Removing a comment that suppresses nothing can't surface an error, so this is a deterministic fix.
 * PHPStan reports the line the ignore *targets*: the comment's own line for `-line` and trailing
 * comments, the line below a `-next-line` or standalone `phpstan-ignore` comment. A comment this
 * class can't locate is left alone — the build then fails exactly as it would have.
 */
final class StaleInlineIgnores
{
    /** @var list<string> */
    public const array IDENTIFIERS = ['ignore.unmatchedLine', 'ignore.unmatchedIdentifier'];

    /** True when the phpstan output reports at least one stale inline ignore. */
    public static function reported(string $output): bool
    {
        foreach (self::IDENTIFIERS as $identifier) {
            if (str_contains($output, $identifier)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Stale ignores from `--error-format=json` output, keyed by the path phpstan reported.
     *
     * @return array<string, list<array{line: int, identifier: ?string}>> identifier is the
     *     unmatched one for `ignore.unmatchedIdentifier`, null for `ignore.unmatchedLine`
     */
    public static function fromJson(string $output): array
    {
        // Composer may append "Script phpstan … returned with error code N" with no newline
        // separator, making the concatenated string invalid JSON.
        $output = (string) preg_replace('/Script phpstan[^\n]*/i', '', $output);

        $start = strpos($output, '{"totals"');
        if ($start === false) {
            return [];
        }
        $data = json_decode(substr($output, $start), true);
        if (!is_array($data) || !is_array($data['files'] ?? null)) {
            return [];
        }

        $stale = [];
        foreach ($data['files'] as $path => $file) {
            if (!is_string($path) || !is_array($file) || !is_array($file['messages'] ?? null)) {
                continue;
            }
            foreach ($file['messages'] as $msg) {
                if (!is_array($msg) || !is_int($msg['line'] ?? null)) {
                    continue;
                }
                $id = $msg['identifier'] ?? null;
                $message = is_string($msg['message'] ?? null) ? $msg['message'] : '';
                if ($id === 'ignore.unmatchedLine') {
                    $stale[$path][] = ['line' => $msg['line'], 'identifier' => null];
                } elseif ($id === 'ignore.unmatchedIdentifier'
                    && preg_match('/No error with identifier (\S+) is reported/', $message, $m) === 1
                ) {
                    $stale[$path][] = ['line' => $msg['line'], 'identifier' => $m[1]];
                }
            }
        }

        return $stale;
    }

    /**
     * Applies every stale ignore of one file, bottom-up so a deleted line can't shift a later one.
     *
     * @param list<array{line: int, identifier: ?string}> $stale
     */
    public static function removeAll(string $content, array $stale): string
    {
        usort($stale, fn (array $a, array $b) => $b['line'] <=> $a['line']);
        foreach ($stale as $entry) {
            $content = self::remove($content, $entry['line'], $entry['identifier']);
        }
        return $content;
    }

    /**
     * Drops the ignore targeting $line: the whole comment for a stale `-line` / `-next-line`
     * ($identifier null), or just $identifier from an `phpstan-ignore a, b` list — the whole
     * comment once the list is empty.
     */
    public static function remove(string $content, int $line, ?string $identifier): string
    {
        $lines = explode("\n", $content);
        $target = $line - 1;

        // The comment's own line first (trailing / -line), then the one above (standalone / -next-line).
        $candidates = $identifier === null
            ? [$target => 'ignore-line', $target - 1 => 'ignore-next-line']
            : [$target => 'ignore', $target - 1 => 'ignore'];

        foreach ($candidates as $idx => $kind) {
            if (!isset($lines[$idx])) {
                continue;
            }
            $rewritten = $kind === 'ignore'
                ? self::dropIdentifier($lines[$idx], $identifier ?? '')
                : self::dropComment($lines[$idx], '@phpstan-' . $kind . '\b[^*\n]*');
            if ($rewritten === null) {
                continue;
            }
            if (trim($rewritten) === '') {
                array_splice($lines, $idx, 1);
            } else {
                $lines[$idx] = $rewritten;
            }
            return implode("\n", $lines);
        }

        return $content;
    }

    private static function dropIdentifier(string $line, string $identifier): ?string
    {
        // `phpstan-ignore id1, id2 (reason)` — the -line / -next-line forms take no identifiers.
        $pattern = '/@phpstan-ignore\s+([\w.-]+(?:\s*,\s*[\w.-]+)*)/';
        if (preg_match($pattern, $line, $m, PREG_OFFSET_CAPTURE) !== 1) {
            return null;
        }
        $ids = array_map('trim', explode(',', $m[1][0]));
        $kept = array_values(array_filter($ids, fn (string $id) => $id !== $identifier));
        if (count($kept) === count($ids)) {
            return null;
        }
        if ($kept === []) {
            return self::dropComment($line, '@phpstan-ignore\s+[^*\n]*');
        }

        return substr_replace($line, implode(', ', $kept), $m[1][1], strlen($m[1][0]));
    }

    /** Removes the comment whose body matches $body; null when $line holds no such comment. */
    private static function dropComment(string $line, string $body): ?string
    {
        $patterns = [
            '~\s*/\*+\s*' . $body . '\*/~',      // /* … */ or /** … */ on one line
            '~\s*(?://|#)\s*' . $body . '$~',     // // … or # … to end of line
            '~^\s*\*\s*' . $body . '$~',          //  * … inside a multi-line docblock
        ];
        foreach ($patterns as $pattern) {
            $rewritten = preg_replace($pattern, '', $line, 1, $count);
            if ($count === 1 && $rewritten !== null) {
                return rtrim($rewritten);
            }
        }
        return null;
    }
}
