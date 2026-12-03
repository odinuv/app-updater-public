<?php

declare(strict_types=1);

namespace App\Step;

use App\Agent\CodeFixerAgent;
use App\Support\AppNamespace;
use App\Support\ComposerJson;
use App\Support\DockerfileValidator;
use App\Support\EphemeralBuildRetry;
use App\Support\PhpExtensionsDockerfile;
use App\Support\ShellRunner;
use App\Support\TargetVersions;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Throwable;

/**
 * Migrates an Apache-based Symfony application to RoadRunner. Needs an application (not a
 * library) whose Dockerfile is still `-apache`, plus a `--skeleton-path` checkout. The app keeps
 * its own PHP (`php:X.Y-apache` → `php:X.Y-cli`) whatever the skeleton's is; if the skeleton's
 * RoadRunner or config doesn't work on that PHP, the build fails and says so.
 *
 * The Dockerfile is rewritten by the model, with the skeleton's Dockerfile as the reference: app
 * Dockerfiles differ too much in shape for pattern edits. Each
 * attempt must pass {@see RoadrunnerDockerfileGuard}, and once the rest of the migration is in
 * place every named stage must build; failures go back to the model, up to MAX_ATTEMPTS in all.
 * An accepted Dockerfile gets the standard extension layout ({@see PhpExtensionsDockerfile})
 * before it is written, whatever installer tag or extension order the model copied.
 */
final class RoadrunnerStep extends AbstractStep
{
    private const int MAX_ATTEMPTS = 3;

    /** Copied verbatim when the skeleton has them; Runtime/Runner only exist past the RR v3 move. */
    private const array SKELETON_SOURCES = [
        'src/Roadrunner/LogsHandlerFactory.php',
        'src/Roadrunner/RoadrunnerLogsHandler.php',
        'src/Roadrunner/Runtime.php',
        'src/Roadrunner/Runner.php',
    ];

    /**
     * The update runs in the old Apache keepalive, before the rebuild, so composer sees only that
     * image's extensions. RoadRunner's worker needs ext-sockets, which the migrated Dockerfile
     * installs. The ignore is backed by the stage
     * builds: the app stage's `composer install` rejects the new lock if the image lacks sockets.
     */
    public const string COMPOSER_UPDATE_ARGS = 'update roadrunner-php/app-logger runtime/roadrunner-symfony-nyholm'
        . ' keboola/cors --with-dependencies --ignore-platform-req=ext-sockets';

    public function __construct(
        ShellRunner $shell,
        #[Autowire(service: 'monolog.logger.agent')] LoggerInterface $logger,
        private readonly EphemeralBuildRetry $ephemeralRetry,
        private readonly CodeFixerAgent $codeFixer,
        private readonly TargetVersions $targets,
    ) {
        parent::__construct($shell, $logger);
    }

