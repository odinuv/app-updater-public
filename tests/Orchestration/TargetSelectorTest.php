<?php

declare(strict_types=1);

namespace App\Tests\Orchestration;

use App\GitHub\GhPull;
use App\GitHub\GhRepo;
use App\Orchestration\ChainResolver;
use App\Orchestration\RunHistory;
use App\Orchestration\Selection;
use App\Orchestration\TargetSelector;
use App\Orchestration\UnitEnumerator;
use App\Orchestration\UpgradeUnit;
use App\Tests\GitHub\FakeGitHubClient;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class TargetSelectorTest extends TestCase
{
    private FakeGitHubClient $github;

    protected function setUp(): void
    {
        $this->github = new FakeGitHubClient();
        $this->addRepo('alpha', ['composer.json']);
        $this->addRepo('beta', ['composer.json']);
    }

    public function testFirstRunPicksFirstSlugOnDefaultBranch(): void
    {
        $sel = $this->select(new RunHistory());

        self::assertSame('alpha', $sel->unit->slug);
        self::assertSame('main', $sel->baseBranch);
        self::assertNull($sel->parentPr);
        self::assertSame('automated-update/alpha/2026-10-04-42', $sel->branch);
        self::assertSame('keboola/alpha', $sel->toArray()['repo']);
    }

    public function testNeverAttemptedBeatsOldest(): void
    {
        $history = new RunHistory();
        $history->recordAttempt($this->unit('alpha'), '2026-01-01T00:00:00+00:00');

        self::assertSame('beta', $this->select($history)->unit->slug);
    }

    public function testOldestAttemptWins(): void
    {
        $history = new RunHistory();
        $history->recordAttempt($this->unit('alpha'), '2026-03-01T00:00:00+00:00');
        $history->recordAttempt($this->unit('beta'), '2026-02-01T00:00:00+00:00');

        self::assertSame('beta', $this->select($history)->unit->slug);
    }

    public function testStacksOnChainTip(): void
    {
        $this->github->pulls[] = new GhPull(
            'keboola/alpha',
            7,
            '',
            't',
            '',
            'open',
            false,
            'automated-update/alpha/2026-10-01-1',
            'main',
            'sha',
            '2026-10-01T00:00:00Z',
            [ChainResolver::LABEL],
            'bot',
        );

        $sel = $this->select(new RunHistory());

        self::assertSame('automated-update/alpha/2026-10-01-1', $sel->baseBranch);
        self::assertSame(7, $sel->parentPr);
    }

    public function testOverrideRequiresTopic(): void
    {
        $this->github->repos[] = new GhRepo('keboola/gamma', 'gamma', 'u', 'main', false, ['other']);

        $this->expectException(RuntimeException::class);
        (new TargetSelector($this->github))
            ->select('keboola', 'walzwerk', new RunHistory(), 'keboola/gamma', '42', '2026-10-04');
    }

    public function testOverrideSelectsLib(): void
    {
        $this->addRepo('mono', ['libs/a/composer.json', 'libs/b/composer.json']);

        $sel = (new TargetSelector($this->github))
            ->select('keboola', 'walzwerk', new RunHistory(), 'keboola/mono:libs/b', '42', '2026-10-04');

        self::assertSame('mono-b', $sel->unit->slug);
        self::assertSame('libs/b', $sel->unit->unitPath);
    }

    public function testOverrideToleratesSurroundingWhitespace(): void
    {
        $this->addRepo('mono', ['libs/a/composer.json', 'libs/b/composer.json']);

        $sel = (new TargetSelector($this->github))
            ->select('keboola', 'walzwerk', new RunHistory(), "  keboola/mono : libs/b \n", '42', '2026-10-04');

        self::assertSame('mono-b', $sel->unit->slug);
    }

    public function testBlankOverrideMeansNoOverride(): void
    {
        $sel = (new TargetSelector($this->github))
            ->select('keboola', 'walzwerk', new RunHistory(), '   ', '42', '2026-10-04');

        self::assertSame('alpha', $sel->unit->slug);
    }

    public function testOverrideWithUnknownLibFails(): void
    {
        $this->expectException(RuntimeException::class);
        (new TargetSelector($this->github))
            ->select('keboola', 'walzwerk', new RunHistory(), 'keboola/alpha:libs/zzz', '42', '2026-10-04');
    }

    public function testPrunesVanishedUnits(): void
    {
        $history = new RunHistory();
        $history->recordAttempt($this->unit('gone'), '2026-01-01T00:00:00+00:00');

        $this->select($history);

        self::assertArrayNotHasKey('gone', $history->units());
    }

    private function select(RunHistory $history): Selection
    {
        return (new TargetSelector($this->github))->select('keboola', 'walzwerk', $history, null, '42', '2026-10-04');
    }

    /** @param list<string> $tree */
    private function addRepo(string $name, array $tree): void
    {
        $repo = new GhRepo('keboola/' . $name, $name, 'https://github.com/keboola/' . $name, 'main', false, ['walzwerk']);
        $this->github->repos[] = $repo;
        $this->github->trees['keboola/' . $name . '@main'] = $tree;
    }

    private function unit(string $slug): UpgradeUnit
    {
        $repo = new GhRepo('keboola/' . $slug, $slug, 'u', 'main', false, ['walzwerk']);

        return UnitEnumerator::fromTree($repo, ['composer.json'])[0];
    }
}
