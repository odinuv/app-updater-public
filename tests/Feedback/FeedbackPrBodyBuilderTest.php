<?php

declare(strict_types=1);

namespace App\Tests\Feedback;

use App\Feedback\FeedbackBundle;
use App\Feedback\FeedbackPrBodyBuilder;
use App\Feedback\SessionResult;
use App\GitHub\GhComment;
use App\GitHub\GhPull;
use PHPUnit\Framework\TestCase;

final class FeedbackPrBodyBuilderTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/fb-body-' . bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/*/*') ?: [] as $f) {
            unlink($f);
        }
        foreach (glob($this->dir . '/*') ?: [] as $d) {
            rmdir($d);
        }
        if (is_dir($this->dir)) {
            rmdir($this->dir);
        }
    }

    private function bundle(): FeedbackBundle
    {
        $pull = new GhPull(
            'keboola/drachenfunke',
            12,
            'https://github.com/keboola/drachenfunke/pull/12',
            'Upgrade',
            '',
            'closed',
            true,
            'h',
            'main',
            'sha',
            '2026-01-01T00:00:00Z',
            [],
            'bot',
        );
        $comment = new GhComment(
            'review',
            101,
            'alice',
            false,
            'https://github.com/keboola/drachenfunke/pull/12#discussion_r101',
            'SECRET_BODY',
            'src/A.php',
            3,
            'SECRET_HUNK',
        );
        $dir = FeedbackBundle::write($this->dir, $pull, [$comment], '', null, ['drachenfunke']);

        return FeedbackBundle::read($dir);
    }

    /**
     * @param list<array{commentId: int, rule: string, files: list<string>}> $rules
     * @param list<array{commentId: int, reason: string}> $ignored
     */
    private static function sessionResult(
        array $rules = [],
        array $ignored = [],
        ?string $fixer = null,
        string $title = 't',
    ): SessionResult {
        return new SessionResult(true, $title, $rules, $ignored, $fixer, false);
    }

    public function testBodyLinksButNeverQuotes(): void
    {
        $body = FeedbackPrBodyBuilder::build(
            $this->bundle(),
            self::sessionResult([
                ['commentId' => 101, 'rule' => 'Keep lines short', 'files' => ['src/A.php', 'src/B.php']],
            ]),
            false,
        );

        self::assertStringContainsString('Source: https://github.com/keboola/drachenfunke/pull/12 (merged)', $body);
        self::assertStringContainsString(
            '- Keep lines short — from [comment](https://github.com/keboola/drachenfunke/pull/12#discussion_r101)'
            . ' (`src/A.php`, `src/B.php`)',
            $body,
        );
        self::assertStringNotContainsString('SECRET_BODY', $body);
        self::assertStringNotContainsString('SECRET_HUNK', $body);
    }

    public function testBodyAsksForALocalComposerCiRun(): void
    {
        $body = FeedbackPrBodyBuilder::build($this->bundle(), self::sessionResult(), false);

        self::assertStringContainsString(
            "The session's composer ci result is not trusted — run `composer ci` locally (or in your own CI)"
            . ' before merging.',
            $body,
        );
    }

    public function testCiConfigNote(): void
    {
        $with = FeedbackPrBodyBuilder::build($this->bundle(), self::sessionResult(), false, true);
        $without = FeedbackPrBodyBuilder::build($this->bundle(), self::sessionResult(), false);

        self::assertStringContainsString(
            "Touches CI/quality-gate config — check it doesn't weaken the gates.",
            $with,
        );
        self::assertStringNotContainsString('quality-gate', $without);
    }

    public function testUnknownCommentIdSkipsLink(): void
    {
        $body = FeedbackPrBodyBuilder::build(
            $this->bundle(),
            self::sessionResult([['commentId' => 999, 'rule' => 'R', 'files' => []]]),
            false,
        );

        self::assertStringContainsString("- R\n", $body);
        self::assertStringNotContainsString('from [comment]', $body);
    }

    public function testIgnoredSection(): void
    {
        $body = FeedbackPrBodyBuilder::build(
            $this->bundle(),
            self::sessionResult([], [['commentId' => 101, 'reason' => 'too specific']]),
            false,
        );

        self::assertStringContainsString('## Ignored comments', $body);
        self::assertStringContainsString(
            '- [comment](https://github.com/keboola/drachenfunke/pull/12#discussion_r101): too specific',
            $body,
        );
        self::assertStringNotContainsString('## Rules', $body);
    }

    public function testStepLogicNote(): void
    {
        $with = FeedbackPrBodyBuilder::build($this->bundle(), self::sessionResult(), true);
        $without = FeedbackPrBodyBuilder::build($this->bundle(), self::sessionResult(), false);

        self::assertStringContainsString('> [!NOTE]', $with);
        self::assertStringContainsString('Touches step logic (src/Step) — review with extra care.', $with);
        self::assertStringNotContainsString('[!NOTE]', $without);
    }

    public function testNewFixerSection(): void
    {
        $body = FeedbackPrBodyBuilder::build($this->bundle(), self::sessionResult([], [], 'A fixer for X'), false);

        self::assertStringContainsString("## New fixer suggested\n\nA fixer for X", $body);
        self::assertStringNotContainsString(
            'New fixer suggested',
            FeedbackPrBodyBuilder::build($this->bundle(), self::sessionResult(), false),
        );
    }

    public function testHtmlCommentOpenerIsNeutralised(): void
    {
        $body = FeedbackPrBodyBuilder::build(
            $this->bundle(),
            self::sessionResult([['commentId' => 101, 'rule' => 'x <!-- hide', 'files' => []]], [], 'y <!-- z'),
            false,
        );

        self::assertStringNotContainsString('<!--', $body);
        self::assertStringContainsString('&lt;!--', $body);
    }

    public function testTitleFallbackAndTruncation(): void
    {
        self::assertSame(
            'fix(feedback): apply review feedback',
            FeedbackPrBodyBuilder::title(self::sessionResult(title: '  ')),
        );
        self::assertSame('fix(feedback): short', FeedbackPrBodyBuilder::title(self::sessionResult(title: ' short ')));
        self::assertSame(
            'fix(feedback): ' . str_repeat('a', 72),
            FeedbackPrBodyBuilder::title(self::sessionResult(title: str_repeat('a', 100))),
        );
    }
}