    public function run(StepContext $ctx): StepResult
    {

        if ($ctx->isLibrary) {
            return StepResult::prerequisiteFailed(
                'IS_LIBRARY is true. This migration only applies to applications.',
            );
        }

        $dockerfilePath = $ctx->workDir . '/Dockerfile';
        if (!file_exists($dockerfilePath)) {
            return StepResult::prerequisiteFailed('No Dockerfile found.');
        }

        $dockerfileContent = (string) file_get_contents($dockerfilePath);

        if (!preg_match('/^FROM\s+php:[^\s]+-apache\b/m', $dockerfileContent)) {
            return StepResult::nothingToDo('Not an Apache application. Migration skipped.');
        }

        if ($ctx->skeletonPath === '') {
            return StepResult::prerequisiteFailed(
                'No --skeleton-path provided. Cannot perform RoadRunner migration.',
            );
        }

        $skeletonDockerfilePath = $ctx->skeletonPath . '/Dockerfile';
        if (!file_exists($skeletonDockerfilePath)) {
            return StepResult::prerequisiteFailed('No Dockerfile found in skeleton.');
        }
        $skeletonDockerfileContent = (string) file_get_contents($skeletonDockerfilePath);

        $skeletonFiles = $this->readSkeletonFiles($ctx->skeletonPath);
        if (is_string($skeletonFiles)) {
            return StepResult::prerequisiteFailed($skeletonFiles);
        }
        // The skeleton's classes, and the .rr*.yaml naming its runtime, move into the app's namespace.
        $ns = file_exists($ctx->workDir . '/composer.json')
            ? AppNamespace::ofComposerJson((string) file_get_contents($ctx->workDir . '/composer.json'))
            : new AppNamespace();
        foreach ($skeletonFiles as $rel => $content) {
            if (str_starts_with($rel, 'src/') || str_starts_with($rel, 'docker/.rr')) {
                $skeletonFiles[$rel] = $ns->rewrite($content);
            }
        }

        $attempts      = 0;
        $newDockerfile = $this->migrateDockerfile($dockerfileContent, $skeletonDockerfileContent, '', $attempts);
        if ($newDockerfile instanceof StepResult) {
            return $newDockerfile;
        }
        file_put_contents($dockerfilePath, $newDockerfile);
        $this->logger->info('RoadrunnerStep: Dockerfile updated');

        $entrypointPath = $ctx->workDir . '/bin/app-entrypoint.sh';
        if (!file_exists($entrypointPath) && isset($skeletonFiles['bin/app-entrypoint.sh'])) {
            $this->ensureDir(dirname($entrypointPath));
            file_put_contents($entrypointPath, $skeletonFiles['bin/app-entrypoint.sh']);
            $this->shell->run($ctx->workDir, sprintf('chmod +x %s', escapeshellarg($entrypointPath)));
            $this->logger->info('RoadrunnerStep: bin/app-entrypoint.sh created');
        }

        $dockerDir = $ctx->workDir . '/docker';
        $this->ensureDir($dockerDir);

        if (isset($skeletonFiles['docker/.rr.yaml'])) {
            file_put_contents($ctx->workDir . '/docker/.rr.yaml', $skeletonFiles['docker/.rr.yaml']);
            $this->logger->info('RoadrunnerStep: docker/.rr.yaml created');
        }
        if (isset($skeletonFiles['docker/.rr.dev.yaml'])) {
            file_put_contents($ctx->workDir . '/docker/.rr.dev.yaml', $skeletonFiles['docker/.rr.dev.yaml']);
            $this->logger->info('RoadrunnerStep: docker/.rr.dev.yaml created');
        }

        $composerPath = $ctx->workDir . '/composer.json';
        if (!file_exists($composerPath)) {
            return StepResult::prerequisiteFailed('composer.json not found in WORK_DIR.');
        }

        $this->updateComposerJson($composerPath, $ctx->skeletonPath . '/composer.json');
        $this->logger->info('RoadrunnerStep: composer.json updated');

        $updateResult = $this->runComposerCommand($ctx, self::COMPOSER_UPDATE_ARGS . ' 2>&1');

        if (!$updateResult->successful()) {
            return StepResult::buildFailed(sprintf(
                "COMPOSER_UPDATE_FAILED: composer update for RoadRunner packages failed.\n\n%s",
                $updateResult->output,
            ));
        }

        $this->logger->info('RoadrunnerStep: composer update OK');

        $nyholmYamlPath = $ctx->workDir . '/config/packages/nyholm_psr7.yaml';
        $this->ensureDir(dirname($nyholmYamlPath));
        if (isset($skeletonFiles['config/packages/nyholm_psr7.yaml'])) {
            file_put_contents($nyholmYamlPath, $skeletonFiles['config/packages/nyholm_psr7.yaml']);
            $this->logger->info('RoadrunnerStep: config/packages/nyholm_psr7.yaml created');
        }

        $monologPath = $ctx->workDir . '/config/packages/monolog.yaml';
        if (file_exists($monologPath)) {
            $this->updateMonologYaml($monologPath);
            $this->logger->info('RoadrunnerStep: config/packages/monolog.yaml updated');
        }

        $servicesPath = $ctx->workDir . '/config/services.yaml';
        if (file_exists($servicesPath)) {
            $keboolaFormatter = ComposerJson::read($composerPath)
                ->getRequirePackage('keboola/api-error-control') !== null;
            $this->updateServicesYaml($servicesPath, $keboolaFormatter, $ns);
            $this->logger->info('RoadrunnerStep: config/services.yaml updated');
        }

        $frameworkPath = $ctx->workDir . '/config/packages/framework.yaml';
        if (file_exists($frameworkPath)) {
            $this->updateFrameworkYaml($frameworkPath, $ctx->skeletonPath . '/config/packages/framework.yaml');
        }

        $rrSrcDir = $ctx->workDir . '/src/Roadrunner';
        $this->ensureDir($rrSrcDir);

        // A skeleton past keboola/symfony-skeleton#35 runs its own App\Roadrunner\Runtime, which its
        // .rr.yaml and LogsHandlerFactory name; without Runtime.php and Runner.php. They are
        // the nyholm package's own classes moved into the app, so they run on its dependencies until
        // roadrunner-v3 swaps the package out.
        foreach (self::SKELETON_SOURCES as $rel) {
            if (isset($skeletonFiles[$rel])) {
                file_put_contents($ctx->workDir . '/' . $rel, $skeletonFiles[$rel]);
                $this->logger->info("RoadrunnerStep: {$rel} copied");
            }
        }

        $phpIniPath = $ctx->workDir . '/docker/php.ini';
        if (file_exists($phpIniPath)) {
            $phpIniContent = (string) file_get_contents($phpIniPath);
            $cleaned = (string) preg_replace('/^session\.sid_bits_per_character\s*=.*\n?/m', '', $phpIniContent);
            if ($cleaned !== $phpIniContent) {
                file_put_contents($phpIniPath, $cleaned);
                $this->logger->info('RoadrunnerStep: docker/php.ini: removed session.sid_bits_per_character');
            }
        }

        $this->deleteApacheArtifacts($ctx->workDir, $dockerfileContent);

        $dockerignorePath = $ctx->workDir . '/.dockerignore';
        if (file_exists($dockerignorePath)) {
            $dockerignore = (string) file_get_contents($dockerignorePath);
            if (!str_contains($dockerignore, 'provisioning/')) {
                file_put_contents($dockerignorePath, rtrim($dockerignore) . "\nprovisioning/\n");
                $this->logger->info('RoadrunnerStep: added provisioning/ to .dockerignore');
            }
        }

        // Only now: the stages copy files (.rr.yaml, the entrypoint) the steps above put in place.
        $invalid = $this->buildDockerfile($ctx, $dockerfileContent, $skeletonDockerfileContent, $attempts);
        if ($invalid !== null) {
            return $invalid;
        }

        // Without a rebuild every later step keeps running in the old keepalive.
        if ($ctx->dockerRuntime !== null) {
            try {
                $ctx->dockerRuntime->rebuild();
            } catch (Throwable $e) {
                return StepResult::buildFailed(
                    "DOCKER_REBUILD_FAILED: dev container did not build after the RoadRunner migration.\n\n"
                    . $e->getMessage(),
                );
            }
        }

        return $this->runBuildAndReport($ctx);
    }

