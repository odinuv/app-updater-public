<?php

declare(strict_types=1);

namespace App\Support;

use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

final readonly class ShellRunner
{
    public function __construct(
        #[Autowire(service: 'monolog.logger.agent')] private LoggerInterface $logger,
    ) {
    }

    public function run(string $workDir, string $command): ShellResult
    {
        $escapedDir = escapeshellarg($workDir);
        $fullCommand = sprintf('cd %s && %s 2>&1', $escapedDir, $command);

        $this->logger->info('Shell: run — start', ['command' => $command]);
        $start = microtime(true);

        exec($fullCommand, $outputLines, $exitCode);
        $output = implode("\n", $outputLines);

        $this->logger->info('Shell: run — done', [
            'command'    => $command,
            'exit_code'  => $exitCode,
            'duration_s' => round(microtime(true) - $start, 1),
            'output'     => $output,
        ]);

        return new ShellResult($exitCode, $output);
    }

    /**
     * Git-modified and untracked paths, relative to workDir.
     *
     * `--relative` matters when workDir is a subdirectory of the repo: without it the diff
     * prints repo-root-relative paths, which a later `git add` from workDir resolves against
     * the subdir and stages nothing. At the repo root it is a no-op.
     *
     * @return list<string>
     */
    public function getChangedFiles(string $workDir): array
    {
        $escapedDir = escapeshellarg($workDir);
        exec(sprintf('cd %s && git diff HEAD --name-only --relative 2>&1', $escapedDir), $modified);
        exec(sprintf('cd %s && git ls-files --others --exclude-standard 2>&1', $escapedDir), $untracked);

        return array_values(array_unique(array_merge($modified, $untracked)));
    }
}
