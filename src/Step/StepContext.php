<?php

declare(strict_types=1);

namespace App\Step;

use App\Support\DockerComposeRuntime;

final readonly class StepContext
{
    public function __construct(
        public string $workDir,
        public string $composerCommand,
        public string $buildCommand,
        public string $phpVersion,
        public bool $isLibrary,
        public string $skeletonPath = '',
        public string $fixTarget = '',
        public string $targetPhpVersion = '',
        public string $skeletonDockerfileContent = '',
        public string $dockerBuildCommand = '',
        /** HEAD captured immediately before the block's phpstan-tests-fix step; consumed by PhpstanRegressionFixStep. */
        public ?string $preFixHash = null,
        /** HEAD at pipeline start; lets late steps compare against the original repo state. */
        public string $pipelineStartCommit = '',
        /** The persistent dev container when the build runs in docker-compose, else null. */
        public ?DockerComposeRuntime $dockerRuntime = null,
    ) {
    }

    public function withFixTarget(string $fixTarget): self
    {
        return new self(
            workDir: $this->workDir,
            composerCommand: $this->composerCommand,
            buildCommand: $this->buildCommand,
            phpVersion: $this->phpVersion,
            isLibrary: $this->isLibrary,
            skeletonPath: $this->skeletonPath,
            fixTarget: $fixTarget,
            targetPhpVersion: $this->targetPhpVersion,
            skeletonDockerfileContent: $this->skeletonDockerfileContent,
            dockerBuildCommand: $this->dockerBuildCommand,
            preFixHash: $this->preFixHash,
            pipelineStartCommit: $this->pipelineStartCommit,
            dockerRuntime: $this->dockerRuntime,
        );
    }

    public function withPreFixHash(?string $preFixHash): self
    {
        return new self(
            workDir: $this->workDir,
            composerCommand: $this->composerCommand,
            buildCommand: $this->buildCommand,
            phpVersion: $this->phpVersion,
            isLibrary: $this->isLibrary,
            skeletonPath: $this->skeletonPath,
            fixTarget: $this->fixTarget,
            targetPhpVersion: $this->targetPhpVersion,
            skeletonDockerfileContent: $this->skeletonDockerfileContent,
            dockerBuildCommand: $this->dockerBuildCommand,
            preFixHash: $preFixHash,
            pipelineStartCommit: $this->pipelineStartCommit,
            dockerRuntime: $this->dockerRuntime,
        );
    }
}
