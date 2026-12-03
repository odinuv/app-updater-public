<?php

declare(strict_types=1);

namespace App\Log;

use App\Support\ModelCatalog;
use Symfony\AI\Platform\TokenUsage\TokenUsageInterface;

/** Accumulates LLM token usage across a run. Shared singleton, injected into every agent. */
final class TokenTracker
{
    private int $inputTokens    = 0;
    private int $outputTokens   = 0;
    private int $thinkingTokens = 0;
    private int $calls          = 0;

    /** @var array<string, array{input: int, output: int, thinking: int, calls: int}> */
    private array $byAgent = [];

    public function record(TokenUsageInterface $usage, string $agentName): void
    {
        $input    = $usage->getPromptTokens() ?? 0;
        $output   = $usage->getCompletionTokens() ?? 0;
        $thinking = $usage->getThinkingTokens() ?? 0;

        $this->inputTokens    += $input;
        $this->outputTokens   += $output;
        $this->thinkingTokens += $thinking;
        $this->calls++;

        if (!isset($this->byAgent[$agentName])) {
            $this->byAgent[$agentName] = ['input' => 0, 'output' => 0, 'thinking' => 0, 'calls' => 0];
        }
        $this->byAgent[$agentName]['input']    += $input;
        $this->byAgent[$agentName]['output']   += $output;
        $this->byAgent[$agentName]['thinking'] += $thinking;
        $this->byAgent[$agentName]['calls']++;
    }

    public function getInputTokens(): int
    {
        return $this->inputTokens;
    }

    public function getOutputTokens(): int
    {
        return $this->outputTokens;
    }

    public function getThinkingTokens(): int
    {
        return $this->thinkingTokens;
    }

    public function getCalls(): int
    {
        return $this->calls;
    }

    /** @return array<string, array{input: int, output: int, thinking: int, calls: int}> */
    public function getByAgent(): array
    {
        return $this->byAgent;
    }

    public function getEstimatedCostUsd(): float
    {
        $total = 0.0;
        foreach ($this->byAgent as $agentName => $data) {
            $total += ModelCatalog::costUsd($agentName, $data['input'], $data['output'], $data['thinking']);
        }
        return $total;
    }
}
