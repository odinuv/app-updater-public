<?php

declare(strict_types=1);

namespace App\Step;

use App\Support\ComposerJson;
use App\Support\ComposerOutcome;
use App\Support\ComposerUpgradeTrial;
use App\Support\ConstraintPolicy;
use App\Support\EphemeralBuildRetry;
use App\Support\ShellRunner;
use App\Support\SymfonyVersionLine;
use App\Support\TargetVersions;
use Psr\Log\LoggerInterface;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Upgrades symfony/* by **adding** the newest major supported by the TARGET PHP to each
 * constraint, keeping the existing alternatives: `^5.2|^6.2|^7.0` → `^5.2|^6.2|^7.0|^8.0`. A
 * major skipped in between is filled in too (`^6.4|^8.0` → `^6.4|^7.4|^8.0`), so a bundle that
 * caps framework-bundle below the target still leaves it a step up.
 *
 * The update pins Flex's `extra.symfony.require` when it would otherwise mix majors
 * ({@see AbstractStep::pinSymfonyVersionLine()}), and raises a 1.x-only symfony/flex to the
 * policy constraint when the target is 7 or later ({@see self::raisedFlexConstraint()}).
 *
 * Additive rather than replacing, because this step runs before the PHP bump: the container may
 * still be on a PHP the new Symfony major won't install on, and the older majors keep composer
 * resolving. `php-upgrade` then installs the new major and `reduce-constraints` trims the stale
 * lower ones — possibly only on a second pass, which is fine.
 *
 * Runs the build afterwards and applies the known mechanical fixes if it fails.
 */
final class SymfonyStep extends AbstractStep
{
    /**
     * PHP major.minor prefix → newest Symfony major installable on it.
     *
     * @var array<string, int>
     */
    private const array SYMFONY_MAJOR_BY_PHP = [
        '8.1' => 6,
        '8.2' => 7,
        '8.3' => 7,
        '8.4' => 8,
    ];

    /** Newest Symfony major for PHP 8.5+. */
    private const int DEFAULT_SYMFONY_MAJOR = 8;

    /** Shared prefix of the renamed HttpKernel event classes, factored out to keep the map readable. */
    private const string HK_EVENT = 'Symfony\Component\HttpKernel\Event\\';

    /**
     * Known class renames applied proactively to all PHP files under src/.
     *
     * @var array<string, string>
     */
    private const array CLASS_RENAMES = [
        // HttpKernel event class renames (Symfony 4→5+)
        self::HK_EVENT . 'GetResponseEvent'                    => self::HK_EVENT . 'RequestEvent',
        self::HK_EVENT . 'GetResponseForExceptionEvent'        => self::HK_EVENT . 'ExceptionEvent',
        self::HK_EVENT . 'GetResponseForControllerResultEvent' => self::HK_EVENT . 'ViewEvent',
        self::HK_EVENT . 'FilterControllerEvent'               => self::HK_EVENT . 'ControllerEvent',
        self::HK_EVENT . 'FilterResponseEvent'                 => self::HK_EVENT . 'ResponseEvent',
        self::HK_EVENT . 'PostResponseEvent'                   => self::HK_EVENT . 'TerminateEvent',
        // Route annotation → attribute (removed in Symfony 7.x)
        'Symfony\Component\Routing\Annotation\Route' => 'Symfony\Component\Routing\Attribute\Route',
    ];

    public function __construct(
        ShellRunner $shell,
        #[Autowire(service: 'monolog.logger.agent')] LoggerInterface $logger,
        private readonly EphemeralBuildRetry $ephemeralRetry,
        private readonly ComposerUpgradeTrial $trial,
        private readonly TargetVersions $targetVersions,
    ) {
        parent::__construct($shell, $logger);
    }

