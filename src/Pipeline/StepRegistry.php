<?php

declare(strict_types=1);

namespace App\Pipeline;

use App\Step\ApiBundleStep;
use App\Step\CodingStandardStep;
use App\Step\ComposerOutdatedStep;
use App\Step\ComposerReformatStep;
use App\Step\DatadogTracerStep;
use App\Step\DoctrineStep;
use App\Step\GitignoreSetupStep;
use App\Step\InfectionStep;
use App\Step\KeboolaPackagesStep;
use App\Step\MigrationsStep;
use App\Step\MonologStep;
use App\Step\PhpstanFixStep;
use App\Step\PhpstanRegressionFixStep;
use App\Step\PhpstanStep;
use App\Step\PhpUnitCheckStep;
use App\Step\PhpUnitNoticesFixStep;
use App\Step\PhpUnitRunStep;
use App\Step\PhpUnitStep;
use App\Step\PhpUpgradeStep;
use App\Step\RectorCleanupStep;
use App\Step\RectorFixStep;
use App\Step\ReduceConstraintsStep;
use App\Step\RoadrunnerStep;
use App\Step\RoadrunnerV3Step;
use App\Step\ServicingStep;
use App\Step\StandardsEnforceStep;
use App\Step\StepContext;
use App\Step\StepInterface;
use App\Step\SymfonyStep;
use App\Step\UpdateRemainingStep;

/**
 * Builds the ordered step registry. The array keys are the canonical step names used
 * by --from/--only, the summary table, checkpointing, and the parent-block gate.
 */
