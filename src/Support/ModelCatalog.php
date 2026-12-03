<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Model ids, the agent→model mapping and the pricing used for cost estimation. The ids MUST
 * match config/packages/ai.yaml, which is where the agents are actually configured — this class
 * only mirrors them for labelling and pricing.
 */
final class ModelCatalog
{
    public const string CHEAP_MODEL = 'gemini-3-flash-preview';
    public const string PRO_MODEL   = 'gemini-3.1-pro-preview';

    /**
     * USD per 1M tokens (≤200k prompts); thinking tokens bill at the output rate. APPROXIMATE —
     * these are the 2.5 flash/pro rates carried over when the 3.x ids landed (2026-07) without
     * confirmed list prices, and they only feed the informational estimate in summary.log.
     *
     * @var array<string, array{input: float, output: float}>
     */
    private const array PRICES = [
        self::CHEAP_MODEL => ['input' => 0.30, 'output' => 2.50],
        self::PRO_MODEL   => ['input' => 1.25, 'output' => 10.00],
    ];

    /**
     * TokenTracker agent name → model, keyed by the strings the agents pass to record().
     *
     * @var array<string, string>
     */
    private const array AGENT_MODELS = [
        'readme'         => self::CHEAP_MODEL,
        'commit'         => self::CHEAP_MODEL,
        'pr_description' => self::CHEAP_MODEL,
        'code_fixer'     => self::CHEAP_MODEL,
        'code_fixer_pro'     => self::PRO_MODEL,
        'behavior_verifier'  => self::PRO_MODEL,
    ];

    public static function modelName(bool $useExpensiveModel): string
    {
        return $useExpensiveModel ? self::PRO_MODEL : self::CHEAP_MODEL;
    }

    public static function modelForAgent(string $agentName): string
    {
        return self::AGENT_MODELS[$agentName] ?? self::CHEAP_MODEL;
    }

    public static function costUsd(string $agentName, int $inputTokens, int $outputTokens, int $thinkingTokens): float
    {
        $prices = self::PRICES[self::modelForAgent($agentName)];
        return ($inputTokens * $prices['input']
            + ($outputTokens + $thinkingTokens) * $prices['output']) / 1_000_000;
    }
}
