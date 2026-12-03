<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Support\DockerfileValidator;
use PHPUnit\Framework\TestCase;

final class DockerfileValidatorTest extends TestCase
{
    public function testFindsEveryNamedStage(): void
    {
        $dockerfile = <<<'DOCKERFILE'
            ARG APP_USER_NAME=app
            FROM ghcr.io/roadrunner-server/roadrunner:2025.1 AS roadrunner

            FROM php:8.4-cli AS base
            RUN echo base

            FROM base AS dev
            FROM --platform=linux/amd64 base as app
            # FROM php:8.1 AS commented-out
            FROM alpine
            DOCKERFILE;

        self::assertSame(['roadrunner', 'base', 'dev', 'app'], DockerfileValidator::stageNames($dockerfile));
    }

    public function testBuildCommandsTargetEachStage(): void
    {
        self::assertSame(
            [
                'docker build --target base -f Dockerfile . 2>&1',
                'docker build --target app -f Dockerfile . 2>&1',
            ],
            DockerfileValidator::buildCommands("FROM php:8.4-cli AS base\nFROM base AS app\n"),
        );
    }

    public function testUnnamedSingleStageBuildsOnce(): void
    {
        self::assertSame(
            ['docker build -f Dockerfile . 2>&1'],
            DockerfileValidator::buildCommands("FROM php:8.4-cli\nRUN true\n"),
        );
    }
}
