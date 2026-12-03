<?php

declare(strict_types=1);

namespace App\Tests\Step;

use App\Step\PhpUpgradeStep;
use App\Step\StepContext;
use App\Step\StepStatus;
use App\Support\EphemeralBuildRetry;
use App\Support\PhpImageTagResolver;
use App\Support\RectorRunner;
use App\Support\ShellRunner;
use App\Support\TargetVersions;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use ReflectionClass;
use ReflectionMethod;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class PhpUpgradeStepTest extends TestCase
{
    private function isRepairable(string $output): bool
    {
        $instance = (new ReflectionClass(PhpUpgradeStep::class))->newInstanceWithoutConstructor();
        $method = new ReflectionMethod(PhpUpgradeStep::class, 'isCheckBlockRepairableFailure');
        /** @var bool $result */
        $result = $method->invoke($instance, $output);
        return $result;
    }

    public function testTestsFailureIsFatal(): void
    {
        $output = <<<'OUT'
        FAILURES!
        Tests: 10, Assertions: 20, Failures: 1.
        Script phpunit handling the tests event returned with error code 1
        Script @tests was called via build
        OUT;

        self::assertFalse($this->isRepairable($output));
    }

    public function testInfectionFailureIsFatal(): void
    {
        $output = <<<'OUT'
        Script infection --threads=2 --min-covered-msi=90 handling the infection event returned with error code 1
        Script @infection was called via build
        OUT;

        self::assertFalse($this->isRepairable($output));
    }

    private function invokePrivate(string $method, mixed ...$args): mixed
    {
        $instance = (new ReflectionClass(PhpUpgradeStep::class))->newInstanceWithoutConstructor();
        return (new ReflectionMethod(PhpUpgradeStep::class, $method))->invoke($instance, ...$args);
    }

    public function testApacheBaseImageVersionIsReadAndReplaced(): void
    {
        $dockerfile = "FROM php:8.2-apache AS base\nRUN a2enmod rewrite\n";
        $pattern = (new ReflectionClass(PhpUpgradeStep::class))->getConstant('BASE_IMAGE_PATTERN');

        self::assertSame('8.2', $this->invokePrivate('extractVersionFromDockerfile', $dockerfile, $pattern));
        self::assertSame(
            "FROM php:8.4-apache AS base\nRUN a2enmod rewrite\n",
            $this->invokePrivate('replaceDockerfilePhpVersion', $dockerfile, '8.2', '8.4'),
        );
    }

    public function testPatchPinnedBaseImageIsReadAndReplaced(): void
    {
        $dockerfile = "FROM php:8.2.35-apache AS base\nRUN a2enmod rewrite\n";
        $reflection = new ReflectionClass(PhpUpgradeStep::class);

        self::assertSame('8.2', $this->invokePrivate(
            'extractVersionFromDockerfile',
            $dockerfile,
            $reflection->getConstant('BASE_IMAGE_PATTERN'),
        ));
        self::assertSame('8.2.35', $this->invokePrivate(
            'extractVersionFromDockerfile',
            $dockerfile,
            $reflection->getConstant('IMAGE_TAG_PATTERN'),
        ));
        self::assertSame(
            "FROM php:8.4.27-apache AS base\nRUN a2enmod rewrite\n",
            $this->invokePrivate('replaceDockerfilePhpVersion', $dockerfile, '8.2', '8.4.27'),
        );
    }

    public function testUnpinnedAndOlderPatchMoveToTheNewestPatch(): void
    {
        self::assertSame(
            "FROM php:8.4.27-cli AS base\n",
            $this->invokePrivate('replaceDockerfilePhpVersion', "FROM php:8.2-cli AS base\n", '8.2', '8.4.27'),
        );
        // Already on the target minor: only the patch moves.
        self::assertSame(
            "FROM php:8.4.27-cli AS base\n",
            $this->invokePrivate('replaceDockerfilePhpVersion', "FROM php:8.4.26-cli AS base\n", '8.4', '8.4.27'),
        );
    }

    public function testUnresolvableSymfonyPinIsDropped(): void
    {
        $dir = sys_get_temp_dir() . '/pus-' . bin2hex(random_bytes(4));
        mkdir($dir);
        $composerPath = $dir . '/composer.json';
        $beforePin = "{\"extra\": {\"symfony\": {\"require\": \"^6.4\"}}}\n";
        $pinned = "{\"extra\": {\"symfony\": {\"require\": \"^7.4\"}}}\n";
        $shell = new ShellRunner(new NullLogger());
        $step = new PhpUpgradeStep(
            $shell,
            new NullLogger(),
            new RectorRunner($shell, new NullLogger()),
            (new ReflectionClass(EphemeralBuildRetry::class))->newInstanceWithoutConstructor(),
            new PhpImageTagResolver(new MockHttpClient()),
            new TargetVersions(dirname(__DIR__, 2)),
        );
        $method = new ReflectionMethod(PhpUpgradeStep::class, 'dropUnresolvableSymfonyPin');

        try {
            // `false` stands in for a dry-run that doesn't resolve under the pin: restored.
            file_put_contents($composerPath, $pinned);
            $failing = new StepContext($dir, 'false', '', '8.2', false);
            $method->invoke($step, $failing, $composerPath, $beforePin, '--prefer-dist');
            self::assertSame($beforePin, file_get_contents($composerPath));

            // `true`: it resolves, so the pin stays.
            file_put_contents($composerPath, $pinned);
            $resolving = new StepContext($dir, 'true', '', '8.2', false);
            $method->invoke($step, $resolving, $composerPath, $beforePin, '--prefer-dist');
            self::assertSame($pinned, file_get_contents($composerPath));
        } finally {
            @unlink($composerPath);
            @rmdir($dir);
        }
    }

    public function testCliBaseImageVersionIsStillReplaced(): void
    {
        self::assertSame(
            "FROM php:8.4-cli AS base\n",
            $this->invokePrivate('replaceDockerfilePhpVersion', "FROM php:8.2-cli AS base\n", '8.2', '8.4'),
        );
    }

    public function testNonCheckFailureIsFatal(): void
    {
        // A generic build failure with no recognised composer-script event stays fatal.
        self::assertFalse($this->isRepairable('Some unrelated fatal error with no script event'));
    }

    private function removeDir(string $dir): void
    {
        foreach ((array) scandir($dir) as $entry) {
            if ($entry === '.' || $entry === '..' || !is_string($entry)) {
                continue;
            }
            $path = $dir . '/' . $entry;
            if (is_dir($path)) {
                $this->removeDir($path);
                continue;
            }
            @chmod($path, 0666);
            @unlink($path);
        }
        @rmdir($dir);
    }

    public function testRoadRunnerImageStaysOnItsReleaseLine(): void
    {
        self::assertTrue(PhpUpgradeStep::sameRoadRunnerLine('2025.1.15', '2025.1.19'));
        // keboola/symfony-skeleton#35: moving to 3.x needs the roadrunner-v3 step's package swap.
        self::assertFalse(PhpUpgradeStep::sameRoadRunnerLine('2025.1.15', '3.0.1'));
        self::assertFalse(PhpUpgradeStep::sameRoadRunnerLine('3.0.1', '3.0.1'));
    }
}
