<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Support\DockerComposeRuntime;
use App\Support\ShellRunner;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class DockerComposeRuntimeTest extends TestCase
{
    private string $tmpDir = '';

    protected function tearDown(): void
    {
        if ($this->tmpDir !== '' && is_dir($this->tmpDir)) {
            $this->rrmdir($this->tmpDir);
        }
        parent::tearDown();
    }

    private function rrmdir(string $dir): void
    {
        foreach ((array) scandir($dir) as $entry) {
            if ($entry === '.' || $entry === '..' || !is_string($entry)) {
                continue;
            }
            $path = $dir . '/' . $entry;
            @chmod($path, 0777);
            is_dir($path) ? $this->rrmdir($path) : @unlink($path);
        }
        @rmdir($dir);
    }

    private function sh(string $cmd): void
    {
        exec($cmd . ' 2>&1');
    }

    /** Returns the absolute path of a fresh git repo under the project var/ (same drive). */
    private function initRepo(): string
    {
        $root = dirname(__DIR__, 2) . '/var/dcr-tests/dcr-' . bin2hex(random_bytes(6));
        mkdir($root, 0777, true);
        $this->tmpDir = $root;
        $arg = escapeshellarg($root);
        $this->sh("cd $arg && git init -q && git config user.email t@t.t && git config user.name t");
        return $root;
    }

    private function runtime(string $command, string $workDir): ?DockerComposeRuntime
    {
        return DockerComposeRuntime::tryDetect($command, $workDir, new ShellRunner(new NullLogger()), new NullLogger());
    }

    public function testReturnsNullForNonComposeCommand(): void
    {
        $root = $this->initRepo();
        self::assertNull($this->runtime('composer', $root));
        self::assertNull($this->runtime('composer ci', $root));
    }

    public function testComposeDirIsWorkDirWhenComposeFileSitsThere(): void
    {
        $root = $this->initRepo();
        file_put_contents($root . '/docker-compose.yml', "services:\n  dev: {}\n");

        $runtime = $this->runtime('docker compose run --rm dev composer', $root);

        self::assertNotNull($runtime);
        self::assertSame(realpath($root), $runtime->composeDir());
    }

    public function testLegacyDockerComposeSpellingIsAccepted(): void
    {
        $root = $this->initRepo();
        file_put_contents($root . '/docker-compose.yml', "services:\n  dev: {}\n");

        $runtime = $this->runtime('docker-compose run --rm dev composer', $root);

        self::assertNotNull($runtime);
        self::assertSame(realpath($root), $runtime->composeDir());
    }

    public function testForwardsComposerAuthByNameOnly(): void
    {
        // Name only: docker reads the value from the inherited env, so the token stays out of logs.
        self::assertSame(
            '-e COMPOSER_AUTH',
            DockerComposeRuntime::composerAuthFlags('{"github-oauth":{"github.com":"secret"}}'),
        );
        self::assertSame('', DockerComposeRuntime::composerAuthFlags(false));
        self::assertSame('', DockerComposeRuntime::composerAuthFlags(''));
    }

    public function testRunsAsTheHostUserOnLinux(): void
    {
        // GitHub runners are uid 1001, skeleton images USER app (1000): without this the container
        // can't create vendor/ in the bind-mounted checkout.
        self::assertSame(
            '--user 1001:118 -e HOME=/tmp -e COMPOSER_HOME=/tmp/composer',
            DockerComposeRuntime::hostUserFlags('Linux', 1001, 118),
        );
    }

    public function testNoUserOverrideOffLinuxOrAsRoot(): void
    {
        // Docker Desktop already maps ownership; root owns everything anyway.
        self::assertSame('', DockerComposeRuntime::hostUserFlags('Windows', 1001, 118));
        self::assertSame('', DockerComposeRuntime::hostUserFlags('Darwin', 501, 20));
        self::assertSame('', DockerComposeRuntime::hostUserFlags('Linux', 0, 0));
        self::assertSame('', DockerComposeRuntime::hostUserFlags('Linux', null, null));
    }

    public function testRunsUnderTheImageUsersGroup(): void
    {
        self::assertSame(1000, DockerComposeRuntime::imageGid("#5 building dev\n#5 DONE 0.3s\n1000\n"));
        // root's group grants nothing worth borrowing; unparseable output keeps the host gid.
        self::assertNull(DockerComposeRuntime::imageGid("0\n"));
        self::assertNull(DockerComposeRuntime::imageGid('Error: no such service'));
    }

    public function testSkipsLifecycleScriptsWhenTheImageInstallsWithout(): void
    {
        $flags = DockerComposeRuntime::skipScriptsFlags(
            "COPY composer.* /code/\nRUN composer install \$COMPOSER_FLAGS \\\n    --no-scripts\n",
        );

        self::assertStringStartsWith('-e COMPOSER_SKIP_SCRIPTS=', $flags);
        self::assertStringContainsString('pre-autoload-dump', $flags);
        self::assertStringContainsString('post-package-install', $flags);
        self::assertStringNotContainsString('install-cmd', $flags);
        self::assertStringNotContainsString('update-cmd', $flags);
    }

    public function testKeepsScriptsWhenTheImageRunsThem(): void
    {
        self::assertSame('', DockerComposeRuntime::skipScriptsFlags("RUN composer install --no-dev\n"));
        // Another command's --no-scripts on a later line is not the install's.
        self::assertSame('', DockerComposeRuntime::skipScriptsFlags(
            "RUN composer install\nRUN composer dump-autoload --no-scripts\n",
        ));
        self::assertSame('', DockerComposeRuntime::skipScriptsFlags(''));
    }

    public function testEnvFileFlagsLetEnvLocalOverrideEnv(): void
    {
        $root = $this->initRepo();
        file_put_contents($root . '/.env', "storage_api_url=https://connection.keboola.com\n");
        file_put_contents($root . '/.env.local', "storage_api_url=\"https://connection.example.com\"\n");

        self::assertSame('--env-file .env --env-file .env.local', DockerComposeRuntime::envFileFlags($root));
    }

    public function testEnvFileFlagsWithEnvLocalOnly(): void
    {
        $root = $this->initRepo();
        file_put_contents($root . '/.env.local', "A=1\n");

        self::assertSame('--env-file .env.local', DockerComposeRuntime::envFileFlags($root . '/'));
    }

    public function testNoEnvFileFlagsWithoutEnvLocal(): void
    {
        $root = $this->initRepo();
        file_put_contents($root . '/.env', "A=1\n");

        // Compose's implicit `.env` keeps working; nothing to override.
        self::assertSame('', DockerComposeRuntime::envFileFlags($root));
    }

    public function testDetectsRunWithoutRm(): void
    {
        $root = $this->initRepo();
        file_put_contents($root . '/docker-compose.yml', "services:\n  dev: {}\n");

        $runtime = $this->runtime('docker compose run dev composer', $root);

        self::assertNotNull($runtime);
        self::assertSame(
            'docker exec ' . escapeshellarg('dev-upgrade-keepalive') . ' composer ci',
            $runtime->transformCommand('docker compose run dev composer ci'),
        );
        self::assertSame('docker compose run --rm ci', $runtime->transformCommand('docker compose run --rm ci'));
    }

    public function testFlagIsNotTakenForAService(): void
    {
        $root = $this->initRepo();
        file_put_contents($root . '/docker-compose.yml', "services:\n  dev: {}\n");

        self::assertNull($this->runtime('docker compose run --no-deps composer', $root));
    }

    public function testLegacySpellingStillRunsComposeV2(): void
    {
        $root = $this->initRepo();
        file_put_contents($root . '/docker-compose.yml', "services:\n  dev: {}\n");

        $runtime = $this->runtime('docker-compose run --rm dev composer', $root);

        self::assertNotNull($runtime);
        // GitHub runners ship only Compose v2; the v1 binary is often absent.
        self::assertSame('docker compose', $runtime->composeCli());
        self::assertSame(
            'docker exec ' . escapeshellarg('dev-upgrade-keepalive') . ' composer ci',
            $runtime->transformCommand('docker-compose run --rm dev composer ci'),
        );
    }
}
