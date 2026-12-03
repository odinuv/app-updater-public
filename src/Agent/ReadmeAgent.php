<?php

declare(strict_types=1);

namespace App\Agent;

use App\Log\TokenTracker;
use App\Support\ShellRunner;
use Symfony\AI\Agent\AgentInterface;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\TokenUsage\TokenUsageInterface;

final readonly class ReadmeAgent
{
    public function __construct(
        private AgentInterface $readmeAgent,
        private string $projectDir,
        private TokenTracker $tokenTracker,
        private ShellRunner $shell,
    ) {
    }

    public function run(string $workDir): string
    {
        $readmeResult = $this->runReadmePass($workDir);

        if ($this->mentionsContainerCommand($readmeResult)) {
            return $readmeResult;
        }

        // Only the host default (or no README). Monorepos especially run their build inside a
        // Compose service, so derive the command from the container/CI config instead.
        $envContext = $this->gatherBuildEnvContext($workDir);
        if ($envContext === null) {
            return $readmeResult;
        }

        $envResult = $this->runBuildEnvPass($envContext);

        return $this->mentionsContainerCommand($envResult) ? $envResult : $readmeResult;
    }

    private function runReadmePass(string $workDir): string
    {
        $instructions = file_get_contents($this->projectDir . '/instructions/agent-instructions-readme.md');

        $readmePath = rtrim($workDir, '/\\') . '/README.md';
        if (!file_exists($readmePath)) {
            return 'No README.md found in this repository.';
        }

        $readmeContent = file_get_contents($readmePath);

        return $this->call((string) $instructions, (string) $readmeContent);
    }

    private function runBuildEnvPass(string $envContext): string
    {
        $instructions = file_get_contents($this->projectDir . '/instructions/agent-instructions-build-env.md');

        return $this->call((string) $instructions, $envContext);
    }

    private function call(string $systemPrompt, string $userMessage): string
    {
        $messages = new MessageBag(
            Message::forSystem($systemPrompt),
            Message::ofUser($userMessage),
        );

        $result = $this->readmeAgent->call($messages);
        $usage  = $result->getMetadata()->get('token_usage');
        if ($usage instanceof TokenUsageInterface) {
            $this->tokenTracker->record($usage, 'readme');
        }

        $content = $result->getContent();
        return is_string($content) ? $content : '';
    }

    /** True when the result's COMPOSER_COMMAND is containerized rather than host `composer`. */
    private function mentionsContainerCommand(string $result): bool
    {
        foreach (explode("\n", $result) as $line) {
            $line = trim($line);
            if (str_starts_with($line, 'COMPOSER_COMMAND:')) {
                $value = trim(substr($line, strlen('COMPOSER_COMMAND:')));
                return str_contains($value, 'docker');
            }
        }
        return false;
    }

    /**
     * The container/CI configuration the build-env pass reasons over: the root compose file plus
     * the workflows mentioning this library. Null when there is nothing to detect beyond the
     * host default — no git checkout, no compose file, or not a subdirectory build.
     */
    public function gatherBuildEnvContext(string $workDir): ?string
    {
        $rootResult = $this->shell->run($workDir, 'git rev-parse --show-toplevel');
        if (!$rootResult->successful()) {
            return null;
        }
        $root = trim($rootResult->output);
        if ($root === '' || !is_dir($root)) {
            return null;
        }

        $composeFile = $this->findComposeFile($root);
        if ($composeFile === null) {
            return null;
        }

        $prefixResult = $this->shell->run($workDir, 'git rev-parse --show-prefix');
        $prefix = $prefixResult->successful() ? trim($prefixResult->output, "/ \t\n\r") : '';

        $parts = [];
        $parts[] = $prefix !== ''
            ? "Library subdirectory (relative to repo root): {$prefix}"
            : 'The library is at the repository root.';

        $parts[] = '## ' . basename($composeFile) . "\n" . (string) file_get_contents($composeFile);

        foreach ($this->findRelevantWorkflows($root, $prefix) as $wf) {
            $parts[] = '## .github/workflows/' . basename($wf) . "\n" . (string) file_get_contents($wf);
        }

        return implode("\n\n", $parts);
    }

    private function findComposeFile(string $root): ?string
    {
        foreach (['docker-compose.yml', 'docker-compose.yaml', 'compose.yml', 'compose.yaml'] as $name) {
            $path = $root . '/' . $name;
            if (file_exists($path)) {
                return $path;
            }
        }
        return null;
    }

    /**
     * Workflow files mentioning the library's directory — the lib CI workflow
     * is the authoritative source of the run command. Falls back to every workflow on no match.
     *
     * @return list<string>
     */
    private function findRelevantWorkflows(string $root, string $prefix): array
    {
        $dir = $root . '/.github/workflows';
        if (!is_dir($dir)) {
            return [];
        }

        $all = array_merge(
            (array) glob($dir . '/*.yml'),
            (array) glob($dir . '/*.yaml'),
        );
        /** @var list<string> $all */
        $all = array_values(array_filter($all, 'is_string'));

        $needle = $prefix !== '' ? basename($prefix) : '';
        if ($needle === '') {
            return $all;
        }

        $matched = array_values(array_filter(
            $all,
            fn (string $wf): bool => str_contains(basename($wf), $needle)
                || str_contains((string) file_get_contents($wf), $needle),
        ));

        return $matched !== [] ? $matched : $all;
    }
}
