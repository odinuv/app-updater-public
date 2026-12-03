<?php

declare(strict_types=1);

namespace App\Tests\Orchestration;

use App\GitHub\GhRepo;
use App\Orchestration\UnitEnumerator;
use PHPUnit\Framework\TestCase;

final class UnitEnumeratorTest extends TestCase
{
    private function repo(string $name): GhRepo
    {
        $url = 'https://github.com/keboola/' . $name . '.git';

        return new GhRepo('keboola/' . $name, $name, $url, 'main', false, ['walzwerk']);
    }

    /**
     * @param list<\App\Orchestration\UpgradeUnit> $units
     * @return list<string>
     */
    private function slugs(array $units): array
    {
        return array_map(static fn($u) => $u->slug, $units);
    }

    public function testRootComposerJsonIsSingleUnit(): void
    {
        $units = UnitEnumerator::fromTree($this->repo('drachenfunke'), ['composer.json', 'libs/x/composer.json']);

        self::assertCount(1, $units);
        self::assertSame('drachenfunke', $units[0]->slug);
        self::assertSame('', $units[0]->unitPath);
        self::assertSame('keboola/drachenfunke', $units[0]->repo);
        self::assertSame('drachenfunke', $units[0]->repoName);
        self::assertSame('main', $units[0]->defaultBranch);
    }

    public function testMonorepoLibsBecomeUnitsSortedBySlug(): void
    {
        $units = UnitEnumerator::fromTree($this->repo('platform-libraries'), [
            'libs/zeta/composer.json',
            'libs/alpha/composer.json',
            'libs/alpha/src/A.php',
            'libs/nested/deep/composer.json',
        ]);

        self::assertSame(['platform-libraries-alpha', 'platform-libraries-zeta'], $this->slugs($units));
        self::assertSame('libs/alpha', $units[0]->unitPath);
    }

    public function testRepoWithoutComposerHasNoUnits(): void
    {
        self::assertSame([], UnitEnumerator::fromTree($this->repo('docs'), ['README.md']));
    }

    public function testSecretPrefix(): void
    {
        $units = UnitEnumerator::fromTree($this->repo('platform-libraries'), ['libs/k8s-client/composer.json']);

        self::assertSame('platform-libraries-k8s-client', $units[0]->slug);
        self::assertSame('TARGET_PLATFORM_LIBRARIES_K8S_CLIENT__', $units[0]->secretPrefix());
    }
}