    public function run(StepContext $ctx): StepResult
    {

        $composerPath = $ctx->workDir . '/composer.json';
        if (!file_exists($composerPath)) {
            return StepResult::prerequisiteFailed('composer.json not found in WORK_DIR.');
        }

        $project = ComposerJson::read($composerPath);
        $symfonyPackages = $this->collectSymfonyPackages($project);

        if ($symfonyPackages === []) {
            return StepResult::nothingToDo('No symfony/* packages found in composer.json. Nothing to upgrade.');
        }

        $targetMajor = $this->resolveTargetMajor($ctx);

        // Only the packages missing the target major, or a major between their lowest and it,
        // need touching.
        $originalComposer = (string) file_get_contents($composerPath);
        $newConstraints = [];
        foreach ($symfonyPackages as $pkg) {
            $current = $this->currentConstraint($originalComposer, $pkg);
            $filled = $this->fillMissingMajors($current, $targetMajor);
            if ($filled !== $current) {
                ConstraintPolicy::enforce($current, $filled);
                $newConstraints[$pkg] = $filled;
            }
        }

        $currentFlex = $this->currentConstraint($originalComposer, 'symfony/flex');
        $flex = $currentFlex !== ''
            ? $this->raisedFlexConstraint($currentFlex, $targetMajor, $this->targetVersions->symfonyFlexConstraint())
            : null;
        if ($flex !== null) {
            ConstraintPolicy::enforce($currentFlex, $flex);
            $newConstraints['symfony/flex'] = $flex;
        }

        $this->logger->info('SymfonyStep: resolved target', [
            'php'            => $ctx->targetPhpVersion !== '' ? $ctx->targetPhpVersion : $ctx->phpVersion,
            'targetMajor'    => $targetMajor,
            'newConstraints' => $newConstraints,
        ]);

        if ($newConstraints === []) {
            return StepResult::nothingToDo(
                "All symfony/* packages already allow every major up to ^{$targetMajor}. Nothing to add.",
            );
        }

        // One attempt: additive, so it resolves as long as an existing major is installable on
        // the current PHP. The trial is here for its lock-less-library handling and its
        // snapshot/restore of composer.json.

        $attempts = [[
            'label'   => "^{$targetMajor}.0",
            'apply'   => function () use ($ctx, $composerPath, $originalComposer, $newConstraints): bool {
                $this->writeConstraints($composerPath, $originalComposer, $newConstraints);
                return $this->pinSymfonyVersionLine($ctx, '"symfony/*" --with-all-dependencies');
            },
            'command' => 'update "symfony/*" --with-all-dependencies --no-interaction 2>&1',
        ]];

        $lockPath = $ctx->workDir . '/composer.lock';
        $lockBefore = file_exists($lockPath) ? (string) file_get_contents($lockPath) : null;
        $trial = $this->trial->attempt($ctx, $attempts, 'SymfonyStep');

        if (!$trial->resolved) {
            return StepResult::nothingToDo(
                "symfony/* not updated — adding ^{$targetMajor} did not resolve (existing majors uninstallable "
                . 'on the current PHP), or a bundle holds framework-bundle below components already a major '
                . 'ahead. Left unchanged; a later run retries. See symfony.log for the detail.',
            );
        }

        $installedTarget = (string) $trial->label;

        // Widened constraints that move no locked symfony/* version upgraded nothing:
        // Lock-less libraries have nothing to compare and keep the widened constraint.
        if ($lockBefore !== null && !$this->symfonyMajorMoved($lockBefore, (string) file_get_contents($lockPath))) {
            file_put_contents($composerPath, $originalComposer);
            file_put_contents($lockPath, $lockBefore);
            return StepResult::nothingToDo(
                "symfony/* not updated — ^{$targetMajor} resolved but no locked symfony/* version moved; "
                . 'something outside symfony/* holds the line back (`composer why-not symfony/framework-bundle '
                . "{$targetMajor}.0` names it). Left unchanged; a later run retries.",
            );
        }

        $this->applyClassRenames($ctx);
        $this->applyYamlTagFixes($ctx);
        $this->applySecurityYamlFixes($ctx, $installedTarget);

        // The trial accepts an update whose post-update scripts failed — cache:clear on config
        // the new major rejects. The build can't be trusted to catch that: `composer ci` may stop
        // in phpstan before anything boots the kernel, and pass as a "PHPStan-only" failure. So
        // only in that case, re-run the scripts once the mechanical fixes are in.
        if ($trial->result?->outcome === ComposerOutcome::PostScriptFailure) {
            $scripts = $this->runComposerCommand($ctx, 'run-script post-update-cmd --no-interaction 2>&1');
            if (!$scripts->successful()) {
                $this->applyFrameworkYamlFixes($ctx, $scripts->output, $installedTarget);
                $scripts = $this->runComposerCommand($ctx, 'run-script post-update-cmd --no-interaction 2>&1');
            }
            if (!$scripts->successful()) {
                return StepResult::buildFailed(
                    'POST_UPDATE_SCRIPTS_FAILED: the post-update scripts (cache:clear) still fail after the '
                    . "mechanical Symfony fixes.\n\n{$scripts->output}",
                );
            }
        }

        $buildResult = $this->ephemeralRetry->run(
            $ctx->workDir,
            $ctx->buildCommand,
            'SymfonyStep',
            $ctx->composerCommand,
        );

        if ($buildResult->successful()) {
            return $this->buildSuccessResult($ctx, $installedTarget);
        }

        $this->applyFrameworkYamlFixes($ctx, $buildResult->output, $installedTarget);
        $this->applyDoctrineNativeLazyObjectsFix($ctx, $buildResult->output, $installedTarget);

        // PHPStan-only failures are handled by the subsequent symfony-phpstan-* steps.
        if ($this->isPhpstanOnlyFailure($buildResult->output)) {
            $this->logger->warning(
                'SymfonyStep: build has PHPStan errors — continuing; phpstan steps will fix them',
            );
            return $this->buildSuccessResult($ctx, $installedTarget);
        }

        $retry = $this->ephemeralRetry->run($ctx->workDir, $ctx->buildCommand, 'SymfonyStep', $ctx->composerCommand);
        if (!$retry->successful()) {
            if ($this->isPhpstanOnlyFailure($retry->output)) {
                $this->logger->warning('SymfonyStep: build still has PHPStan errors after fixes — continuing');
                return $this->buildSuccessResult($ctx, $installedTarget);
            }
            return StepResult::buildFailed(
                "BUILD_FAILED: Build still failing after mechanical Symfony fixes.\n\n{$retry->output}",
            );
        }

        return $this->buildSuccessResult($ctx, $installedTarget);
    }


