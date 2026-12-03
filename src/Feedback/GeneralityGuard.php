<?php

declare(strict_types=1);

namespace App\Feedback;

/**
 * Rejects a feedback-session change that could leak the private PR into this public repo (forbidden
 * terms, copied text) or touches paths a prompt injection would target. Hunks are parsed by count,
 * not prefix (an added `++ x` renders as `+++ x`); a quoted path fails closed.
 */
final class GeneralityGuard
{
    public const array REJECTED_PATTERNS = [
        '#^\.github/#',
        '#^composer\.(json|lock)$#',
        '#^src/Pipeline/StepRegistry\.php$#',
        '#^bin/#',
        '#^var/#',
        // These change what git or the agent executes.
        '#(^|/)\.gitattributes$#',
        '#(^|/)\.gitmodules$#',
        '#^\.claude/#',
        '#^\.env(\..*)?$#',
    ];

    /** Allowed, but flagged for review. */
    public const array CI_CONFIG_PATTERNS = [
        '#^phpunit\.xml\.dist$#',
        '#^phpstan[^/]*\.neon[^/]*$#',
        '#^phpcs\.xml\.dist$#',
    ];

    private const string STEP_PREFIX = 'src/Step/';

    /**
     * @param string $unifiedDiff `git diff HEAD`, plus a synthetic added-lines diff per untracked file
     * @param list<string> $forbiddenTerms
     * @param list<string> $newFiles paths of untracked files
     * @param list<array{label: string, text: string}> $verbatimSources
     */
    public static function check(
        string $unifiedDiff,
        array $newFiles,
        array $forbiddenTerms,
        SessionResult $result,
        array $verbatimSources = [],
    ): GuardReport {
        $violations = [];
        $touched    = [];
        /** @var list<array{path: string, line: string, block: int}> $added */
        $added      = [];

        self::parse($unifiedDiff, $touched, $added, $violations);

        foreach ($newFiles as $file) {
            $touched[$file] = true;
            if (str_starts_with($file, self::STEP_PREFIX)) {
                $violations[] = 'new step file not allowed: ' . $file;
            }
        }

        $touchesStepLogic = $result->touchesStepLogic;
        $touchesCiConfig  = false;
        foreach (array_keys($touched) as $path) {
            foreach (self::CI_CONFIG_PATTERNS as $pattern) {
                if (preg_match($pattern, (string) $path) === 1) {
                    $touchesCiConfig = true;
                }
            }
            foreach (self::REJECTED_PATTERNS as $pattern) {
                if (preg_match($pattern, $path) === 1) {
                    $violations[] = 'path not allowed: ' . $path;
                    break;
                }
            }
            if (str_starts_with($path, self::STEP_PREFIX)) {
                $touchesStepLogic = true;
            }
        }

        $terms = array_values(array_filter($forbiddenTerms, static fn (string $t): bool => $t !== ''));
        $found = [];
        foreach ($added as $entry) {
            foreach ($terms as $term) {
                if (self::matches($term, $entry['line'])) {
                    $found[$term . "\0" . $entry['path']] = [$term, $entry['path']];
                }
            }
        }
        foreach (array_keys($touched) as $path) {
            foreach ($terms as $term) {
                if (self::matches($term, (string) $path)) {
                    $found[$term . '|path|' . $path] = [$term, 'path ' . $path];
                }
            }
        }
        foreach ($result->texts() as $text) {
            foreach ($terms as $term) {
                if (self::matches($term, $text)) {
                    $found[$term . "\0\0session"] = [$term, 'session output'];
                }
            }
        }
        foreach ($found as [$term, $where]) {
            $violations[] = sprintf('forbidden term "%s" in %s', $term, $where);
        }

        if ($verbatimSources !== []) {
            /** @var array<int, array{label: string, text: string}> $blocks */
            $blocks = [];
            foreach ($added as $entry) {
                if (isset($blocks[$entry['block']])) {
                    $blocks[$entry['block']]['text'] .= "\n" . $entry['line'];
                } else {
                    $blocks[$entry['block']] = ['label' => $entry['path'], 'text' => $entry['line']];
                }
            }
            $outputs = array_values($blocks);
            foreach ($result->texts() as $text) {
                $outputs[] = ['label' => 'session output', 'text' => $text];
            }
            array_push($violations, ...VerbatimOverlap::find($outputs, $verbatimSources));
        }

        return new GuardReport(array_values(array_unique($violations)), $touchesStepLogic, $touchesCiConfig);
    }