final readonly class StepRegistry
{
    /**
     * Parent modules whose `<parent>-*` check blocks are skipped when the parent
     * itself made no changes.
     *
     * @var list<string>
     */
    public const array CHECK_BLOCK_PARENTS = [
        'phpunit',
        'api-bundle',
        'monolog',
        'symfony',
        'doctrine',
        'keboola-packages',
        'php-upgrade',
        'roadrunner',
        'roadrunner-v3',
    ];

    /**
     * The parent whose check block a step belongs to, or null outside any block. A parent is
     * never its own parent's child — `roadrunner-v3` runs even when `roadrunner` had nothing to
     * do — and the longest prefix wins, so `roadrunner-v3-tests` belongs to `roadrunner-v3`.
     */
    public static function checkBlockParentOf(string $stepName): ?string
    {
        if (in_array($stepName, self::CHECK_BLOCK_PARENTS, true)) {
            return null;
        }
        $owner = null;
        foreach (self::CHECK_BLOCK_PARENTS as $parent) {
            if (str_starts_with($stepName, $parent . '-') && strlen($parent) > strlen($owner ?? '')) {
                $owner = $parent;
            }
        }
        return $owner;
    }

    public function __construct(
        private GitignoreSetupStep $gitignoreSetupStep,
        private ComposerReformatStep $composerReformatStep,
        private StandardsEnforceStep $standardsEnforceStep,
        private PhpUnitCheckStep $phpUnitCheckStep,
        private PhpUnitRunStep $phpUnitRunStep,
        private CodingStandardStep $codingStandardStep,
        private PhpstanStep $phpstanStep,
        private PhpstanFixStep $phpstanFixStep,
        private PhpstanRegressionFixStep $phpstanRegressionFixStep,
        private RectorFixStep $rectorFixStep,
        private MigrationsStep $migrationsStep,
        private PhpUnitStep $phpUnitStep,
        private PhpUnitNoticesFixStep $phpUnitNoticesFixStep,
        private ApiBundleStep $apiBundleStep,
        private MonologStep $monologStep,
        private SymfonyStep $symfonyStep,
        private DoctrineStep $doctrineStep,
        private KeboolaPackagesStep $keboolaPackagesStep,
        private PhpUpgradeStep $phpUpgradeStep,
        private RoadrunnerStep $roadrunnerStep,
        private RoadrunnerV3Step $roadrunnerV3Step,
        private ServicingStep $servicingStep,
        private DatadogTracerStep $datadogTracerStep,
        private InfectionStep $infectionStep,
        private UpdateRemainingStep $updateRemainingStep,
        private ReduceConstraintsStep $reduceConstraintsStep,
        private RectorCleanupStep $rectorCleanupStep,
        private ComposerOutdatedStep $composerOutdatedStep,
    ) {
    }

    /**
     * @return array<string, array{StepInterface, StepContext}>
     */
    public function build(StepContext $base): array
    {
        $testsCtx  = $base->withFixTarget('tests');
        $sourceCtx = $base->withFixTarget('source');

        // The trailing coding-standard pass catches long lines introduced by the phpstan LLM
        // fixes (variable extractions, long PHPDoc annotations) that phpcbf cannot auto-wrap.
        $checks = fn (string $p): array => [
            $p . '-coding-standard'        => [$this->codingStandardStep, $base],
            $p . '-phpstan-regen'          => [$this->phpstanStep, $base],
            $p . '-rector-fix'             => [$this->rectorFixStep, $base],
            $p . '-phpstan-tests-fix'      => [$this->phpstanFixStep, $testsCtx],
            $p . '-phpstan-source-fix'     => [$this->phpstanFixStep, $sourceCtx],
            $p . '-phpstan-coding-standard' => [$this->codingStandardStep, $base],
        ];

        $checksWithTests = fn (string $p): array => array_merge(
            $checks($p),
            [
                $p . '-phpstan-regression-fix' => [$this->phpstanRegressionFixStep, $base],
                $p . '-tests'                  => [$this->phpUnitRunStep, $base],
            ],
        );

        return [
            'gitignore-setup'      => [$this->gitignoreSetupStep, $base],
            // migrations touches the DB, not repo files, and the baseline build may need a
            // migrated DB — hence before tests-check. The file-mutating steps run after it so
            // the baseline validates the unmodified repo (a composer `phpstan` script
            // hardcoding `-c phpstan.neon` would otherwise trip over standards-enforce).
            'migrations'           => [$this->migrationsStep, $base],
            'tests-check'        => [$this->phpUnitCheckStep, $base],
            'composer-reformat'    => [$this->composerReformatStep, $base],
            'standards-enforce'    => [$this->standardsEnforceStep, $base],
            'coding-standard'    => [$this->codingStandardStep, $base],
            'phpstan-update'     => [$this->phpstanStep, $base],
            'rector-fix'         => [$this->rectorFixStep, $base],
            'phpstan-tests-fix'  => [$this->phpstanFixStep, $testsCtx],
            'phpstan-source-fix'        => [$this->phpstanFixStep, $sourceCtx],
            'phpstan-coding-standard'   => [$this->codingStandardStep, $base],
            'phpstan-regression-fix'    => [$this->phpstanRegressionFixStep, $base],

            'phpunit'            => [$this->phpUnitStep, $base],
            'phpunit-notices-fix'=> [$this->phpUnitNoticesFixStep, $base],
            ...$checksWithTests('phpunit'),

            'api-bundle'         => [$this->apiBundleStep, $base],
            ...$checksWithTests('api-bundle'),

            // Before symfony: a root `monolog/monolog ^2` caps symfony/monolog-bridge, and with it
            // the whole Symfony line, below 7.x.
            'monolog'            => [$this->monologStep, $base],
            ...$checksWithTests('monolog'),

            'symfony'            => [$this->symfonyStep, $base],
            ...$checks('symfony'),

            'doctrine'           => [$this->doctrineStep, $base],
            ...$checksWithTests('doctrine'),

            'keboola-packages'   => [$this->keboolaPackagesStep, $base],
            ...$checks('keboola-packages'),

            // Before php-upgrade: an old tracer may not build on the target PHP.
            'datadog-tracer'     => [$this->datadogTracerStep, $base],

            // Must precede php-upgrade: it rebuilds the dev container on the target PHP, so
            // php-upgrade's `composer update` doesn't fail on the platform mismatch.
            'php-upgrade-servicing' => [$this->servicingStep, $base],
            'php-upgrade'        => [$this->phpUpgradeStep, $base],
            ...$checksWithTests('php-upgrade'),

            'roadrunner'         => [$this->roadrunnerStep, $base],
            ...$checksWithTests('roadrunner'),

            // After php-upgrade, whose full update may already have downgraded RoadRunner under the
            // old runtime package, and after roadrunner, whose Apache migration installs that package.
            'roadrunner-v3'      => [$this->roadrunnerV3Step, $base],
            ...$checksWithTests('roadrunner-v3'),

            // Last, so infection resolves against the final PHPUnit/PHP.
            'infection'          => [$this->infectionStep, $base],
            'update-remaining'   => [$this->updateRemainingStep, $base],
            'reduce-constraints' => [$this->reduceConstraintsStep, $base],

            'rector-cleanup'     => [$this->rectorCleanupStep, $base],
            'final-tests'        => [$this->phpUnitRunStep, $base],
            'composer-outdated'  => [$this->composerOutdatedStep, $base],
        ];
    }
}