    /**
     * Asks the model for a migrated Dockerfile until one passes the guard, counting into $attempts.
     */
    private function migrateDockerfile(
        string $original,
        string $skeleton,
        string $feedback,
        int &$attempts,
    ): string|StepResult {
        while ($attempts < self::MAX_ATTEMPTS) {
            $attempts++;
            try {
                $migrated = $this->codeFixer->migrateDockerfileToRoadrunner($original, $skeleton, $feedback);
            } catch (Throwable $e) {
                $feedback = 'The previous request failed: ' . $e->getMessage();
                continue;
            }
            $problems = RoadrunnerDockerfileGuard::violations($original, $migrated);
            if ($problems === []) {
                return PhpExtensionsDockerfile::normalize(
                    rtrim($migrated) . "\n",
                    $this->targets->phpExtensionInstallerVersion(),
                    $this->targets->phpBaseExtensions(),
                );
            }
            $feedback = '- ' . implode("\n- ", $problems);
            $this->logger->warning('RoadrunnerStep: migrated Dockerfile rejected', ['problems' => $problems]);
        }

        return StepResult::buildFailed(
            'DOCKERFILE_MIGRATION_FAILED: no acceptable RoadRunner Dockerfile after '
            . self::MAX_ATTEMPTS . " attempts.\n\n" . $feedback,
        );
    }

