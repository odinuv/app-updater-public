<?php

declare(strict_types=1);

namespace App\Command;

use App\Feedback\FeedbackBundle;
use App\Feedback\GeneralityGuard;
use App\Feedback\GuardReport;
use App\Feedback\SafeGit;
use App\Feedback\SessionResult;
use RuntimeException;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Runs the generality guard over the feedback session's working tree and `out.json`, printing
 * only the guard JSON (public repo). `--workdir` must be the git root.
 */
#[AsCommand(
    name: 'app:feedback-check',
    description: 'Reject feedback-session changes that name a target or touch protected paths',
)]
final class FeedbackCheckCommand extends Command
{
    public function __construct(
        #[Autowire('%kernel.project_dir%')] private readonly string $projectDir,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('bundle', null, InputOption::VALUE_REQUIRED, 'Feedback bundle directory')
            ->addOption(
                'result',
                null,
                InputOption::VALUE_REQUIRED,
                'Session result JSON',
                $this->projectDir . '/var/feedback/out.json',
            )
            ->addOption('base', null, InputOption::VALUE_REQUIRED, 'Commit the session started from (diff base)')
            ->addOption('workdir', null, InputOption::VALUE_REQUIRED, 'Git root to inspect', $this->projectDir);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $err = $output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output;

        $bundleDir = $this->stringOption($input, 'bundle');
        $resultPath = $this->stringOption($input, 'result');
        $workDir = $this->stringOption($input, 'workdir');
        if ($bundleDir === '' || $resultPath === '' || $workDir === '') {
            $err->writeln('--bundle, --result and --workdir are required.');
            return Command::FAILURE;
        }

        try {
            $bundle = FeedbackBundle::read($bundleDir);
        } catch (RuntimeException $e) {
            $err->writeln($e->getMessage());
            return Command::FAILURE;
        }

        $base = $this->stringOption($input, 'base');
        $extra = [];
        if ($base !== '') {
            $head = $this->git($workDir, ['rev-parse', 'HEAD']);
            if ($head === null) {
                $err->writeln('Could not read the working-tree changes with git.');
                return Command::FAILURE;
            }
            if (trim($head) !== $base) {
                $extra[] = 'HEAD moved during session';
            }
        }

        $tracked = $this->git($workDir, [
            'diff', $base !== '' ? $base : 'HEAD', '--text', '--no-textconv', '--no-ext-diff', '--no-color',
            '--src-prefix=a/', '--dst-prefix=b/', '--ignore-submodules=none', '--submodule=short',
        ]);
        // Only the index sees a gitlink staged via `update-index --cacheinfo`.
        $staged = $this->git($workDir, ['diff', '--cached', '--raw', $base !== '' ? $base : 'HEAD']);
        if ($staged !== null) {
            foreach (explode("\n", $staged) as $entry) {
                if (preg_match('/^:(\d+) (\d+) \S+ \S+ \S+\t(.+)$/', $entry, $m) === 1
                    && ($m[1] === '160000' || $m[2] === '160000')
                ) {
                    $extra[] = 'submodule not allowed: ' . $m[3];
                }
            }
        }
        $others = $this->git($workDir, ['ls-files', '--others', '--exclude-standard']);
        if ($tracked === null || $others === null || $staged === null) {
            $err->writeln('Could not read the working-tree changes with git.');
            return Command::FAILURE;
        }

        $newFiles = array_values(array_filter(
            array_map(static fn (string $p): string => rtrim($p, "\r"), explode("\n", $others)),
            static fn (string $p): bool => $p !== '' && !str_starts_with($p, 'var/'),
        ));
        foreach ($newFiles as $path) {
            if (is_link(rtrim($workDir, '/\\') . '/' . $path)) {
                $extra[] = 'symlink not allowed: ' . $path;
            }
        }

        $diff = $tracked . "\n" . self::untrackedDiff($workDir, $newFiles, $extra);
        $checked = GeneralityGuard::check(
            $diff,
            $newFiles,
            $bundle->forbiddenTerms(),
            SessionResult::load($resultPath),
            $bundle->verbatimSources(),
        );
        $report = new GuardReport(
            array_values(array_unique([...$extra, ...$checked->violations])),
            $checked->touchesStepLogic,
            $checked->touchesCiConfig,
        );

        $json = json_encode(
            [
                'ok' => $report->ok(),
                'violations' => $report->violations,
                'touchesStepLogic' => $report->touchesStepLogic,
                'touchesCiConfig' => $report->touchesCiConfig,
            ],
            JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
        );

        $guardDir = dirname($resultPath);
        if (!is_dir($guardDir) && !mkdir($guardDir, 0o777, true) && !is_dir($guardDir)
            || file_put_contents($guardDir . '/guard.json', $json . '
') === false
        ) {
            $err->writeln('Warning: could not write guard.json.');
        }
        $output->writeln($json);

        return $report->ok() ? Command::SUCCESS : Command::FAILURE;
    }

    /**
     * Binary or non-UTF-8 files are rejected: the line scan cannot judge them.
     *
     * @param list<string> $paths relative to $workDir
     * @param list<string> $violations
     */
    private static function untrackedDiff(string $workDir, array $paths, array &$violations): string
    {
        $out = '';
        foreach ($paths as $path) {
            $out .= sprintf("diff --git a/%1\$s b/%1\$s\nnew file mode 100644\n--- /dev/null\n+++ b/%1\$s\n", $path);
            $full = rtrim($workDir, '/\\') . '/' . $path;
            $content = is_file($full) ? file_get_contents($full) : false;
            if (!is_string($content) || $content === '') {
                continue;
            }
            if (str_contains($content, "\0") || !mb_check_encoding($content, 'UTF-8')) {
                $violations[] = 'binary file not allowed: ' . $path;
                continue;
            }
            $lines = explode("\n", $content);
            if (end($lines) === '') {
                array_pop($lines);
            }
            $out .= sprintf("@@ -0,0 +1,%d @@\n", count($lines));
            foreach ($lines as $line) {
                $out .= '+' . rtrim($line, "\r") . "\n";
            }
        }

        return $out;
    }

    /**
     * @param list<string> $args
     * @return string|null stdout, or null when git fails
     */
    private function git(string $workDir, array $args): ?string
    {
        return SafeGit::run($workDir, $args);
    }

    private function stringOption(InputInterface $input, string $name): string
    {
        $value = $input->getOption($name);
        return is_scalar($value) ? (string) $value : '';
    }
}
