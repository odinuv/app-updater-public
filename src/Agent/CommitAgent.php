<?php

declare(strict_types=1);

namespace App\Agent;

use App\Log\TokenTracker;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Symfony\AI\Agent\AgentInterface;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\TokenUsage\TokenUsageInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Throwable;

final readonly class CommitAgent
{
    public function __construct(
        private AgentInterface $commitAgent,
        private string $projectDir,
        private TokenTracker $tokenTracker,
        #[Autowire(service: 'monolog.logger.agent')] private LoggerInterface $logger,
    ) {
    }

    /**
     * @param list<string> $changedFiles Relative paths to stage; if empty the summary is not parsed.
     */
    public function run(string $stepName, string $workDir, string $updateSummary, array $changedFiles = []): string
    {
        $escapedDir = escapeshellarg($workDir);

        $files = array_values($changedFiles !== [] ? $changedFiles : $this->parseChangedFiles($updateSummary));
        foreach ($files as $file) {
            exec(sprintf('cd %s && git add -- %s 2>&1', $escapedDir, escapeshellarg($file)));
        }

        exec(sprintf('cd %s && git diff --cached --name-only 2>&1', $escapedDir), $stagedFiles);
        if ($stagedFiles === []) {
            return 'Nothing to commit — working tree already clean after staging reported files.';
        }

        // A flaky model must not cost a successful step its commit, so any failure here falls
        // back to a deterministic template.
        $commitMessage = $this->generateMessage($stepName, $updateSummary, $files);

        // Through a file, not `-m`: on Windows escapeshellarg() throws past 8192 bytes, and an
        // LLM message summarising a large step can exceed that.
        $messageFile = tempnam(sys_get_temp_dir(), 'commit-msg-');
        if ($messageFile === false) {
            throw new RuntimeException('Cannot create a temporary file for the commit message');
        }
        try {
            file_put_contents($messageFile, $commitMessage);
            exec(
                sprintf('cd %s && git commit -F %s 2>&1', $escapedDir, escapeshellarg($messageFile)),
                $commitOutput,
                $commitCode,
            );
        } finally {
            @unlink($messageFile);
        }

        if ($commitCode !== 0) {
            return sprintf(
                'Commit failed (exit %d): %s',
                $commitCode,
                implode("\n", $commitOutput),
            );
        }

        return sprintf("Committed: %s\n%s", $commitMessage, implode("\n", $commitOutput));
    }

    /**
     * @param list<string> $files
     */
    private function generateMessage(string $stepName, string $updateSummary, array $files): string
    {
        try {
            $instructions = file_get_contents($this->projectDir . '/instructions/agent-instructions-commit.md');
            $messages = new MessageBag(
                Message::forSystem((string) $instructions),
                Message::ofUser($updateSummary),
            );
            $result = $this->commitAgent->call($messages);
            $usage  = $result->getMetadata()->get('token_usage');
            if ($usage instanceof TokenUsageInterface) {
                $this->tokenTracker->record($usage, 'commit');
            }
            $content       = $result->getContent();
            $commitMessage = trim(is_string($content) ? $content : '');

            if ($commitMessage === '') {
                throw new RuntimeException('LLM returned empty commit message');
            }

            return $commitMessage;
        } catch (Throwable $e) {
            $template = $this->templateMessage($stepName, $files);
            $this->logger->warning('CommitAgent: LLM call failed, using template fallback', [
                'step'     => $stepName,
                'error'    => $e->getMessage(),
                'template' => $template,
            ]);
            return $template;
        }
    }

    /**
     * `<step>: update <a>, <b>, <c>`, with a `(+N more)` suffix past three files.
     *
     * @param list<string> $files
     */
    private function templateMessage(string $stepName, array $files): string
    {
        if ($files === []) {
            return $stepName;
        }

        $basenames = array_values(array_unique(array_map('basename', $files)));

        if (count($basenames) <= 3) {
            return sprintf('%s: update %s', $stepName, implode(', ', $basenames));
        }

        return sprintf(
            '%s: update %s (+%d more)',
            $stepName,
            implode(', ', array_slice($basenames, 0, 3)),
            count($basenames) - 3,
        );
    }

    /**
     * File paths from a SUCCESS report's "Files changed:" block, globs resolved to their
     * base directory.
     *
     * @return string[]
     */
    private function parseChangedFiles(string $updateSummary): array
    {
        if (!preg_match('/^Files changed:\n((?:\s+.+\n?)+)/m', $updateSummary, $matches)) {
            return [];
        }

        $files = [];
        foreach (explode("\n", trim($matches[1])) as $line) {
            $line = (string) preg_replace('/^\s+(?:-\s+)?/', '', $line);
            // Trailing notes like "(version constraint updated)".
            $line = trim((string) preg_replace('/\s+\(.*?\)$/', '', trim($line)));

            if ($line === '') {
                continue;
            }

            if (str_contains($line, '*')) {
                // Base directory only, so a glob can't stage unrelated files.
                $baseDir = rtrim(explode('*', $line)[0], '/');
                if ($baseDir !== '') {
                    $files[] = $baseDir;
                }
            } else {
                $files[] = $line;
            }
        }

        return array_unique($files);
    }
}
