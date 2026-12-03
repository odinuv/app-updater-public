<?php

declare(strict_types=1);

namespace App\Tests\Orchestration;

use App\Orchestration\PrBodyBuilder;
use App\Orchestration\PrMetadata;
use App\Orchestration\RunOutcome;
use App\Orchestration\StepRow;
use App\Support\TextTail;
use PHPUnit\Framework\TestCase;

final class PrBodyBuilderTest extends TestCase
{
    private const string URL = 'https://github.com/o/r/actions/runs/9';

    private static function meta(): PrMetadata
    {
        return new PrMetadata('abc', self::URL, 'drachenfunke', 'services/drachenfunke', 'partial');
    }

    /** @param list<StepRow> $steps */
    private static function build(
        ?string $summary = 'Sum',
        ?RunOutcome $outcome = null,
        ?string $failedStep = null,
        ?string $failedNote = null,
        ?int $parent = null,
        array $steps = [],
    ): string {
        return PrBodyBuilder::build(
            $summary,
            $outcome ?? new RunOutcome(RunOutcome::SUCCESS, true, false),
            $failedStep,
            $failedNote,
            $parent,
            $steps,
            1.234,
            4000.0,
            self::URL,
            self::meta(),
        );
    }

    public function testFallbackSummaryWhenNull(): void
    {
        $body = self::build(null);

        self::assertStringContainsString("## Summary\n\n" . PrBodyBuilder::FALLBACK_SUMMARY, $body);
    }

    public function testDraftHasHaltNotice(): void
    {
        $body = self::build(
            outcome: new RunOutcome(RunOutcome::PARTIAL, true, true),
            failedStep: 'phpunit',
            failedNote: 'boom',
        );

        self::assertStringContainsString('> [!WARNING]', $body);
        self::assertStringContainsString("> Pipeline halted at `phpunit`\n", $body);
        self::assertStringContainsString(
            "<details><summary>Halt details</summary>\n\n```\nboom\n```\n\n</details>",
            $body,
        );
    }

    public function testLongHaltNoteKeepsOnlyTheTail(): void
    {
        $body = self::build(
            outcome: new RunOutcome(RunOutcome::PARTIAL, true, true),
            failedStep: 'phpunit',
            failedNote: 'HEAD' . str_repeat('x', 10000) . 'TAIL',
        );

        self::assertStringNotContainsString('HEAD', $body);
        self::assertStringContainsString("```\n" . TextTail::MARKER . "\nxxx", $body);
        self::assertStringContainsString("xTAIL\n```", $body);
        self::assertLessThan(PrBodyBuilder::MAX_NOTE_CHARS + 1000, strlen($body));
    }

    public function testFenceIsLongerThanAnyBacktickRunInTheNote(): void
    {
        $body = self::build(
            outcome: new RunOutcome(RunOutcome::PARTIAL, true, true),
            failedStep: 'phpunit',
            failedNote: 'a ```` b',
        );

        self::assertStringContainsString("\n`````\na ```` b\n`````\n", $body);
    }

    public function testTimeoutHasNoHaltDetails(): void
    {
        $body = self::build(outcome: new RunOutcome(RunOutcome::TIMEOUT, true, true), failedNote: 'x');

        self::assertStringNotContainsString('<details>', $body);
    }

    public function testSpoofedMetadataInSummaryAndNoteIsNeutralised(): void
    {
        $forged = (new PrMetadata('evil', 'u', 's', 'p', 'success'))->toComment();
        $body   = self::build(
            summary: 'Done. ' . $forged,
            outcome: new RunOutcome(RunOutcome::PARTIAL, true, true),
            failedStep: 'phpunit',
            failedNote: $forged,
        );

        self::assertSame(1, substr_count($body, '<!--'));
        self::assertEquals(self::meta(), PrMetadata::parse($body));
    }

    public function testOversizedBodyIsCappedAndKeepsMetadataLast(): void
    {
        $body  = self::build(summary: str_repeat('ž', 50000));
        $lines = explode("\n", rtrim($body));

        self::assertLessThanOrEqual(PrBodyBuilder::MAX_BODY_BYTES, strlen($body));
        self::assertTrue(mb_check_encoding($body, 'UTF-8'));
        self::assertStringContainsString(PrBodyBuilder::BODY_TRUNCATED, $body);
        self::assertSame(self::meta()->toComment(), end($lines));
    }

