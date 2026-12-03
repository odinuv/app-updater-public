<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Support\ModelCatalog;
use PHPUnit\Framework\TestCase;

final class ModelCatalogTest extends TestCase
{
    public function testBehaviorVerifierIsBilledAtProRates(): void
    {
        self::assertSame(ModelCatalog::PRO_MODEL, ModelCatalog::modelForAgent('behavior_verifier'));
    }

    public function testVerifierCostUsesProPricing(): void
    {
        // 1M input + 1M output at the pro rates (1.25 + 10.00).
        self::assertSame(11.25, round(ModelCatalog::costUsd('behavior_verifier', 1_000_000, 1_000_000, 0), 2));
    }

    public function testCommitAgentStaysOnTheCheapModel(): void
    {
        self::assertSame(ModelCatalog::CHEAP_MODEL, ModelCatalog::modelForAgent('commit'));
    }
}