    /** Newest Symfony major to add, chosen from the target PHP (falling back to the detected PHP). */
    private function resolveTargetMajor(StepContext $ctx): int
    {
        $php = $ctx->targetPhpVersion !== '' ? $ctx->targetPhpVersion : $ctx->phpVersion;
        foreach (self::SYMFONY_MAJOR_BY_PHP as $prefix => $major) {
            if (str_starts_with($php, $prefix)) {
                return $major;
            }
        }
        return self::DEFAULT_SYMFONY_MAJOR;
    }

    /** The require/require-dev constraint currently declared for $pkg, or '' if absent. */
    private function currentConstraint(string $composerJson, string $pkg): string
    {
        /** @var array<string, mixed>|null $data */
        $data = json_decode($composerJson, true);
        if (!is_array($data)) {
            return '';
        }
        foreach (['require', 'require-dev'] as $section) {
            $bucket = $data[$section] ?? null;
            if (is_array($bucket) && isset($bucket[$pkg]) && is_string($bucket[$pkg])) {
                return $bucket[$pkg];
            }
        }
        return '';
    }



    /**
     * symfony/* packages that do NOT follow Symfony's release cycle.
     *
     * @var list<string>
     */
    private const array SYMFONY_PACKAGE_EXCLUDES = [
        'symfony/flex',           // versioned independently (2.x); it is the Composer plugin
        'symfony/monolog-bundle', // versioned independently (3.x / 4.x)
    ];