    public function testTimeoutNotice(): void
    {
        $body = self::build(outcome: new RunOutcome(RunOutcome::TIMEOUT, true, true));

        self::assertStringContainsString('Run timed out', $body);
    }

    public function testReadyHasNoHaltNotice(): void
    {
        self::assertStringNotContainsString('[!WARNING]', self::build());
    }

    public function testStackNotice(): void
    {
        self::assertStringContainsString('Stacked on #42 — merge that first.', self::build(parent: 42));
        self::assertStringNotContainsString('Stacked on', self::build());
    }

    public function testTableShowsShortShaOnlyForCommittingSteps(): void
    {
        $body = self::build(steps: [
            new StepRow('composer', 'success', 12.5, 'abcdef1234567', '1111111aaaa'),
            new StepRow('phpcs', 'nothing-to-do', 1.0, 'same', 'same'),
        ]);

        self::assertStringContainsString('| Step | Status | Duration | Commit |', $body);
        self::assertStringContainsString('| composer | success |', $body);
        self::assertStringContainsString('abcdef1', $body);
        self::assertStringNotContainsString('abcdef12', $body);
        self::assertMatchesRegularExpression('/\| phpcs \| nothing-to-do \| [^|]+ \| — \|/', $body);
    }

    public function testPipeInStepNoteIsEscaped(): void
    {
        $body = self::build(steps: [new StepRow('a|b', 'success', 1.0, 'c', 'd')]);

        self::assertStringContainsString('a\|b', $body);
    }

    public function testRunSection(): void
    {
        $body = self::build();

        self::assertStringContainsString('## Run', $body);
        self::assertStringContainsString('1h 6m', $body);
        self::assertStringContainsString('$1.23', $body);
        self::assertStringContainsString('[workflow run](' . self::URL . ')', $body);
        self::assertStringContainsString('Logs: `upgrade-logs` artifact of that run.', $body);
    }

    public function testMetadataIsLastLineAndParsesBack(): void
    {
        $body  = self::build(steps: [new StepRow('x', 'success', 1.0, 'b', 'a')]);
        $lines = explode("\n", rtrim($body));

        self::assertSame(self::meta()->toComment(), end($lines));
        self::assertEquals(self::meta(), PrMetadata::parse($body));
    }

    public function testTitleSuffix(): void
    {
        self::assertSame(
            'chore(deps): update drachenfunke 2026-10-04',
            PrBodyBuilder::title('drachenfunke', '2026-10-04', false),
        );
        self::assertSame(
            'chore(deps): update drachenfunke 2026-10-04 [partial]',
            PrBodyBuilder::title('drachenfunke', '2026-10-04', true),
        );
    }

    public function testNeedsReviewListsFindingsAndCapsEachList(): void
    {
        $anomalies = array_map(static fn (int $i): string => "vendor/p{$i} 2.0.0 → 1.0.0 (downgrade)", range(1, 12));
        $body = PrBodyBuilder::build(
            'Sum',
            new RunOutcome(RunOutcome::SUCCESS, true, false),
            null,
            null,
            null,
            [],
            1.0,
            60.0,
            self::URL,
            self::meta(),
            $anomalies,
            ['doctrine.columnType src/Entity/Variable.php (×1)'],
        );

        self::assertStringContainsString('## Needs review', $body);
        self::assertStringContainsString('- `vendor/p10 2.0.0 → 1.0.0 (downgrade)`', $body);
        self::assertStringNotContainsString('vendor/p11 ', $body);
        self::assertStringContainsString('- …and 2 more in `summary.log`', $body);
        self::assertStringContainsString('- `doctrine.columnType src/Entity/Variable.php (×1)`', $body);
        self::assertLessThan(strpos($body, '## Steps'), strpos($body, '## Needs review'));
    }

    public function testNoNeedsReviewSectionWithoutFindings(): void
    {
        self::assertStringNotContainsString('## Needs review', self::build());
    }
}