    private static function matches(string $term, string $haystack): bool
    {
        return preg_match('/(?<![A-Za-z0-9_])' . preg_quote($term, '/') . '(?![A-Za-z0-9_])/i', $haystack) === 1;
    }

    /**
     * @param array<string, true> $touched
     * @param list<array{path: string, line: string, block: int}> $added
     * @param list<string> $violations
     */
    private static function parse(string $diff, array &$touched, array &$added, array &$violations): void
    {
        $newPath = null;  // path that added lines currently belong to
        $current = 'unknown'; // path of the diff section being read
        $oldLeft = 0;
        $newLeft = 0;
        $block   = 0; // bumped by every line that is not an added line: a run of added lines shares one

        foreach (explode("\n", $diff) as $line) {
            $line = rtrim($line, "\r");
            if (($oldLeft <= 0 && $newLeft <= 0) || ($line[0] ?? '') !== '+') {
                $block++;
            }

            if ($oldLeft > 0 || $newLeft > 0) {
                $first = $line[0] ?? '';
                if (str_starts_with(substr($line, 1), 'Subproject commit ')) {
                    $violations[] = 'submodule not allowed: ' . $current;
                }
                if ($first === '+') {
                    $newLeft--;
                    if ($newPath !== null) {
                        $added[] = ['path' => $newPath, 'line' => substr($line, 1), 'block' => $block];
                    }
                } elseif ($first === '-') {
                    $oldLeft--;
                } elseif ($first === '\\') {
                    // "\ No newline at end of file" belongs to neither side
                } else {
                    $oldLeft--;
                    $newLeft--;
                }
                continue;
            }

            if (preg_match('/^@@ -\d+(?:,(\d+))? \+\d+(?:,(\d+))? @@/', $line, $m) === 1) {
                $oldLeft = (int) (($m[1] ?? '') === '' ? 1 : $m[1]);
                $newLeft = (int) (($m[2] ?? '') === '' ? 1 : $m[2]);
            } elseif (str_starts_with($line, 'diff --git ')) {
                $newPath = null;
                $current = 'unknown';
                $rest = substr($line, 11);
                if (str_contains($rest, '"')) {
                    $violations[] = 'path not allowed: unparseable quoted path in diff header';
                } elseif (preg_match('#^a/(.+) b/\1$#', $rest, $m) === 1) {
                    $touched[$m[1]] = true;
                    $current = $m[1];
                }
            } elseif (preg_match('/^Binary files .* differ$/', $line) === 1 || $line === 'GIT binary patch') {
                $violations[] = 'binary change not allowed: ' . $current;
            } elseif (preg_match('/^(?:(?:new|deleted) file mode|old mode|new mode) 160000$/', $line) === 1
                || preg_match('/^index \S+ 160000$/', $line) === 1
                || preg_match('/^Submodule \S+ /', $line) === 1
            ) {
                // A gitlink has no content to scan.
                $violations[] = 'submodule not allowed: ' . $current;
            } elseif (str_starts_with($line, '--- ') || str_starts_with($line, '+++ ')) {
                $isNew = $line[0] === '+';
                $raw   = substr($line, 4);
                if (str_starts_with($raw, '"')) {
                    $violations[] = 'path not allowed: unparseable quoted path in diff header';
                    $path = null;
                } elseif ($raw === '/dev/null') {
                    $path = null;
                } else {
                    $path = preg_replace('#^[ab]/#', '', $raw);
                    $path = is_string($path) ? preg_replace('/\t.*$/', '', $path) : null;
                    if ($path !== null) {
                        $touched[$path] = true;
                    }
                }
                if ($isNew) {
                    $newPath = $path;
                }
            } elseif (preg_match('/^(?:rename|copy) (from|to) (.*)$/', $line, $m) === 1) {
                if (str_starts_with($m[2], '"')) {
                    $violations[] = 'path not allowed: unparseable quoted path in diff header';
                } else {
                    $touched[$m[2]] = true;
                }
            }
        }

        if ($oldLeft !== 0 || $newLeft !== 0) {
            $violations[] = 'unparseable diff';
        }
    }
}
