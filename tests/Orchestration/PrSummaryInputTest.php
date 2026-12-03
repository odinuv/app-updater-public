<?php

declare(strict_types=1);

namespace App\Tests\Orchestration;

use App\Orchestration\PrSummaryInput;
use App\Orchestration\StepRow;
use PHPUnit\Framework\TestCase;

final class PrSummaryInputTest extends TestCase
{
    public function testRenderIsDeterministicAndContainsChanges(): void
    {
        $input = new PrSummaryInput(
            'acme-svc',
            [new StepRow('symfony', 'success', 12.5, 'b', 'a'), new StepRow('doctrine', 'build_failed', 3.0, '', 'b')],
            ['symfony' => ['symfony/console' => ['from' => '^6.4', 'to' => '^7.3']]],
            ['chore: bump symfony'],
            'doctrine/orm 2.x 3.x',
            'doctrine',
            'resolution conflict',
        );

        $out = $input->render();

        self::assertSame($out, $input->render());
        self::assertStringContainsString('symfony/console: ^6.4 -> ^7.3', $out);
        self::assertStringContainsString('doctrine', $out);
        self::assertStringContainsString('resolution conflict', $out);
        self::assertStringContainsString('doctrine/orm 2.x 3.x', $out);
        self::assertStringContainsString('chore: bump symfony', $out);
        self::assertStringContainsString('acme-svc', $out);
    }

    public function testRenderHandlesEmptyOptionalParts(): void
    {
        $out = (new PrSummaryInput('x', [], [], [], null, null, null))->render();

        self::assertStringContainsString('Halted at: none', $out);
    }

    public function testRenderTailTruncatesFreeText(): void
    {
        $long = 'HEAD' . str_repeat('x', 10000) . 'TAIL';
        $out  = (new PrSummaryInput('x', [], [], [], $long, 'phpunit', $long))->render();

        self::assertStringNotContainsString('HEAD', $out);
        self::assertSame(2, substr_count($out, 'TAIL'));
        self::assertLessThan(2 * PrSummaryInput::MAX_TEXT_CHARS + 500, strlen($out));
    }

    public function testRenderListsFindings(): void
    {
        $text = (new PrSummaryInput(
            'drachenfunke',
            [],
            [],
            [],
            null,
            null,
            null,
            ['a/b 2.0.0 → 1.0.0 (downgrade)'],
            [],
        ))->render();

        self::assertStringContainsString("Lock anomalies:\n- a/b 2.0.0 → 1.0.0 (downgrade)\n", $text);
        self::assertStringContainsString("Runtime bugs left in the baseline:\n- none\n", $text);
    }
}
