<?php

declare(strict_types=1);

namespace App\Step;

use App\Support\ComposerJson;
use App\Support\ShellRunner;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Rewrites composer.json through {@see ComposerJson} so its formatting already matches what
 * every later step produces. Committed on its own up front, this keeps the first real upgrade
 * commit free of whole-file reformatting noise — the coding-standard step's diff then shows the
 * one constraint line it changed, not the whole file re-indented.
 *
 * Whitespace doesn't affect composer's content hash, so the lock file needs no update.
 */
final class ComposerReformatStep extends AbstractStep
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

        $before = (string) file_get_contents($composerPath);

        ComposerJson::read($composerPath)->write();

        $after = (string) file_get_contents($composerPath);

        if ($before === $after) {
            return StepResult::nothingToDo('composer.json already normalised — nothing to reformat.');
        }

        return StepResult::success(
            "Normalised composer.json formatting.\nFiles changed:\n  composer.json",
            ['composer.json'],
        );
    }
}
