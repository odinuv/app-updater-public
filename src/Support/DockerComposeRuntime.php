<?php

declare(strict_types=1);

namespace App\Support;

use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * Persistent docker-compose dev container for the upgrade pipeline.
 *
 * The README's usual `docker compose run --rm dev composer …` entry point creates and destroys
 * a container per invocation; across hundreds of composer/phpstan/phpunit calls, container
 * creation and the mysql health probe dominate wall time at ~20s each.
 *
 * `docker compose up -d` is no help — the `dev` service is a one-shot worker whose entrypoint
 * runs its command and exits, so a later `compose exec` fails with "service is not running".
 * Instead we start a dedicated *keepalive* container from the same service with a blocking
 * command and a deterministic name, and rewrite the run invocations to `docker exec` into it.
 * The blocking command is `sleep infinity` rather than `tail -f /dev/null
 *
 * `tryDetect` returns null for anything that isn't a `docker compose run [--rm]` invocation, and
 * the caller then passes its commands through unchanged.
 */
final class DockerComposeRuntime
{
    private function __construct(
        private readonly string $service,
        /** Directory the `docker compose` commands run in — where the compose file lives. */
        private readonly string $composeDir,
        private readonly ShellRunner $shell,
        private readonly LoggerInterface $logger,
        /** `docker compose` or legacy `docker-compose` */
        private readonly string $cli,
        /** Matched prefix incl. trailing space, e.g. "docker compose run --rm dev " */
        private readonly string $runPrefix,
        /** Deterministic name of the long-lived container we exec into. */
        private readonly string $keepaliveName,
    ) {
    }

    /** The compose service the keepalive runs, i.e. where the pipeline runs every test. */
    public function service(): string
    {
        return $this->service;
    }

    /** Directory the compose commands run in (the compose file's directory). */
    public function composeDir(): string
    {
        return $this->composeDir;
    }

    /**
     * Null for anything that isn't a `docker compose run [--rm] <service>` invocation — host
     * composer and custom wrappers gain nothing from a persistent container.
     */
    public static function tryDetect(
        string $composerCommand,
        string $workDir,
        ShellRunner $shell,
        LoggerInterface $logger,
    ): ?self {
        // Both `docker compose` (v2) and the legacy `docker-compose` spelling; `--rm` is optional
        // because some READMEs omit it and without the keepalive nothing installs the container's vendor/.
        $pattern = '/^((docker(?:[ -])compose)\s+run\s+(?:--rm\s+)?([^\s-]\S*)\s+)composer$/';
        if (preg_match($pattern, trim($composerCommand), $m) !== 1) {
            return null;
        }
        $service = $m[3];

        return new self(
            service:       $service,
            composeDir:    self::resolveComposeDir($workDir, $shell),
            shell:         $shell,
            logger:        $logger,
            // Our own compose calls always use v2: runners often lack the legacy `docker-compose`
            // binary. The README's spelling only matters for recognising its commands.
            cli:           'docker compose',
            runPrefix:     $m[1],
            keepaliveName: $service . '-upgrade-keepalive',
        );
    }

    /**
     * `docker compose` must run from the directory holding the compose file: the workDir for a
     * plain repo, the git root for a monorepo-subdir library. The keepalive container inherits
     * the service's own `working_dir`, so `docker exec` still lands in the library subdir
     * wherever compose was invoked from.
     */
    private static function resolveComposeDir(string $workDir, ShellRunner $shell): string
    {
        if (self::hasComposeFile($workDir)) {
            return realpath($workDir) ?: $workDir;
        }

        $top = $shell->run($workDir, 'git rev-parse --show-toplevel');
        if ($top->successful()) {
            $root = trim($top->output);
            if ($root !== '' && self::hasComposeFile($root)) {
                return realpath($root) ?: $root;
            }
        }

        return realpath($workDir) ?: $workDir;
    }

    private static function hasComposeFile(string $dir): bool
    {
        foreach (['docker-compose.yml', 'docker-compose.yaml', 'compose.yml', 'compose.yaml'] as $name) {
            if (file_exists(rtrim($dir, '/\\') . '/' . $name)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Removes any leftover stack and keepalive container from a prior run. `compose down` keeps
     * named volumes, so mysql data survives; the explicit `docker rm -f` is needed because a
     * `run`-created container must be gone before `start()` can re-use its name. Errors are
     * non-fatal — a broken compose surfaces loudly in `start()` a moment later.
     */
    public function cleanup(): void
    {
        $this->logger->info('DockerComposeRuntime: tearing down any prior stack', [
            'keepalive' => $this->keepaliveName,
        ]);
        $this->shell->run($this->composeDir, sprintf('docker rm -f %s 2>&1', escapeshellarg($this->keepaliveName)));
        $result = $this->shell->run($this->composeDir, sprintf('%s down 2>&1', $this->compose()));
        if (!$result->successful()) {
            $this->logger->warning('DockerComposeRuntime: compose down returned non-zero (continuing)', [
                'exit_code' => $result->exitCode,
                'output'    => $result->output,
            ]);
        }
    }

    /**
     * Starts the long-lived keepalive container. `compose run -d` honours the service's
     * `depends_on`, so mysql comes up healthy first.
     */
    public function start(bool $forceBuild = false): void
    {
        $this->logger->info('DockerComposeRuntime: starting keepalive dev container', [
            'service'    => $this->service,
            'keepalive'  => $this->keepaliveName,
            'forceBuild' => $forceBuild,
        ]);
        // Recent Compose delegates `run --build` to buildx-bake, which fails on some setups
        // with "invalid file request Dockerfile"; this routes it through Compose's own BuildKit
        // path instead. putenv reaches the docker subprocess via the inherited env.
        putenv('COMPOSE_BAKE=false');
        $runFlags  = $forceBuild ? '--build -d' : '-d';
        $uid = function_exists('posix_getuid') ? posix_getuid() : null;
        $gid = function_exists('posix_getgid') ? posix_getgid() : null;
        $userFlags = self::hostUserFlags(PHP_OS_FAMILY, $uid, $gid);
        if ($userFlags !== '') {
            $imageGid  = self::imageGid($this->imageUserGid($forceBuild));
            $userFlags = self::hostUserFlags(PHP_OS_FAMILY, $uid, $imageGid ?? $gid);
        }
        $scriptFlags = self::skipScriptsFlags((string) @file_get_contents($this->composeDir . '/Dockerfile'));
        $authFlags = self::composerAuthFlags(getenv('COMPOSER_AUTH'));
        // See UpgradeCommand: an exec'd composer doesn't inherit the host's env, so it goes here too.
        $command = sprintf(
            '%s run %s%s%s%s -e COMPOSER_NO_SECURITY_BLOCKING=1 --name %s %s sleep infinity 2>&1',
            $this->compose(),
            $runFlags,
            $userFlags === '' ? '' : ' ' . $userFlags,
            $scriptFlags === '' ? '' : ' ' . $scriptFlags,
            $authFlags === '' ? '' : ' ' . $authFlags,
            escapeshellarg($this->keepaliveName),
            escapeshellarg($this->service),
        );
        $result = $this->shell->run($this->composeDir, $command);
        if (!$result->successful()) {
            throw new RuntimeException(sprintf(
                "Failed to start keepalive dev container (`%s`):\n%s",
                rtrim($command, ' 2>&1'),
                $result->output,
            ));
        }

        $this->installDependencies();
    }

    /**
     * Installs dependencies inside the container, the way the repo's CI does. The bind-mounted
     * `vendor/` may have been resolved against a different PHP, whose `platform_check.php` then
     * aborts every script; reinstalling regenerates it for the container's PHP. Non-fatal — the
     * first build step surfaces the underlying problem with full output.
     */
    private function installDependencies(): void
    {
        $this->logger->info('DockerComposeRuntime: installing dependencies in keepalive container', [
            'keepalive' => $this->keepaliveName,
        ]);
        $result = $this->shell->run(
            $this->composeDir,
            sprintf('docker exec %s composer install --no-interaction 2>&1', escapeshellarg($this->keepaliveName)),
        );
        if (!$result->successful()) {
            $this->logger->warning('DockerComposeRuntime: composer install in container failed (continuing)', [
                'exit_code' => $result->exitCode,
                'output'    => $result->output,
            ]);
        }
    }

    /**
     * Rebuilds the service image and replaces the keepalive container with one from it. Called
     * after the servicing step bumps the service's PHP, so every subsequent `docker exec` runs
     * on the target PHP rather than the version the container booted with. The name is
     * unchanged, so the already-rewritten commands keep working.
     *
     * @throws RuntimeException if the rebuild fails — the caller decides how fatal that is,
     *         knowing later steps would otherwise still run on the old PHP.
     */
    public function rebuild(): void
    {
        $this->logger->info('DockerComposeRuntime: rebuilding + restarting keepalive', [
            'service'   => $this->service,
            'keepalive' => $this->keepaliveName,
        ]);

        $this->shell->run($this->composeDir, sprintf('docker rm -f %s 2>&1', escapeshellarg($this->keepaliveName)));
        $this->start(forceBuild: true);
    }

    /**
     * Rewrites `docker compose run --rm <service> composer …` to `docker exec <keepalive>
     * composer …`, passing anything else through. No `-T` needed: plain `docker exec`, unlike
     * `compose exec`, allocates no TTY by default.
     */
    /**
     * Forwards the host's COMPOSER_AUTH by name only, so the token never appears in a logged
     * command. A target with GitHub `vcs` repositories otherwise hits
     * the GitHub API anonymously; once the 60-requests-an-hour limit runs out, composer falls back
     * to an SSH clone the container has no key for, and the install fails.
     */
    public static function composerAuthFlags(string|false $composerAuth): string
    {
        return $composerAuth === false || $composerAuth === '' ? '' : '-e COMPOSER_AUTH';
    }

    /**
     * Runs the keepalive (and so every `docker exec` into it) as the host user on Linux, where a bind
     * mount keeps host ownership: GitHub runners are uid 1001 while skeleton images run as `app`
     * (1000), which then can't create `vendor/` and trips git's "dubious ownership". Files the
     * container writes stay editable by the host-side steps. That uid has no home in the image, so
     * HOME and COMPOSER_HOME move to /tmp. Docker Desktop maps ownership already; root needs nothing.
     */
    public static function hostUserFlags(string $osFamily, ?int $uid, ?int $gid): string
    {
        if ($osFamily !== 'Linux' || $uid === null || $gid === null || $uid === 0) {
            return '';
        }

        return sprintf('--user %d:%d -e HOME=/tmp -e COMPOSER_HOME=/tmp/composer', $uid, $gid);
    }

    /**
     * `id -g` output of the image's own USER, from a throwaway container. Built here when asked,
     * so the keepalive started next reuses the image.
     */
    private function imageUserGid(bool $forceBuild): string
    {
        $result = $this->shell->run($this->composeDir, sprintf(
            '%s run --rm --no-deps%s --entrypoint id %s -g',
            $this->compose(),
            $forceBuild ? ' --build' : '',
            escapeshellarg($this->service),
        ));

        return $result->successful() ? $result->output : '';
    }

    /**
     * The gid `hostUserFlags` should run under: the image user's primary group, so code that
     * shares files through it may still `chgrp` to it once the uid is swapped. keboola/data-loader-api
     * chgrps every notebook and data dir to gid 1000, its image user's group, and failed with
     * "Operation not permitted" under the runner's gid. Files stay owned by the host uid, which is
     * all the host-side steps and git's ownership check look at. `compose run` has no
     * `--group-add`, so the gid is the only place to put it. Null for root's group or output that
     * isn't a gid; reads the last line, past any build output.
     */
    public static function imageGid(string $idOutput): ?int
    {
        $lines = preg_split('/\R/', trim($idOutput)) ?: [];
        $last  = trim((string) end($lines));

        return preg_match('/^[1-9]\d*$/', $last) === 1 ? (int) $last : null;
    }

    /**
     * Skips the composer events that shape `vendor/` in the keepalive when the image installs its
     * vendor with `--no-scripts`, so every install and update the pipeline runs leaves the vendor
     * CI tests against. A `pre-autoload-dump` like `Google\Task\Composer::cleanup` otherwise prunes
     * classes CI still has: PHPStan baseline then pinned `class.notFound`
     * errors that CI rejected as unmatched. Named scripts (`composer ci`, `composer phpstan`) still run.
     *
     * The `*-install-cmd` / `*-update-cmd` events stay: they hold Symfony's auto-scripts, which
     * such images run at container start instead. Skipping them left no `cache:clear`, so PHPStan found no
     * container XML, and an update would leave a stale one.
     */
    public static function skipScriptsFlags(string $dockerfile): string
    {
        // Joins `\`-continued lines, where the install flags usually sit.
        $dockerfile = (string) preg_replace('/\\\\\r?\n/', ' ', $dockerfile);
        if (preg_match('/\bcomposer\s+install\b[^\n]*--no-scripts\b/', $dockerfile) !== 1) {
            return '';
        }

        return '-e COMPOSER_SKIP_SCRIPTS=' . implode(',', [
            'pre-autoload-dump', 'post-autoload-dump',
            'pre-package-install', 'post-package-install', 'pre-package-update', 'post-package-update',
            'pre-package-uninstall', 'post-package-uninstall',
        ]);
    }

    public function composeCli(): string
    {
        return $this->cli;
    }

    /** The compose CLI plus `envFileFlags`, read at call time: render-env writes `.env.local` before the run. */
    private function compose(): string
    {
        $flags = self::envFileFlags($this->composeDir);

        return $flags === '' ? $this->cli : $this->cli . ' ' . $flags;
    }

    /**
     * Makes `.env.local` override `.env` for compose's own `${VAR}` interpolation, as Symfony's
     * Dotenv does for the app. The CI renders target settings (Terraform outputs, `TARGET_<UNIT>__*`
     * secrets) only into `.env.local`, while compose reads just `.env` by default — so sidecars
     * wired as default stack and rejected the test token. Naming any `--env-file` drops compose's
     * implicit `.env`, hence both, `.env` first so the later file wins. Empty without `.env.local`,
     * leaving local runs and the target's own CI untouched.
     */
    public static function envFileFlags(string $composeDir): string
    {
        $dir = rtrim($composeDir, '/\\');
        if (!is_file($dir . '/.env.local')) {
            return '';
        }
        $files = is_file($dir . '/.env') ? ['.env', '.env.local'] : ['.env.local'];

        return implode(' ', array_map(static fn (string $file): string => '--env-file ' . $file, $files));
    }

    public function transformCommand(string $command): string
    {
        if (str_starts_with($command, $this->runPrefix)) {
            return sprintf('docker exec %s ', escapeshellarg($this->keepaliveName))
                . substr($command, strlen($this->runPrefix));
        }
        return $command;
    }
}
