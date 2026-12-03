<?php

declare(strict_types=1);

namespace App\Feedback;

/**
 * Runs git without a shell, overriding config so a `.git/config` written by the feedback session
 * cannot alter the diff, run hooks or hide untracked files.
 */
final class SafeGit
{
    /**
     * @param list<string> $args
     * @return string|null stdout, or null when git fails
     */
    public static function run(string $workDir, array $args): ?string
    {
        $cmd = [
            'git', '-c', 'core.quotepath=false', '-c', 'diff.noprefix=false', '-c', 'diff.mnemonicPrefix=false',
            '-c', 'core.fsmonitor=false', '-c', 'core.hooksPath=/dev/null', '-c', 'diff.external=',
            '-c', 'core.excludesFile=',
            '-C', $workDir, ...$args,
        ];
        $null = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
        $proc = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['file', $null, 'w']], $pipes);
        if (!is_resource($proc)) {
            return null;
        }
        $out = stream_get_contents($pipes[1]);
        fclose($pipes[1]);

        return proc_close($proc) === 0 && is_string($out) ? $out : null;
    }
}
