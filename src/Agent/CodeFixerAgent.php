<?php

declare(strict_types=1);

namespace App\Agent;

use App\Log\TokenTracker;
use RuntimeException;
use Symfony\AI\Agent\AgentInterface;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\TokenUsage\TokenUsageInterface;
use Throwable;

final readonly class CodeFixerAgent
{
    public function __construct(
        private readonly AgentInterface $codeFixerAgent,
        private readonly AgentInterface $codeFixerAgentPro,
        private readonly TokenTracker $tokenTracker,
        private readonly string $projectDir,
    ) {
    }

    /** Retargets a Compose / GitHub Actions servicing file at $targetPhpVersion, whole file out. */
    public function updateServicingPhpVersion(
        string $filePath,
        string $fileContent,
        string $subdir,
        string $targetPhpVersion,
        string $dockerfilesContext = '',
        bool $useExpensiveModel = false,
    ): string {
        $dockerfileSection = $dockerfilesContext !== ''
            ? sprintf(
                "\n\nDockerfile(s) the compose services build from (read-only context — do NOT edit these; "
                . "use them to decide whether a PHP_VERSION build arg is actually consumed):\n%s",
                $dockerfilesContext,
            )
            : '';

        $messages = new MessageBag(
            Message::forSystem($this->systemPrompt('servicing')),
            Message::ofUser(sprintf(
                "File: %s\n\nLibrary subdirectory: %s\nTarget PHP version: %s\n\nFile content:\n%s%s",
                $filePath,
                $subdir !== '' ? $subdir : '(repository root)',
                $targetPhpVersion,
                $fileContent,
                $dockerfileSection,
            )),
        );

        return $this->call($messages, $useExpensiveModel);
    }

    /**
     * @param list<array{diff_hunk: string, recorded_at: string}> $memoryExamples
     * @param list<array{diff_hunk: string, reason: string, recorded_at: string}> $rejectionExamples
     */
    public function fixPhpstanErrors(
        string $filePath,
        string $fileContent,
        string $errorsText,
        array $memoryExamples = [],
        bool $useExpensiveModel = false,
        array $rejectionExamples = [],
    ): string {
        $messages = new MessageBag(
            Message::forSystem($this->systemPrompt('phpstan-fix')),
            Message::ofUser(sprintf(
                "File: %s\n\nPHPStan errors to fix (fix ONLY these, do not change anything else):"
                . "\n%s%s%s\nFile content:\n%s",
                $filePath,
                $errorsText,
                $this->buildMemoriesSection($memoryExamples),
                $this->buildRejectionsSection($rejectionExamples),
                $fileContent,
            )),
        );

        return $this->call($messages, $useExpensiveModel);
    }

    /**
     * @param list<array{diff_hunk: string, recorded_at: string}> $memoryExamples
     */
    public function fixMockObjects(
        string $filePath,
        string $fileContent,
        string $noticesText,
        array $memoryExamples = [],
        bool $useExpensiveModel = false,
    ): string {
        $messages = new MessageBag(
            Message::forSystem($this->systemPrompt('mock-objects')),
            Message::ofUser(sprintf(
                "File: %s\n\nPHPUnit notices:\n%s%s\nFile content:\n%s",
                $filePath,
                $noticesText,
                $this->buildMemoriesSection($memoryExamples),
                $fileContent,
            )),
        );

        return $this->call($messages, $useExpensiveModel);
    }

    /**
     * @param list<array{diff_hunk: string, recorded_at: string}> $memoryExamples
     */
    public function fixPhpcsViolations(
        string $filePath,
        string $fileContent,
        string $phpcsOutput,
        array $memoryExamples = [],
        bool $useExpensiveModel = false,
    ): string {
        $messages = new MessageBag(
            Message::forSystem($this->systemPrompt('phpcs-fix')),
            Message::ofUser(sprintf(
                "File: %s\n\nPhpcs violations:\n%s%s\nFile content:\n%s",
                $filePath,
                $phpcsOutput,
                $this->buildMemoriesSection($memoryExamples),
                $fileContent,
            )),
        );

        return $this->call($messages, $useExpensiveModel);
    }

    /**
     * Fixes a test file that a PHPUnit major upgrade broke; whole file out, pro model. $upgrade
     * names the move (e.g. "^9.6 → ^11.5"); $feedback carries the previous attempt's guard
     * problems or the failures it left.
     *
     * @param list<array{diff_hunk: string, recorded_at: string}> $memoryExamples
     */
    public function fixUpgradedTestFailures(
        string $filePath,
        string $fileContent,
        string $upgrade,
        string $failures,
        array $memoryExamples = [],
        string $feedback = '',
    ): string {
        $user = sprintf(
            "PHPUnit upgrade: %s\n\nFile: %s\n\nFailing tests in this file:\n%s\n%s\nFile content:\n%s",
            $upgrade,
            $filePath,
            $failures,
            $this->buildMemoriesSection($memoryExamples),
            $fileContent,
        );
        if ($feedback !== '') {
            $user .= "\n\nYour previous attempt was rejected:\n" . $feedback;
        }

        return $this->call(
            new MessageBag(Message::forSystem($this->systemPrompt('phpunit-upgrade-fix')), Message::ofUser($user)),
            useExpensiveModel: true,
        );
    }

    /**
     * Rewrites an Apache app Dockerfile for RoadRunner, after the skeleton's shape; whole file out.
     * $feedback carries the previous attempt's guard or `docker build` errors.
     */
    public function migrateDockerfileToRoadrunner(
        string $appDockerfile,
        string $skeletonDockerfile,
        string $feedback = '',
    ): string {
        $user = sprintf(
            "Application Dockerfile:\n%s\n\nSkeleton Dockerfile (reference):\n%s",
            $appDockerfile,
            $skeletonDockerfile,
        );
        if ($feedback !== '') {
            $user .= "\n\nYour previous attempt was rejected:\n" . $feedback;
        }

        return $this->call(
            new MessageBag(Message::forSystem($this->systemPrompt('roadrunner-dockerfile')), Message::ofUser($user)),
            useExpensiveModel: true,
        );
    }

    /**
     * False only on a confident REJECT. Fails open on any exception or unparseable response — a
     * flaky verifier must never block a legitimate fix.
     */
    public function verifyBehaviorPreserved(string $filePath, string $diff, string $errorsText): bool
    {
        $messages = new MessageBag(
            Message::forSystem($this->systemPrompt('behavior-verifier')),
            Message::ofUser(sprintf(
                "File: %s\n\nPHPStan error being fixed:\n%s\n\nUnified diff (original -> fixed):\n%s",
                $filePath,
                $errorsText,
                $diff,
            )),
        );

        try {
            $result = $this->codeFixerAgentPro->call($messages);
            $usage = $result->getMetadata()->get('token_usage');
            if ($usage instanceof TokenUsageInterface) {
                $this->tokenTracker->record($usage, 'behavior_verifier');
            }
            $content = $result->getContent();
            return $this->parseVerdict(is_string($content) ? $content : '');
        } catch (Throwable) {
            return true;
        }
    }

    /** Loads a system prompt from instructions/, the same way CommitAgent and ReadmeAgent do. */
    private function systemPrompt(string $name): string
    {
        $path = sprintf('%s/instructions/agent-instructions-%s.md', $this->projectDir, $name);
        $contents = file_get_contents($path);
        if ($contents === false) {
            throw new RuntimeException(sprintf('Cannot read system prompt "%s"', $path));
        }

        return $contents;
    }

    private function parseVerdict(string $raw): bool
    {
        return preg_match('/VERDICT:\s*REJECT/i', $raw) !== 1;
    }

    private function call(MessageBag $messages, bool $useExpensiveModel = false): string
    {
        $agent = $useExpensiveModel ? $this->codeFixerAgentPro : $this->codeFixerAgent;
        $result = $agent->call($messages);
        $usage = $result->getMetadata()->get('token_usage');
        if ($usage instanceof TokenUsageInterface) {
            $this->tokenTracker->record($usage, $useExpensiveModel ? 'code_fixer_pro' : 'code_fixer');
        }
        $content = $result->getContent();
        return $this->extractPhpContent(is_string($content) ? $content : '');
    }

    /** @param list<array{diff_hunk: string, recorded_at: string}> $examples */
    private function buildMemoriesSection(array $examples): string
    {
        if ($examples === []) {
            return "\n";
        }

        $section = "\n## Examples from memory (how similar errors were fixed previously):\n";
        foreach ($examples as $i => $example) {
            $section .= sprintf(
                "\n### Example %d\n```diff\n%s\n```\n",
                $i + 1,
                rtrim($example['diff_hunk']),
            );
        }
        return $section . "\n";
    }

    /** @param list<array{diff_hunk: string, reason: string, recorded_at: string}> $rejections */
    private function buildRejectionsSection(array $rejections): string
    {
        if ($rejections === []) {
            return '';
        }

        $section = "\n## Previously rejected for this error type — do NOT repeat these:\n";
        foreach ($rejections as $i => $rejection) {
            $section .= sprintf(
                "\n### Rejected %d (reason: %s)\n```diff\n%s\n```\n",
                $i + 1,
                $rejection['reason'],
                rtrim($rejection['diff_hunk']),
            );
        }
        return $section . "\n";
    }

    /**
     * Strips the ```php fences the LLM adds despite instructions, leaving the raw file. The result
     * is a whole file, so it ends in one newline: trimming used to drop it, and an unchanged
     * answer then differed from the original by that byte alone
     */
    private function extractPhpContent(string $raw): string
    {
        $raw = trim($raw);

        if (preg_match('/^```(?:\w+)?\s*\n(.*)/s', $raw, $matches)) {
            $raw = $matches[1];
            $raw = (string) preg_replace('/\n```\s*$/', '', $raw);
        }

        $raw = trim($raw);

        return $raw === '' ? '' : $raw . "\n";
    }
}
