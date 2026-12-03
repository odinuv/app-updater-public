<?php

declare(strict_types=1);

namespace App\Tests\Step;

use App\Step\DatadogTracerStep;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

final class DatadogTracerStepTest extends TestCase
{
    private function step(): DatadogTracerStep
    {
        return (new ReflectionClass(DatadogTracerStep::class))->newInstanceWithoutConstructor();
    }

    public function testReadsAndReplacesTracerVersion(): void
    {
        $dockerfile = "FROM php:8.2-apache AS base\nENV DD_PHP_TRACER_VERSION=0.93.0\nRUN true\n";

        self::assertSame('0.93.0', $this->step()->tracerVersion($dockerfile));
        self::assertSame(
            "FROM php:8.2-apache AS base\nENV DD_PHP_TRACER_VERSION=1.12.1\nRUN true\n",
            $this->step()->withTracerVersion($dockerfile, '1.12.1'),
        );
        self::assertNull($this->step()->tracerVersion("FROM php:8.4-cli\n"));
    }

    public function testReadsAndReplacesTracerVersionDeclaredAsArg(): void
    {
        $dockerfile = "FROM php:8.2-apache AS base\nARG DD_PHP_TRACER_VERSION=0.84.0\nRUN true\n";

        self::assertSame('0.84.0', $this->step()->tracerVersion($dockerfile));
        self::assertSame(
            "FROM php:8.2-apache AS base\nARG DD_PHP_TRACER_VERSION=1.13.0\nRUN true\n",
            $this->step()->withTracerVersion($dockerfile, '1.13.0'),
        );
    }

    public function testListEnvironmentAndMissingEnvironment(): void
    {
        $yaml = "services:\n"
            . "  ci:\n    build: .\n    environment:\n      - APP_ENV=test\n"
            . "  dev:\n    build: .\n    volumes:\n      - .:/code\n";

        self::assertSame(
            "services:\n"
            . "  ci:\n    build: .\n    environment:\n      - APP_ENV=test\n      - DD_LOGS_INJECTION=0\n"
            . "  dev:\n    build: .\n    volumes:\n      - .:/code\n    environment:\n      DD_LOGS_INJECTION: 0\n",
            $this->step()->withLogsInjectionDisabled($yaml),
        );
    }
}