    /**
     * Builds every named stage (applications on a docker runtime only); a build error goes back to
     * the model while attempts remain, and the Dockerfile is rewritten and rebuilt.
     */
    private function buildDockerfile(StepContext $ctx, string $original, string $skeleton, int &$attempts): ?StepResult
    {
        if ($ctx->dockerRuntime === null) {
            return null;
        }
        $dockerfilePath = $ctx->workDir . '/Dockerfile';

        while (($error = DockerfileValidator::validate($this->shell, $ctx->workDir)) !== null) {
            $this->logger->warning('RoadrunnerStep: migrated Dockerfile does not build', ['error' => $error]);
            if ($attempts >= self::MAX_ATTEMPTS) {
                return StepResult::buildFailed(
                    "DOCKERFILE_INVALID: the migrated Dockerfile does not build.\n\n" . $error,
                );
            }
            $retry = $this->migrateDockerfile($original, $skeleton, $error, $attempts);
            if ($retry instanceof StepResult) {
                return $retry;
            }
            file_put_contents($dockerfilePath, $retry);
        }

        return null;
    }


    /**
     * [relativePath => content] for every required skeleton file, or an error message string.
     *
     * @return array<string, string>|string
     */
    private function readSkeletonFiles(string $skeletonPath): array|string
    {
        $required = [
            'Dockerfile',
            'composer.json',
            'docker/.rr.yaml',
            'docker/.rr.dev.yaml',
            'docker/php.ini',
            'bin/app-entrypoint.sh',
            'config/packages/nyholm_psr7.yaml',
            'config/services.yaml',
            ...self::SKELETON_SOURCES,
        ];

        $files = [];
        $missing = [];

        foreach ($required as $rel) {
            $full = $skeletonPath . '/' . $rel;
            if (file_exists($full)) {
                $files[$rel] = (string) file_get_contents($full);
            } else {
                $missing[] = $rel;
            }
        }

        if ($missing !== []) {
            $this->logger->warning('RoadrunnerStep: some skeleton files are missing', ['missing' => $missing]);
            $critical = ['Dockerfile', 'composer.json'];
            $criticalMissing = array_intersect($critical, $missing);
            if ($criticalMissing !== []) {
                return sprintf(
                    'Required skeleton files not found: %s',
                    implode(', ', $criticalMissing),
                );
            }
        }

        return $files;
    }


    private function updateComposerJson(string $composerPath, string $skeletonComposerPath): void
    {
        $data = json_decode((string) file_get_contents($composerPath), true);
        if (!is_array($data)) {
            return;
        }

        $skeletonConstraints = [];
        if (file_exists($skeletonComposerPath)) {
            $skeletonData = json_decode((string) file_get_contents($skeletonComposerPath), true);
            if (is_array($skeletonData)) {
                $skeletonRequire = $skeletonData['require'] ?? [];
                if (is_array($skeletonRequire)) {
                    /** @var array<string, string> $skeletonRequire */
                    $skeletonConstraints = $skeletonRequire;
                }
            }
        }

        if (!isset($data['require']) || !is_array($data['require'])) {
            $data['require'] = [];
        }
        /** @var array<string, mixed> $require */
        $require = $data['require'];

        if (!isset($require['roadrunner-php/app-logger'])) {
            $require['roadrunner-php/app-logger'] = $skeletonConstraints['roadrunner-php/app-logger'] ?? '^1.0';
        }

        if (!isset($require['runtime/roadrunner-symfony-nyholm'])) {
            $require['runtime/roadrunner-symfony-nyholm'] = $skeletonConstraints['runtime/roadrunner-symfony-nyholm']
                ?? '^1.0';
        }

        if (isset($skeletonConstraints['keboola/cors']) && isset($require['keboola/cors'])) {
            $require['keboola/cors'] = $skeletonConstraints['keboola/cors'];
        }

        // Its recipe only ships public/.htaccess, which nothing reads once Apache is gone. The
        // partial update below drops it from the lock as a no-longer-required package.
        unset($require['symfony/apache-pack']);

        $data['require'] = $require;

        // runtime/roadrunner-symfony-nyholm pulls in symfony/runtime, a Composer plugin, which the
        // skeleton allows; An explicit choice the repo already made is left alone.
        // `allow-plugins: true` already allows every plugin.
        if (!isset($data['config']) || !is_array($data['config'])) {
            $data['config'] = [];
        }
        $allowPlugins = $data['config']['allow-plugins'] ?? [];
        if (is_array($allowPlugins) && !array_key_exists('symfony/runtime', $allowPlugins)) {
            $allowPlugins['symfony/runtime'] = true;
            $data['config']['allow-plugins'] = $allowPlugins;
        }

        // `ci` must trigger the post-install cmd that writes the RR config.
        if (isset($data['scripts']) && is_array($data['scripts'])) {
            /** @var array<string, mixed> $scripts */
            $scripts = $data['scripts'];
            if (isset($scripts['ci'])) {
                $ci = $scripts['ci'];
                if (is_array($ci) && !in_array('@post-install-cmd', $ci, true)) {
                    array_splice($ci, 1, 0, ['@post-install-cmd']);
                    $scripts['ci'] = $ci;
                } elseif (is_string($ci) && $ci !== '@post-install-cmd') {
                    $scripts['ci'] = [$ci, '@post-install-cmd'];
                }
                $data['scripts'] = $scripts;
            }
        }

        $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        file_put_contents($composerPath, $json . "\n");
    }


