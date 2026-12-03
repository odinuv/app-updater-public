<?php

declare(strict_types=1);

namespace App\Tests\Step;

use App\Step\RoadrunnerDockerfileGuard;
use PHPUnit\Framework\TestCase;

final class RoadrunnerDockerfileGuardTest extends TestCase
{
    private function fixture(string $name): string
    {
        return (string) file_get_contents(__DIR__ . '/fixtures/roadrunner-' . $name . '.Dockerfile');
    }

    public function testAcceptsACorrectMigration(): void
    {
        $problems = RoadrunnerDockerfileGuard::violations($this->fixture('apache'), $this->fixture('migrated'));

        self::assertSame([], $problems);
    }

    public function testRejectsTheBrokenMigration(): void
    {
        $problems = implode(
            "\n",
            RoadrunnerDockerfileGuard::violations($this->fixture('apache'), $this->fixture('broken')),
        );

        self::assertStringContainsString('Apache leftovers', $problems);
        self::assertStringContainsString('does not continue', $problems);
    }

    public function testKeepsAPatchPin(): void
    {
        $apache = str_replace(
            'FROM php:8.2-apache AS base',
            'FROM php:8.4.27-apache AS base',
            $this->fixture('apache'),
        );
        $pinned = str_replace('FROM php:8.2-cli AS base', 'FROM php:8.4.27-cli AS base', $this->fixture('migrated'));
        $unpinned = str_replace('FROM php:8.2-cli AS base', 'FROM php:8.4-cli AS base', $this->fixture('migrated'));

        self::assertSame([], RoadrunnerDockerfileGuard::violations($apache, $pinned));
        self::assertContains(
            "The base image must be `php:8.4.27-cli` (keep the app's PHP version).",
            RoadrunnerDockerfileGuard::violations($apache, $unpinned),
        );
    }

    public function testRejectsAChangedPhpVersion(): void
    {
        $migrated = str_replace('FROM php:8.2-cli AS base', 'FROM php:8.4-cli AS base', $this->fixture('migrated'));

        self::assertContains(
            "The base image must be `php:8.2-cli` (keep the app's PHP version).",
            RoadrunnerDockerfileGuard::violations($this->fixture('apache'), $migrated),
        );
    }

    public function testRejectsADroppedStage(): void
    {
        $migrated = str_replace('FROM base AS dev', 'FROM base AS develop', $this->fixture('migrated'));

        self::assertContains(
            'Stages were dropped or renamed: dev.',
            RoadrunnerDockerfileGuard::violations($this->fixture('apache'), $migrated),
        );
    }

    public function testRejectsMissingRoadrunnerPieces(): void
    {
        $migrated = str_replace(
            ['COPY --from=roadrunner /usr/bin/rr /usr/local/bin/rr', 'CMD ["rr", "serve"]'],
            ['', 'CMD ["apache2-foreground"]'],
            $this->fixture('migrated'),
        );
        $problems = RoadrunnerDockerfileGuard::violations($this->fixture('apache'), $migrated);

        self::assertContains('Missing `COPY --from=roadrunner /usr/bin/rr /usr/local/bin/rr`.', $problems);
        self::assertContains('Missing `CMD ["rr", "serve"]`.', $problems);
    }

    public function testCommentsMentioningApacheAreFine(): void
    {
        $migrated = "# was served by apache before the migration\n" . $this->fixture('migrated');

        self::assertSame([], RoadrunnerDockerfileGuard::violations($this->fixture('apache'), $migrated));
    }
}
