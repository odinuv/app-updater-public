<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Builds every named stage of a Dockerfile a step just changed. The dev keepalive only exercises
 * the `dev` stage, so a broken `app` stage — what the target's own CI builds
 */
final class DockerfileValidator
{
    private const int OUTPUT_TAIL = 4000;

    /** @return list<string> stage names in Dockerfile order, as written in `FROM … AS <name>` */
    public static function stageNames(string $dockerfile): array
    {
        // `FROM [--platform=…] <image> AS <name>`; `#` lines don't start with FROM, so they're skipped.
        $stage = '/^[ \t]*FROM[ \t]+(?:--\S+[ \t]+)*\S+[ \t]+AS[ \t]+([A-Za-z0-9._-]+)[ \t]*$/im';
        preg_match_all($stage, $dockerfile, $m);

        return array_values(array_unique($m[1]));
    }

    /** @return list<string> one `docker build` per named stage; a single build when none are named */
    public static function buildCommands(string $dockerfile): array
    {
        $stages = self::stageNames($dockerfile);
        if ($stages === []) {
            return ['docker build -f Dockerfile . 2>&1'];
        }

        return array_map(
            static fn (string $stage): string => sprintf('docker build --target %s -f Dockerfile . 2>&1', $stage),
            $stages,
        );
    }

    /** Null when every stage builds, else the failing stage's command and the tail of its output. */
    public static function validate(ShellRunner $shell, string $contextDir): ?string
    {
        $dockerfile = (string) file_get_contents($contextDir . '/Dockerfile');
        foreach (self::buildCommands($dockerfile) as $command) {
            $result = $shell->run($contextDir, $command);
            if (!$result->successful()) {
                $output = $result->output;
                if (strlen($output) > self::OUTPUT_TAIL) {
                    $output = '…' . substr($output, -self::OUTPUT_TAIL);
                }

                return sprintf("`%s` failed:\n%s", rtrim($command, ' 2>&1'), $output);
            }
        }

        return null;
    }
}