    /**
     * Whether the update took any already-locked symfony/* package to a new major — what tells an
     * upgrade from an update that only rewrote constraints.
     */
    private function symfonyMajorMoved(string $lockBefore, string $lockAfter): bool
    {
        $after = SymfonyVersionLine::lockedVersions($lockAfter);
        foreach (SymfonyVersionLine::lockedVersions($lockBefore) as $name => $from) {
            if (!str_starts_with($name, 'symfony/') || in_array($name, self::SYMFONY_PACKAGE_EXCLUDES, true)) {
                continue;
            }
            if (isset($after[$name]) && $this->majorOf($after[$name]) !== $this->majorOf($from)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The policy Flex constraint when $current would block the target line, else null.
     * symfony/http-kernel 7.4+ conflicts with symfony/flex <2.10, so a `^1.x`-only Flex makes
     * composer quietly keep the whole line on 6.4. Any 2.x alternative already resolves past it.
     */
    private function raisedFlexConstraint(string $current, int $targetMajor, string $policy): ?string
    {
        if ($targetMajor < 7) {
            return null;
        }
        foreach (preg_split('/\s*\|+\s*/', trim($current)) ?: [] as $alt) {
            if ($this->majorOf($alt) >= 2) {
                return null;
            }
        }

        return $policy;
    }

    /**
     * @return list<string>
     */
    private function collectSymfonyPackages(ComposerJson $project): array
    {
        return array_values(array_filter(
            array_keys(array_merge($project->getRequire(), $project->getRequireDev())),
            fn (string $p) => str_starts_with($p, 'symfony/')
                && !in_array($p, self::SYMFONY_PACKAGE_EXCLUDES, true),
        ));
    }

    /**
     * Adds to $constraint every major from just above its lowest one up to $targetMajor that it
     * doesn't already allow, keeping the existing alternatives: `^6.4|^8.0` → `^6.4|^7.4|^8.0`.
     *
     * A skipped major is what strands an app whose bundles cap framework-bundle below the target:
     * `^6.4|^8.0` with a `^7.0` cap resolves only 6.4. A filled-in intermediate major is its LTS
     * minor (`^7.4` — every Symfony X.4 is LTS, and the earlier minors are long EOL); the target
     * major itself is `^N.0`, as before.
     *
     * A bare or wildcard alternative the step carries over is rewritten to a caret on the same
     * floor (`7.3` → `^7.3`), since ConstraintPolicy rejects the whole constraint otherwise;
     *
     * Only release-cycle majors ({@see SymfonyVersionLine::MIN_RELEASE_CYCLE_MAJOR}) count: an
     * independently versioned package is left alone, so maker-bundle's `^1.50` no longer grows
     * `|^2.4|…|^8.0`, and `^2.1|^7.0` only gains `^8.0`.
     */
    private function fillMissingMajors(string $constraint, int $targetMajor): string
    {
        /** @var list<array{int, string}> $alts major => alternative, in order */
        $alts = [];
        foreach (preg_split('/\s*\|+\s*/', trim($constraint)) ?: [] as $alt) {
            if ($alt !== '' && preg_match('/\d+/', $alt, $m) === 1) {
                // Composer reads `v6.4.10` as `6.4.10`; ConstraintPolicy accepts only the latter.
                $alt = (string) preg_replace('/^v(?=\d)/', '', $alt);
                if (preg_match('/^v?(\d+)(?:\.(\d+))?(?:\.\*)?$/', $alt, $bare) === 1) {
                    $alt = sprintf('^%d.%d', $bare[1], $bare[2] ?? 0);
                }
                $alts[] = [(int) $m[0], $alt];
            }
        }
        if ($alts === []) {
            return $constraint;
        }

        $present = array_column($alts, 0);
        $releaseCycle = array_filter($present, fn (int $m) => $m >= SymfonyVersionLine::MIN_RELEASE_CYCLE_MAJOR);
        if ($releaseCycle === []) {
            return $constraint;
        }
        $added = false;
        for ($major = min($releaseCycle) + 1; $major <= $targetMajor; $major++) {
            if (!in_array($major, $present, true)) {
                $alts[] = [$major, $major === $targetMajor ? "^{$major}.0" : "^{$major}.4"];
                $added = true;
            }
        }
        if (!$added) {
            return $constraint; // keeps the original spelling, e.g. `^6.4 || ^8.0`
        }

        usort($alts, static fn (array $a, array $b): int => $a[0] <=> $b[0]);
        return implode('|', array_column($alts, 1));
    }

    /**
     * Writes the given package constraints into composer.json (require or require-dev,
     * wherever each is declared), without changing any other keys.
     *
     * @param array<string, string> $constraints package => constraint
     */
    private function writeConstraints(string $composerPath, string $originalJson, array $constraints): void
    {
        /** @var array<string, mixed>|null $data */
        $data = json_decode($originalJson, true);
        if (!is_array($data)) {
            return;
        }

        foreach ($constraints as $pkg => $constraint) {
            foreach (['require', 'require-dev'] as $section) {
                $bucket = $data[$section] ?? null;
                if (!is_array($bucket) || !isset($bucket[$pkg]) || !is_string($bucket[$pkg])) {
                    continue;
                }
                $bucket[$pkg] = $constraint;
                $data[$section] = $bucket;
            }
        }

        file_put_contents(
            $composerPath,
            json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n",
        );
    }


    /**
     * Applies {@see self::CLASS_RENAMES} and {@see migrateMessageHandlerInterface()} to every PHP
     * file under src/.
     */
    private function applyClassRenames(StepContext $ctx): void
    {
        $srcDir = $ctx->workDir . '/src';
        if (!is_dir($srcDir)) {
            return;
        }

        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($srcDir));
        foreach ($iterator as $file) {
            if (!($file instanceof SplFileInfo) || !$file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }
            $content = (string) file_get_contents($file->getPathname());
            $new = $this->migrateMessageHandlerInterface(strtr($content, self::CLASS_RENAMES));
            if ($new !== $content) {
                $this->logger->info('SymfonyStep: applied class renames', ['file' => $file->getPathname()]);
                file_put_contents($file->getPathname(), $new);
            }
        }
    }

    /**
     * Swaps Messenger's `MessageHandlerInterface` (deprecated in 6.2, removed in 7.0) for the
     * `#[AsMessageHandler]` attribute; with the interface gone the handler class no longer loads,
     * and autoconfigure registers the attribute the same way. Rector's
     * MessageHandlerInterfaceToAttributeRector does this too, but only while reflection still
     * sees the interface, i.e. before the update — and this runs after it. An abstract class
     * only loses the interface, as in Rector's rule: the attribute would register it as a handler.
     * A file whose class declaration doesn't name the imported interface is left alone.
     */
    private function migrateMessageHandlerInterface(string $php): string
    {
        $useLine = '/^use Symfony\\\\Component\\\\Messenger\\\\Handler\\\\MessageHandlerInterface;\n/m';
        if (preg_match($useLine, $php) !== 1) {
            return $php;
        }

        $dropped = false;
        $attributed = false;
        $migrated = (string) preg_replace_callback(
            '/^((?:(?:final|abstract|readonly)\s+)*)class\s+(\w+)(\s+extends\s+[\\\\\w]+)?'
            . '\s+implements\s+([^{]+?)(\s*\{)/m',
            static function (array $m) use (&$dropped, &$attributed): string {
                $interfaces = array_map('trim', explode(',', $m[4]));
                $kept = array_values(array_filter(
                    $interfaces,
                    static fn (string $i): bool => $i !== 'MessageHandlerInterface',
                ));
                if ($kept === $interfaces) {
                    return $m[0];
                }
                $dropped = true;
                $declaration = $m[1] . 'class ' . $m[2] . $m[3]
                    . ($kept !== [] ? ' implements ' . implode(', ', $kept) : '') . $m[5];
                if (str_contains($m[1], 'abstract')) {
                    return $declaration;
                }
                $attributed = true;
                return "#[AsMessageHandler]\n" . $declaration;
            },
            $php,
        );
        if (!$dropped) {
            return $php;
        }

        $import = $attributed ? "use Symfony\\Component\\Messenger\\Attribute\\AsMessageHandler;\n" : '';
        return (string) preg_replace($useLine, $import, $migrated, 1);
    }

    /** Applies {@see migratePhpConstTags()} to every YAML file under config/. */
    private function applyYamlTagFixes(StepContext $ctx): void
    {
        $configDir = $ctx->workDir . '/config';
        if (!is_dir($configDir)) {
            return;
        }

        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($configDir));
        foreach ($iterator as $file) {
            if (!($file instanceof SplFileInfo) || !$file->isFile()
                || !in_array($file->getExtension(), ['yaml', 'yml'], true)) {
                continue;
            }
            $content = (string) file_get_contents($file->getPathname());
            $new = $this->migratePhpConstTags($content);
            if ($new !== $content) {
                $this->logger->info('SymfonyStep: migrated !php/const: tags', ['file' => $file->getPathname()]);
                file_put_contents($file->getPathname(), $new);
            }
        }
    }

    /**
     * `!php/const:PDO::X` → `!php/const PDO::X`. symfony/yaml 6.4 still evaluated the colon form
     * (as a mapping key too); 7.x rejects it, so cache:clear dies with "Mapping values are not
     * allowed in multi-line blocks".
     */
    private function migratePhpConstTags(string $yaml): string
    {
        return (string) preg_replace('#!php/const:(?=\S)#', '!php/const ', $yaml);
    }

    /** Applies {@see removeAuthenticatorManagerFlag()} to security.yaml on a 7+ install. */
    private function applySecurityYamlFixes(StepContext $ctx, string $installedTarget): void
    {
        $securityYaml = $ctx->workDir . '/config/packages/security.yaml';
        if ($this->majorOf($installedTarget) < 7 || !file_exists($securityYaml)) {
            return;
        }

        $content = (string) file_get_contents($securityYaml);
        $new = $this->removeAuthenticatorManagerFlag($content);
        if ($new !== $content) {
            $this->logger->info('SymfonyStep: removed security.enable_authenticator_manager');
            file_put_contents($securityYaml, $new);
        }
    }

    /**
     * Drops `enable_authenticator_manager`, which Symfony 7.0 removed: cache:clear then aborts
     * with `Unrecognized option "enable_authenticator_manager" under "security"`. Since 6.0 the
     * authenticator manager is the only security system, so the line was already a no-op.
     * Proactive rather than reactive like the framework.yaml keys, because the error surfaces in
     * the update's post-scripts, which the build output need not repeat.
     */
    private function removeAuthenticatorManagerFlag(string $yaml): string
    {
        return (string) preg_replace('/^[ \t]*enable_authenticator_manager:[^\n]*\n/m', '', $yaml);
    }

    /** Removes the framework.yaml keys Symfony 7 dropped — reactively, on the build error. */
    private function applyFrameworkYamlFixes(StepContext $ctx, string $buildOutput, string $installedTarget): void
    {
        if ($this->majorOf($installedTarget) < 7) {
            return;
        }

        $frameworkYaml = $ctx->workDir . '/config/packages/framework.yaml';
        if (!file_exists($frameworkYaml)) {
            return;
        }

        $content = (string) file_get_contents($frameworkYaml);
        $original = $content;

        // Both removed in Symfony 7.0.
        if (str_contains($buildOutput, 'storage_factory_id')) {
            $content = (string) preg_replace('/^\s*storage_factory_id:[^\n]*\n/m', '', $content);
        }

        if (str_contains($buildOutput, 'log_level')) {
            $content = (string) preg_replace('/^\s*log_level:[^\n]*\n/m', '', $content);
        }

        if ($content !== $original) {
            $this->logger->info('SymfonyStep: patched framework.yaml');
            file_put_contents($frameworkYaml, $content);
        }
    }

    /**
     * Symfony 8 dropped var-exporter's LazyGhost in favour of PHP 8.4 native lazy objects, so a
     * Doctrine config still forcing `enable_lazy_ghost_objects: true` dies at cache:clear with
     * "Symfony LazyGhost is not available …". Switching the flag to `enable_native_lazy_objects`
     * (doctrine-bundle 2.13+, doctrine/orm >= 3.4) fixes it.
     *
     * Reaching this error means var-exporter 8 installed and cache:clear ran, which requires
     * PHP 8.4 — the runtime native lazy objects need — so it is safe despite preceding php-upgrade.
     */
    private function applyDoctrineNativeLazyObjectsFix(
        StepContext $ctx,
        string $buildOutput,
        string $installedTarget,
    ): void {
        if ($this->majorOf($installedTarget) < 8) {
            return;
        }
        if (!str_contains($buildOutput, 'LazyGhost is not available')) {
            return;
        }

        $doctrineYaml = $ctx->workDir . '/config/packages/doctrine.yaml';
        if (!file_exists($doctrineYaml)) {
            return;
        }

        $content = (string) file_get_contents($doctrineYaml);
        // Indentation sits outside the match, so YAML nesting survives. Global, so a per-env
        // `when@…` override carrying the same flag is migrated too.
        $new = (string) preg_replace(
            '/enable_lazy_ghost_objects:(\s*)true/',
            'enable_native_lazy_objects:$1true',
            $content,
        );

        if ($new !== $content) {
            $this->logger->info(
                'SymfonyStep: switched doctrine.yaml enable_lazy_ghost_objects → enable_native_lazy_objects',
            );
            file_put_contents($doctrineYaml, $new);
        }
    }

    /** The integer major from a constraint label like `^8.0` / `~7.4` / `8.0`, else 0. */
    private function majorOf(string $label): int
    {
        return preg_match('/\d+/', $label, $m) === 1 ? (int) $m[0] : 0;
    }


    private function buildSuccessResult(StepContext $ctx, string $installedTarget): StepResult
    {
        $changedFiles = $this->shell->getChangedFiles($ctx->workDir);
        if ($changedFiles === []) {
            return StepResult::nothingToDo(
                "Symfony packages are already at ^{$installedTarget}. No changes.",
            );
        }

        $fileList = implode("\n", array_map(fn (string $f) => "  {$f}", $changedFiles));
        return StepResult::success(
            "Symfony upgrade complete.\nTarget: ^{$installedTarget}\nFiles changed:\n{$fileList}",
            $changedFiles,
        );
    }

    private function isPhpstanOnlyFailure(string $output): bool
    {
        if (!str_contains($output, 'error code 1')) {
            return false;
        }
        if (!str_contains($output, 'Script @phpstan') && !str_contains($output, 'Script phpstan')) {
            return false;
        }
        // An internal error ("Interface … not found while analysing file") means the code no
        // longer loads, and no baseline can absorb it — not something the phpstan steps can fix.
        if (str_contains($output, 'Internal error:')) {
            return false;
        }
        if (preg_match('/Script @(?!phpstan)\S+ .+ error code/i', $output)) {
            return false;
        }
        return true;
    }
}