    private function updateMonologYaml(string $monologPath): void
    {
        $content = (string) file_get_contents($monologPath);

        // Under RoadRunner the worker's stdout is the protocol channel, so the stream handlers
        // writing to php://stdout have to go through the app's own logs handler service.
        $content = $this->replaceStreamHandlerWithService(
            $content,
            'main',
            'app.main_logs_handler',
        );

        $content = $this->replaceStreamHandlerWithService(
            $content,
            'stdout',
            'app.main_logs_handler',
        );

        file_put_contents($monologPath, self::withoutStderrDeprecationHandler($content));
    }

    /**
     * Drops a `when@prod` handler that streams the deprecation channel raw to php://stderr, and
     * excludes the channel from the `main` handler instead, as the skeleton does. Untouched when
     * `main` has no inline channel list to extend: removing the handler alone would route
     * deprecations into the app's logs.
     */
    public static function withoutStderrDeprecationHandler(string $content): string
    {
        $prodSection = '/^when@prod:[ \t]*\n(?:(?:[ \t][^\n]*)?\n)*/m';
        if (preg_match($prodSection, $content, $section, PREG_OFFSET_CAPTURE) !== 1) {
            return $content;
        }
        [$prod, $offset] = $section[0];

        $handler = '/^\n?([ \t]+)deprecation:[ \t]*\n(?:\1[ \t]+[^\n]*\n)*/m';
        if (preg_match($handler, $prod, $h) !== 1 || !str_contains($h[0], 'php://stderr')) {
            return $content;
        }
        $updated = (string) preg_replace($handler, '', $prod, 1);

        $mainChannels = '/^(([ \t]+)main:[ \t]*\n(?:\2[ \t]+(?!channels:)[^\n]*\n)*\2[ \t]+channels:[ \t]*\[)'
            . '([^\]\n]*)\]/m';
        if (preg_match($mainChannels, $updated, $mc) !== 1) {
            return $content;
        }
        if (!str_contains($mc[3], 'deprecation')) {
            $quote = str_contains($mc[3], '"') ? '"' : "'";
            $list = rtrim($mc[3]);
            $trailing = substr($mc[3], strlen($list));
            $updated = (string) preg_replace_callback(
                $mainChannels,
                static fn (array $m): string => $m[1] . $list . ", {$quote}!deprecation{$quote}" . $trailing . ']',
                $updated,
                1,
            );
        }

        return substr($content, 0, $offset) . $updated . substr($content, $offset + strlen($prod));
    }

