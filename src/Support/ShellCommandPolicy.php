<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Allowlist validation for the shell commands ReadmeAgent extracts from a target's README. Those
 * strings are interpolated unescaped into every command the pipeline runs, so a README — or a
 * hallucinating model — carrying shell metacharacters would execute arbitrary code on the host.
 *
 * Allowlist, not denylist: only letters, digits, spaces and the punctuation legitimately seen in
 * composer/docker invocations (.-/_=:@), which excludes every breakout character by construction.
 */
final class ShellCommandPolicy
{
    public static function isSafeCommand(string $command): bool
    {
        $command = trim($command);
        return $command !== '' && preg_match('#^[A-Za-z0-9 ./_=:@-]+$#', $command) === 1;
    }
}
