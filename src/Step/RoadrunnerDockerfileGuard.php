<?php

declare(strict_types=1);

namespace App\Step;

use App\Support\DockerfileValidator;

/**
 * Deterministic checks on an LLM-migrated RoadRunner Dockerfile, run before it is built: the parts
 * of the migration that must hold whatever the app's Dockerfile looks like. Messages are fed back
 * to the model verbatim, so they say what to fix.
 */
final class RoadrunnerDockerfileGuard
{
    private const string INSTRUCTION
        = '/^\s*(?:FROM|RUN|COPY|ADD|ENV|ARG|USER|WORKDIR|CMD|ENTRYPOINT|EXPOSE|LABEL|VOLUME|HEALTHCHECK|SHELL)\s/i';

    /** @return list<string> problems; empty when the migration is acceptable */
    public static function violations(string $original, string $migrated): array
    {
        $problems = [];
        $code     = self::withoutComments($migrated);

        // A patch pin (`php:8.4.27-apache`) is a security choice and must survive as `php:8.4.27-cli`.
        if (preg_match('/^\s*FROM\s+php:(\d+\.\d+(?:\.\d+)?)-apache\b/mi', $original, $m) === 1
            && preg_match('/^\s*FROM\s+php:' . preg_quote($m[1], '/') . '-cli\b/mi', $code) !== 1
        ) {
            $problems[] = sprintf('The base image must be `php:%s-cli` (keep the app\'s PHP version).', $m[1]);
        }
        if (preg_match('/\b(?:apache2?\b|a2(?:en|dis)(?:mod|site)\b)/i', $code) === 1) {
            $problems[] = 'Apache leftovers remain (apache, a2enmod, a2dismod, …); remove every Apache instruction.';
        }
        $rrStage = '/^\s*FROM\s+ghcr\.io\/roadrunner-server\/roadrunner:\S+\s+AS\s+roadrunner\s*$/mi';
        if (preg_match($rrStage, $code) !== 1) {
            $problems[] = 'Missing the `FROM ghcr.io/roadrunner-server/roadrunner:<version> AS roadrunner` stage.';
        }
        if (!str_contains($code, 'COPY --from=roadrunner /usr/bin/rr /usr/local/bin/rr')) {
            $problems[] = 'Missing `COPY --from=roadrunner /usr/bin/rr /usr/local/bin/rr`.';
        }
        // Exactly the base stage's command; the dev stage's `rr serve -c …` doesn't count.
        if (preg_match('/^\s*CMD\s+\[\s*"rr"\s*,\s*"serve"\s*\]/m', $code) !== 1) {
            $problems[] = 'Missing `CMD ["rr", "serve"]`.';
        }

        $missing = array_diff(DockerfileValidator::stageNames($original), DockerfileValidator::stageNames($migrated));
        if ($missing !== []) {
            $problems[] = sprintf('Stages were dropped or renamed: %s.', implode(', ', $missing));
        }

        // A `\` must lead into the instruction's next line, not a blank line or a new instruction.
        $lines = explode("\n", $migrated);
        foreach ($lines as $i => $line) {
            $next = $lines[$i + 1] ?? '';
            $ends = trim($next) === '' || preg_match(self::INSTRUCTION, $next) === 1;
            if (str_ends_with(rtrim($line), '\\') && $ends) {
                $problems[] = sprintf('Line %d ends with `\\` but the instruction does not continue.', $i + 1);
            }
        }

        return $problems;
    }

    private static function withoutComments(string $dockerfile): string
    {
        return (string) preg_replace('/^\s*#.*$/m', '', $dockerfile);
    }
}
