<?php

declare(strict_types=1);

namespace App\Step;

use App\Support\ComposerJson;
use App\Support\ShellRunner;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Trims constraints spanning three or more majors to their last two — the library convention of
 * the latest installable major plus the one before it: `^5.2|^6.2|^7.0` → `^6.2|^7.0`.
 *
 * The family steps bump the installed version but never narrow the declared range, so stale
 * lower majors accumulate. This final hygiene pass only ever drops the lowest alternatives, so
 * it can only raise the floor, and keeps the survivors in their original order. It runs on the
 * target PHP, after `update-remaining`, so the following `composer update` resolves the narrowed
 * set. Constraints with fewer than three majors or any unparseable alternative are left alone.
 */
final class ReduceConstraintsStep extends AbstractStep
{
    public function __construct(
        ShellRunner $shell,
        #[Autowire(service: 'monolog.logger.agent')] LoggerInterface $logger,
    ) {
        parent::__construct($shell, $logger);
    }

    public function run(StepContext $ctx): StepResult
    {
        $composerPath = $ctx->workDir . '/composer.json';
        if (!file_exists($composerPath)) {
            return StepResult::prerequisiteFailed('composer.json not found in WORK_DIR.');
        }

        $snapshot = (string) file_get_contents($composerPath);
        $composer = ComposerJson::read($composerPath);
        $changed = false;

        $sections = ['require' => $composer->getRequire(), 'require-dev' => $composer->getRequireDev()];
        foreach ($sections as $section => $pkgs) {
            foreach ($pkgs as $pkg => $constraint) {
                if (!is_string($constraint)) {
                    continue;
                }
                $reduced = $this->reduceToLastTwoMajors($constraint);
                if ($reduced === $constraint) {
                    continue;
                }

                // Narrowing only raises the floor, so this is monotonic by construction.
                if ($section === 'require') {
                    $composer->setRequirePackage((string) $pkg, $reduced);
                } else {
                    $composer->setRequireDevPackage((string) $pkg, $reduced, enforce: false);
                }
                $changed = true;
                $this->logger->info('ReduceConstraintsStep: reduced constraint', [
                    'package' => $pkg,
                    'from'    => $constraint,
                    'to'      => $reduced,
                ]);
            }
        }

        if (!$changed) {
            return StepResult::nothingToDo('No constraint spans more than two majors — nothing to reduce.');
        }

        $composer->write();

        // Re-resolve so lock and vendor match. If no kept major is installable, restore and
        // skip — non-fatal, a later run retries.
        $update = $this->runComposerCommand($ctx, 'update --no-interaction 2>&1');
        if (!$update->successful()) {
            file_put_contents($composerPath, $snapshot);
            $this->runComposerCommand($ctx, 'update --no-interaction 2>&1');
            $this->logger->warning('ReduceConstraintsStep: reduced constraints did not resolve — reverted', [
                'output' => $update->output,
            ]);
            return StepResult::nothingToDo('Reduced constraints did not resolve; left them unchanged.');
        }

        return StepResult::success(
            'Reduced multi-major constraints to their last two majors.',
            $this->shell->getChangedFiles($ctx->workDir),
        );
    }

    /** The two highest majors of a `|`-compound constraint, in their original order. */
    public function reduceToLastTwoMajors(string $constraint): string
    {
        if (!str_contains($constraint, '|')) {
            return $constraint;
        }

        $alternatives = array_map('trim', explode('|', $constraint));

        $majors = [];
        foreach ($alternatives as $alt) {
            if (preg_match('/\d+/', $alt, $m) !== 1) {
                return $constraint; // an unparseable alternative — don't risk reducing
            }
            $majors[] = (int) $m[0];
        }

        $distinct = array_values(array_unique($majors));
        if (count($distinct) <= 2) {
            return $constraint;
        }

        rsort($distinct);
        $keep = array_slice($distinct, 0, 2);

        $kept = [];
        foreach ($alternatives as $i => $alt) {
            if (in_array($majors[$i], $keep, true)) {
                $kept[] = $alt;
            }
        }

        return implode('|', $kept);
    }
}