    /** Rewrites a named `type: stream` / `path: php://stdout` handler to `type: service` / `id:`. */
    private function replaceStreamHandlerWithService(
        string $content,
        string $handlerName,
        string $serviceId,
    ): string {
        return (string) preg_replace_callback(
            '/^([ \t]+' . preg_quote($handlerName, '/') . ':\n)((?:[ \t]+[^\n]+\n)*)/m',
            function (array $m) use ($serviceId): string {
                $header = $m[1];
                $body = $m[2];

                if (!preg_match('/^\s+type:\s+stream\b/m', $body)) {
                    return $m[0];
                }
                if (!preg_match('/^\s+path:\s+php:\/\/stdout\b/m', $body)) {
                    return $m[0];
                }

                $body = (string) preg_replace('/^(\s+)type:\s+stream\s*$/m', '${1}type: service', $body);

                $body = (string) preg_replace(
                    '/^(\s+)path:\s+php:\/\/stdout\s*$/m',
                    '${1}id: ' . $serviceId,
                    $body,
                );

                $body = (string) preg_replace('/^\s+formatter:[^\n]*\n/m', '', $body);

                return $header . $body;
            },
            $content,
        );
    }


    private function updateServicesYaml(string $servicesPath, bool $keboolaFormatter, AppNamespace $ns): void
    {
        $content = (string) file_get_contents($servicesPath);
        file_put_contents($servicesPath, self::servicesYamlWithLogsHandler($content, $keboolaFormatter, $ns));
    }

    /**
     * Appends the logs handler services, or adds `$rpcAddress` to a factory that predates it.
     * Without RR_RPC the skeleton's LogsHandlerFactory falls back to stderr, so worker logs never
     * reach RoadRunner.
     */
    public static function servicesYamlWithLogsHandler(
        string $content,
        bool $keboolaFormatter,
        AppNamespace $ns = new AppNamespace(),
    ): string {
        if (str_contains($content, 'app.main_logs_handler')) {
            if (str_contains($content, '$rpcAddress')) {
                return $content;
            }
            return (string) preg_replace(
                '/^([ \t]+)(\$appRuntime:[^\n]*\n)/m',
                '${1}${2}${1}$rpcAddress: \'%env(default::RR_RPC)%\'' . "\n",
                $content,
                1,
            );
        }

        $formatterService = $keboolaFormatter
            ? "\n    app.main_logger.formatter:\n"
                . "        class: Keboola\\ErrorControl\\Monolog\\Formatter\\JsonFormatter\n"
            : '';
        $formatterId = $keboolaFormatter ? 'app.main_logger.formatter' : 'monolog.formatter.json';

        $serviceBlock = <<<YAML

    app.main_logs_handler.factory:
        class: App\Roadrunner\LogsHandlerFactory
        arguments:
            \$appRuntime: '%env(default::APP_RUNTIME)%'
            \$rpcAddress: '%env(default::RR_RPC)%'
{$formatterService}
    app.main_logs_handler:
        class: Monolog\Handler\AbstractProcessingHandler
        factory: ['@app.main_logs_handler.factory', 'createHandler']
        calls:
            - ['setFormatter', ['@{$formatterId}']]
YAML;
        $serviceBlock = $ns->rewrite($serviceBlock);

        $indent = preg_match('/^services:[ \t]*\R(?:[ \t]*(?:#[^\n]*)?\R)*([ \t]+)\S/m', $content, $m) === 1
            ? $m[1]
            : '    ';
        if ($indent !== '    ') {
            $serviceBlock = (string) preg_replace_callback(
                '/^((?:    )+)/m',
                static fn (array $l): string => str_repeat($indent, intdiv(strlen($l[1]), 4)),
                $serviceBlock,
            );
        }

        return rtrim($content) . "\n" . $serviceBlock . "\n";
    }

    private function updateFrameworkYaml(string $frameworkPath, string $skeletonFrameworkPath): void
    {
        $skeleton = file_exists($skeletonFrameworkPath) ? (string) file_get_contents($skeletonFrameworkPath) : '';
        if (preg_match('/^[ \t]+trusted_proxies:[ \t]*\'([^\'\n]+)\'/m', $skeleton, $m) !== 1) {
            return;
        }
        $content = (string) file_get_contents($frameworkPath);
        $updated = self::frameworkYamlWithTrustedProxies($content, $m[1]);
        if ($updated !== $content) {
            file_put_contents($frameworkPath, $updated);
            $this->logger->info('RoadrunnerStep: config/packages/framework.yaml: trusted_proxies set');
        }
    }

