<?php

declare(strict_types=1);

namespace App\Tests\Feedback;

use App\Feedback\FeedbackBundle;
use App\GitHub\GhComment;
use App\GitHub\GhPull;
use App\Orchestration\PrMetadata;
use PHPUnit\Framework\TestCase;

final class FeedbackBundleTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/fb-bundle-' . bin2hex(random_bytes(4));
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

    private static function pull(string $state = 'closed', bool $merged = true): GhPull
    {
        return new GhPull(
            'keboola/drachenfunke',
            12,
            'https://github.com/keboola/drachenfunke/pull/12',
            'Upgrade',
            '',
            $state,
            $merged,
            'h',
            'main',
            'sha',
            '2026-01-01T00:00:00Z',
            [],
            'pat',
        );
    }

    public function testIdFormat(): void
    {
        self::assertSame('keboola-drachenfunke-12', FeedbackBundle::id(self::pull()));
    }

    public function testWriteReadRoundTrip(): void
    {
        $comments = [
            new GhComment('review_comment', 7, 'alice', false, 'https://x/c7', 'fix', 'src/A.php', 3, '@@'),
            new GhComment('issue', 9, 'bob', false, 'https://x/c9', 'ünï', null, null, null),
        ];
        $meta = new PrMetadata('sha1', 'https://run', 'drachenfunke', 'libs/drachenfunke', 'success');

        $diff = "diff --git a/x b/x\n--- a/x\n+++ b/x\n@@ -1 +1,2 @@\n ctx\n+added\n";
        $path = FeedbackBundle::write($this->dir, self::pull(), $comments, $diff, $meta, ['drachenfunke', 'Facade']);
        $bundle = FeedbackBundle::read($path);

        self::assertSame($this->dir . '/keboola-drachenfunke-12', $path);
        self::assertSame('https://github.com/keboola/drachenfunke/pull/12', $bundle->pullUrl());
        self::assertSame('merged', $bundle->pullState());
        self::assertSame('keboola/drachenfunke', $bundle->repo());
        self::assertSame(12, $bundle->number());
        self::assertSame(['drachenfunke', 'Facade'], $bundle->forbiddenTerms());
        self::assertSame([7 => 'https://x/c7', 9 => 'https://x/c9'], $bundle->commentUrls());
        self::assertSame($diff, file_get_contents($path . '/diff.patch'));
        self::assertSame(
            [
                ['label' => 'comment 7', 'text' => 'fix'],
                ['label' => 'comment 7', 'text' => ''],
                ['label' => 'comment 9', 'text' => 'ünï'],
                ['label' => 'target diff', 'text' => 'added'],
            ],
            $bundle->verbatimSources(),
        );

        $metaJson = json_decode((string) file_get_contents($path . '/meta.json'), true);
        self::assertIsArray($metaJson);
        self::assertIsArray($metaJson['metadata']);
        self::assertSame('libs/drachenfunke', $metaJson['metadata']['unit_path']);
        self::assertSame('Upgrade', $metaJson['title']);
        self::assertStringContainsString('ünï', (string) file_get_contents($path . '/comments.json'));
    }

    public function testNullMetadataIsAllowed(): void
    {
        $path = FeedbackBundle::write($this->dir, self::pull('open', false), [], '', null, []);
        $bundle = FeedbackBundle::read($path);

        self::assertSame('open', $bundle->pullState());
        self::assertSame([], $bundle->commentUrls());
        $metaJson = json_decode((string) file_get_contents($path . '/meta.json'), true);
        self::assertIsArray($metaJson);
        self::assertNull($metaJson['metadata']);
    }

    public function testClosedUnmergedState(): void
    {
        $path = FeedbackBundle::write($this->dir, self::pull('closed', false), [], '', null, []);

        self::assertSame('closed', FeedbackBundle::read($path)->pullState());
    }
}
