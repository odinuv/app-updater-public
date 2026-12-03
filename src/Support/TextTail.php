<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Keeps the end of a long text, where tool output puts the error.
 */
final class TextTail
{
    public const string MARKER = '…(truncated)';

    /**
     * The last $maxChars characters of $text, prefixed with {@see MARKER} on its own line when
     * anything was cut. Character-based, so a multibyte sequence is never split.
     */
    public static function tail(string $text, int $maxChars): string
    {
        if (mb_strlen($text, 'UTF-8') <= $maxChars) {
            return $text;
        }

        return self::MARKER . "\n" . mb_substr($text, -$maxChars, null, 'UTF-8');
    }
}