    /**
     * Sets `framework.trusted_proxies` when it is missing or relies on REMOTE_ADDR. A RoadRunner
     * worker resolves REMOTE_ADDR once, from the first request it handles (usually a kube probe),
     * then ignores X-Forwarded-* from the real ingress for its whole life, so absolute URLs come
     * out as `http://`. Any other value is the app's own choice and stays.
     */
    public static function frameworkYamlWithTrustedProxies(string $content, string $proxies): string
    {
        $line = "trusted_proxies: '{$proxies}'";
        if (preg_match('/^([ \t]+)trusted_proxies:([^\n]*)$/m', $content, $m) === 1) {
            if (!str_contains($m[2], 'REMOTE_ADDR')) {
                return $content;
            }
            return (string) preg_replace('/^([ \t]+)trusted_proxies:[^\n]*$/m', '${1}' . $line, $content, 1);
        }
        if (preg_match('/^framework:[ \t]*\n(?:[ \t]*#[^\n]*\n|[ \t]*\n)*([ \t]+)\S/m', $content, $m) !== 1) {
            return $content;
        }
        $indent = $m[1];
        $comment = "{$indent}# Every private-network range: a long-lived RoadRunner worker would resolve REMOTE_ADDR\n"
            . "{$indent}# once, from its first request, and then ignore X-Forwarded-* from the ingress.\n";

        $insert = '${1}' . $comment . $indent . $line . "\n";

        return (string) preg_replace('/^(framework:[ \t]*\n)/m', $insert, $content, 1);
    }


    /**
     * Repo-relative sources a Dockerfile COPYs to a destination under $destPrefix, in order.
     * Other-stage copies (`--from=`), globs and the JSON form are skipped.
     *
     * @return list<string>
     */
    public static function copySources(string $dockerfile, string $destPrefix): array
    {
        $sources = [];
        foreach (preg_split('/\R/', $dockerfile) ?: [] as $line) {
            if (preg_match('/^\s*COPY\s+(?!\[)(.+)$/i', $line, $m) !== 1) {
                continue;
            }
            $tokens = preg_split('/\s+/', trim($m[1])) ?: [];
            if (preg_grep('/^--from=/i', $tokens) !== []) {
                continue;
            }
            $tokens = array_values(array_filter($tokens, static fn (string $t): bool => !str_starts_with($t, '--')));
            $dest = array_pop($tokens);
            if ($dest === null || !str_starts_with($dest, $destPrefix)) {
                continue;
            }
            foreach ($tokens as $source) {
                $source = rtrim((string) preg_replace('#^\./#', '', $source), '/');
                if ($source !== '' && $source !== '.' && strpbrk($source, '*?[') === false) {
                    $sources[] = $source;
                }
            }
        }

        return $sources;
    }

    /**
     * Deletes what the old Dockerfile copied into /etc/apache2: a `docker/apache2` tree
     * or flat files next to everything else. A fixed path list missed both `conf-enabled/` and the flat layout.
     */
    private function deleteApacheArtifacts(string $workDir, string $oldDockerfile): void
    {
        $file = $workDir . '/config/routes/framework.yaml';
        if (file_exists($file)) {
            unlink($file);
            $this->logger->info('RoadrunnerStep: deleted', ['file' => $file]);
        }

        foreach (self::copySources($oldDockerfile, '/etc/apache2/') as $source) {
            $path = $workDir . '/' . $source;
            if (!file_exists($path)) {
                continue;
            }
            $this->deleteTree($path);
            $this->logger->info('RoadrunnerStep: deleted Apache config', ['path' => $source]);

            for ($dir = dirname($path); $dir !== $workDir && is_dir($dir) && $this->isDirEmpty($dir);) {
                if (!$this->removeDir($dir)) {
                    break;
                }
                $dir = dirname($dir);
            }
        }
    }

