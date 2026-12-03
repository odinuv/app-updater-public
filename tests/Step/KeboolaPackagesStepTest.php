<?php

declare(strict_types=1);

namespace App\Tests\Step;

use App\Step\KeboolaPackagesStep;
use App\Step\StepContext;
use App\Step\StepStatus;
use App\Support\ComposerRunner;
use App\Support\ComposerUpgradeTrial;
use App\Support\ShellRunner;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use ReflectionClass;

final class KeboolaPackagesStepTest extends TestCase
{
    private function step(): KeboolaPackagesStep
    {
        return (new ReflectionClass(KeboolaPackagesStep::class))->newInstanceWithoutConstructor();
    }

    public function testSapiAttemptsUpdateTheLockRatherThanInstallFromIt(): void
    {
        // `install` against a just-raised constraint fails with "lock file is not up to date",
        // so every candidate was reported unresolved.
        $attempts = $this->step()->sapiAttempts(
            new StepContext('/nonexistent', 'composer', 'composer ci', '8.4', false),
            ['^18.15'],
        );

        self::assertCount(1, $attempts);
        self::assertSame('^18.15', $attempts[0]['label']);
        self::assertStringStartsWith(
            'update keboola/storage-api-client --with-all-dependencies',
            $attempts[0]['command'],
        );
    }

    public function testSapiAttemptsHoldALockedMonologOnItsMajor(): void
    {
        $dir = dirname(__DIR__, 2) . '/var/test-kbc-' . bin2hex(random_bytes(4));
        mkdir($dir, 0777, true);
        file_put_contents($dir . '/composer.lock', (string) json_encode(['packages' => [
            ['name' => 'monolog/monolog', 'version' => '2.11.1'],
        ]]));
        try {
            $attempts = $this->step()->sapiAttempts(
                new StepContext($dir, 'composer', 'composer ci', '8.4', false),
                ['^18.15'],
            );
        } finally {
            @unlink($dir . '/composer.lock');
            @rmdir($dir);
        }

        self::assertSame(
            sprintf(
                'update keboola/storage-api-client --with-all-dependencies --with %s --no-interaction 2>&1',
                escapeshellarg('monolog/monolog:^2.11.1'),
            ),
            $attempts[0]['command'],
        );
    }
}