    private function deleteTree(string $path): void
    {
        if (!is_dir($path)) {
            unlink($path);
            return;
        }
        foreach (array_diff(scandir($path) ?: [], ['.', '..']) as $item) {
            $this->deleteTree($path . '/' . $item);
        }
        $this->removeDir($path);
    }

    /**
     * Best effort: git tracks files, not directories, so a directory left behind empty changes
     * nothing in the commit.
     */
    private function removeDir(string $dir): bool
    {
        if (@rmdir($dir)) {
            return true;
        }
        $this->logger->warning('RoadrunnerStep: could not remove empty directory; left in place', ['dir' => $dir]);

        return false;
    }

    private function isDirEmpty(string $dir): bool
    {
        $items = scandir($dir);
        if ($items === false) {
            return false;
        }
        return count(array_diff($items, ['.', '..'])) === 0;
    }


    private function runBuildAndReport(StepContext $ctx): StepResult
    {
        if ($ctx->buildCommand === '') {
            $changedFiles = $this->shell->getChangedFiles($ctx->workDir);
            return $this->buildSuccessResult($changedFiles);
        }

        $buildResult = $this->ephemeralRetry->run(
            $ctx->workDir,
            $ctx->buildCommand,
            'RoadrunnerStep',
            $ctx->composerCommand,
        );

        if (!$buildResult->successful()) {
            $corrected = $this->trySelfCorrection($ctx, $buildResult->output);
            if ($corrected !== null) {
                return $corrected;
            }

            return StepResult::buildFailed(sprintf(
                "BUILD_FAILED: Build command failed after RoadRunner migration.\n\n%s",
                $buildResult->output,
            ));
        }

        $changedFiles = $this->shell->getChangedFiles($ctx->workDir);
        return $this->buildSuccessResult($changedFiles);
    }

    private function trySelfCorrection(StepContext $ctx, string $failureOutput): ?StepResult
    {
        // The only failure we can fix here: unknown ini directives in docker/php.ini.
        $phpIniPath = $ctx->workDir . '/docker/php.ini';
        if (!file_exists($phpIniPath)) {
            return null;
        }

        if (!preg_match(
            '/(?:Unknown directive|Unrecognized|unexpected|PHP Warning:)[^\n]*php\.ini/i',
            $failureOutput,
        )) {
            return null;
        }

        preg_match_all('/Unknown directive\s+([a-z_.]+)/i', $failureOutput, $matches);
        $directives = $matches[1];

        if ($directives === []) {
            return null;
        }

        $iniContent = (string) file_get_contents($phpIniPath);
        foreach ($directives as $directive) {
            $iniContent = (string) preg_replace('/^' . preg_quote($directive, '/') . '\s*=.*\n?/m', '', $iniContent);
        }
        file_put_contents($phpIniPath, $iniContent);

        $retryResult = $this->ephemeralRetry->run(
            $ctx->workDir,
            $ctx->buildCommand,
            'RoadrunnerStep',
            $ctx->composerCommand,
        );
        if (!$retryResult->successful()) {
            return StepResult::buildFailed(sprintf(
                "BUILD_FAILED: Build command failed after self-correction (removed unknown ini directives).\n\n%s",
                $retryResult->output,
            ));
        }

        $changedFiles = $this->shell->getChangedFiles($ctx->workDir);
        return $this->buildSuccessResult($changedFiles);
    }

    /**
     * @param list<string> $changedFiles
     */
    private function buildSuccessResult(array $changedFiles): StepResult
    {
        if ($changedFiles === []) {
            return StepResult::nothingToDo('RoadRunner migration: no file changes detected. Already migrated?');
        }

        $fileList = implode("\n", array_map(fn ($f) => "  {$f}", $changedFiles));

        return StepResult::success(
            sprintf(
                "RoadRunner migration complete.\nFiles changed:\n%s\nBuild validation: OK",
                $fileList,
            ),
            $changedFiles,
        );
    }


    private function ensureDir(string $dir): void
    {
        if (!is_dir($dir)) {
            mkdir($dir, 0o755, true);
        }
    }
}
