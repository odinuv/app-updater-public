<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Normalises how a RoadRunner Dockerfile installs PHP extensions to the Keboola standard
 * (the versions live in config/targets/php.yaml):
 *
 *     COPY --from=ghcr.io/mlocati/php-extension-installer:<pinned> /usr/bin/install-php-extensions /usr/local/bin/
 *     # base: in the apt layer
 *      && install-php-extensions @composer pcntl pdo_mysql sockets <repo-specific…>
 *     # dev
 *     RUN install-php-extensions xdebug
 *     # app
 *     RUN docker-php-ext-enable opcache
 *
 * The base stage's `docker-php-ext-install`, `pecl install` + `docker-php-ext-enable` and
 * getcomposer.org / `COPY --from=composer` installs are folded into that one apt-layer call,
 * keeping every repo-specific extension; xdebug moves to dev and opcache to app. Pure string
 * work, so the result is idempotent and the caller's image build is what validates it.
 *
 * A base stage this can't read safely — a `docker-php-ext-configure` (build flags the installer
 * would drop), a versioned or flagged `pecl install`, no apt layer, an `&&` inside quotes — keeps
 * its extension installs as they are; the installer pin and the dev/app stages are still applied.
 */
final class PhpExtensionsDockerfile
{
    private const string INSTALLER_IMAGE = 'ghcr.io/mlocati/php-extension-installer';

    private const string INSTALLER_PATTERN = '#^COPY\s+--from=ghcr\.io/mlocati/php-extension-installer(?::\S+)?'
        . '\s+/usr/bin/install-php-extensions\s+\S+\s*$#';

    private const string COMPOSER_COPY_PATTERN = '#^COPY\s+--from=composer(?::\S+)?\s+\S*/composer\s+\S+\s*$#';

    /**
     * @param list<string> $baseExtensions
     */
    public static function normalize(string $dockerfile, string $installerVersion, array $baseExtensions): string
    {
        $crlf = str_contains($dockerfile, "\r\n");
        $text = $crlf ? str_replace("\r\n", "\n", $dockerfile) : $dockerfile;

        $blocks = self::blocks($text);
        $stages = self::stages($blocks);
        $base = self::stageWhere($stages, static fn (array $s): bool => str_starts_with($s['image'], 'php:'));
        if ($base === null) {
            return $dockerfile;
        }

        $blocks = self::normalizeBaseExtensions($blocks, self::stages($blocks), $base, $baseExtensions);
        $blocks = self::pinInstaller($blocks, self::stages($blocks), $base, $installerVersion);
        $blocks = self::normalizeDev($blocks, self::stages($blocks));
        $blocks = self::normalizeApp($blocks, self::stages($blocks));

        $result = implode("\n", $blocks);
        return $crlf ? str_replace("\n", "\r\n", $result) : $result;
    }

    /**
     * The file split into instructions (continuation lines, and comment lines inside them, kept
     * with their instruction), with every blank or comment line outside one a block of its own.
     *
     * @return list<string>
     */
    private static function blocks(string $text): array
    {
        $lines = explode("\n", $text);
        $blocks = [];
        $count = count($lines);
        for ($i = 0; $i < $count; $i++) {
            $block = $lines[$i];
            $isInstruction = trim($block) !== '' && !str_starts_with(ltrim($block), '#');
            $continues = $isInstruction && str_ends_with(rtrim($block), '\\');
            while ($continues && $i + 1 < $count) {
                $next = $lines[++$i];
                $block .= "\n" . $next;
                $isComment = str_starts_with(ltrim($next), '#');
                $continues = $isComment || str_ends_with(rtrim($next), '\\');
            }
            $blocks[] = $block;
        }
        return $blocks;
    }

    /**
     * @param list<string> $blocks
     * @return list<array{image: string, name: string, from: int, to: int}> `to` is exclusive
     */
    private static function stages(array $blocks): array
    {
        $froms = [];
        foreach ($blocks as $i => $block) {
            if (preg_match('/^\s*FROM\s+(?:--\S+\s+)*(\S+)(?:\s+AS\s+(\S+))?/i', $block, $m) === 1) {
                $froms[] = ['at' => $i, 'image' => strtolower($m[1]), 'name' => strtolower($m[2] ?? '')];
            }
        }

        $stages = [];
        foreach ($froms as $k => $from) {
            $stages[] = [
                'image' => $from['image'],
                'name'  => $from['name'],
                'from'  => $from['at'],
                'to'    => isset($froms[$k + 1]) ? $froms[$k + 1]['at'] : count($blocks),
            ];
        }
        return $stages;
    }

    /**
     * @param list<array{image: string, name: string, from: int, to: int}> $stages
     * @param callable(array{image: string, name: string, from: int, to: int}): bool $match
     */
    private static function stageWhere(array $stages, callable $match): ?int
    {
        foreach ($stages as $i => $stage) {
            if ($match($stage)) {
                return $i;
            }
        }
        return null;
    }

    /**
     * @param list<array{image: string, name: string, from: int, to: int}> $stages
     */
    private static function stageNamed(array $stages, string $name): ?int
    {
        return self::stageWhere($stages, static fn (array $s): bool => $s['name'] === $name);
    }

    /**
     * Folds the base stage's extension installs into one `install-php-extensions` call at the end
     * of its apt layer (in place, when the layer already has one).
     *
     * @param list<string> $blocks
     * @param list<array{image: string, name: string, from: int, to: int}> $stages
     * @param list<string> $baseExtensions
     * @return list<string>
     */
    private static function normalizeBaseExtensions(
        array $blocks,
        array $stages,
        int $base,
        array $baseExtensions,
    ): array {
        $collected = [];
        $peclNames = [];
        /** @var array<int, list<string>|null> $edits null drops the block */
        $edits = [];
        $aptBlock = null;
        $aptSegments = [];
        $aptInstallerAt = null;

        for ($i = $stages[$base]['from'] + 1; $i < $stages[$base]['to']; $i++) {
            $block = $blocks[$i];
            if (preg_match(self::COMPOSER_COPY_PATTERN, $block) === 1) {
                $edits[$i] = null;
                continue;
            }
            $segments = self::runSegments($block);
            if ($segments === null) {
                $installsExtensions = preg_match('/docker-php-ext|pecl\s|install-php-extensions/', $block) === 1;
                if (preg_match('/^\s*RUN\s/i', $block) === 1 && $installsExtensions) {
                    return $blocks;
                }
                continue;
            }

            $kept = [];
            $changed = false;
            foreach ($segments as $segment) {
                $words = self::words($segment);
                $command = $words[0] ?? '';
                if ($command === 'docker-php-ext-configure') {
                    return $blocks;
                }
                if ($command === 'docker-php-ext-install' || $command === 'install-php-extensions') {
                    foreach (array_slice($words, 1) as $word) {
                        if (!str_starts_with($word, '-')) {
                            $collected[] = $word;
                        }
                    }
                    if ($command === 'install-php-extensions' && str_contains($block, 'apt-get install')) {
                        $aptInstallerAt = count($kept);
                    }
                    $changed = true;
                    continue;
                }
                if ($command === 'pecl' && ($words[1] ?? '') === 'install') {
                    foreach (array_slice($words, 2) as $word) {
                        if (preg_match('/^[a-z][a-z0-9_]*$/i', $word) !== 1) {
                            return $blocks;
                        }
                        $collected[] = $word;
                        $peclNames[] = $word;
                    }
                    $changed = true;
                    continue;
                }
                if ($command === 'docker-php-ext-enable') {
                    $enabled = array_slice($words, 1);
                    if (array_diff($enabled, [...$peclNames, 'opcache']) === []) {
                        $changed = true;
                        continue;
                    }
                }
                if (str_contains($segment, 'getcomposer.org/installer')) {
                    $changed = true;
                    continue;
                }
                $kept[] = $segment;
            }

            if (str_contains($block, 'apt-get install') && $aptBlock === null) {
                $aptBlock = $i;
                $aptSegments = $kept;
            } elseif ($changed) {
                $edits[$i] = $kept;
            }
        }

        if ($aptBlock === null) {
            return $blocks;
        }

        $extensions = [];
        foreach ([...$baseExtensions, ...$collected] as $extension) {
            if (!in_array($extension, ['opcache', 'xdebug', ...$extensions], true)) {
                $extensions[] = $extension;
            }
        }
        array_splice(
            $aptSegments,
            $aptInstallerAt ?? count($aptSegments),
            0,
            ['install-php-extensions ' . implode(' ', $extensions)],
        );
        $edits[$aptBlock] = $aptSegments;

        $result = $blocks;
        foreach ($edits as $i => $segments) {
            $result[$i] = $segments === null || $segments === [] ? null : self::joinRun($blocks[$i], $segments);
        }
        return self::dropRemoved($result);
    }

    /**
     * Replaces the installer COPY in place, or inserts it before the base stage's first WORKDIR or
     * RUN; any copy outside the base stage is dropped.
     *
     * @param list<string> $blocks
     * @param list<array{image: string, name: string, from: int, to: int}> $stages
     * @return list<string>
     */
    private static function pinInstaller(array $blocks, array $stages, int $base, string $version): array
    {
        $line = sprintf(
            'COPY --from=%s:%s /usr/bin/install-php-extensions /usr/local/bin/',
            self::INSTALLER_IMAGE,
            $version,
        );
        $placed = false;
        foreach ($blocks as $i => $block) {
            if (preg_match(self::INSTALLER_PATTERN, $block) !== 1) {
                continue;
            }
            $inBase = $i > $stages[$base]['from'] && $i < $stages[$base]['to'];
            if ($inBase && !$placed) {
                $blocks[$i] = $line;
                $placed = true;
            } else {
                $blocks[$i] = null;
            }
        }
        $blocks = self::dropRemoved($blocks);
        if ($placed) {
            return $blocks;
        }

        $stages = self::stages($blocks);
        for ($i = $stages[$base]['from'] + 1; $i < $stages[$base]['to']; $i++) {
            if (preg_match('/^\s*(?:WORKDIR|RUN)\s/i', $blocks[$i]) === 1) {
                $insert = trim($blocks[$i - 1]) === '' ? [$line, ''] : ['', $line, ''];
                array_splice($blocks, $i, 0, $insert);
                return $blocks;
            }
        }
        return $blocks;
    }

    /**
     * Turns the dev stage's `pecl install … && docker-php-ext-enable …` into
     * `install-php-extensions …`, and adds `RUN install-php-extensions xdebug` when the stage
     * installs no xdebug at all.
     *
     * @param list<string> $blocks
     * @param list<array{image: string, name: string, from: int, to: int}> $stages
     * @return list<string>
     */
    private static function normalizeDev(array $blocks, array $stages): array
    {
        $dev = self::stageNamed($stages, 'dev');
        if ($dev === null) {
            return $blocks;
        }

        $hasXdebug = false;
        for ($i = $stages[$dev]['from'] + 1; $i < $stages[$dev]['to']; $i++) {
            $segments = self::runSegments($blocks[$i]);
            if ($segments === null) {
                continue;
            }
            $pecl = [];
            $kept = [];
            $installAt = 0;
            foreach ($segments as $segment) {
                $words = self::words($segment);
                $command = $words[0] ?? '';
                if ($command === 'pecl' && ($words[1] ?? '') === 'install') {
                    $installAt = $pecl === [] ? count($kept) : $installAt;
                    foreach (array_slice($words, 2) as $word) {
                        if (!str_starts_with($word, '-')) {
                            $pecl[] = $word;
                        }
                    }
                    continue;
                }
                $enabled = $command === 'docker-php-ext-enable' ? array_slice($words, 1) : null;
                if ($enabled !== null && $pecl !== [] && array_diff($enabled, self::bareNames($pecl)) === []) {
                    continue;
                }
                if ($command === 'install-php-extensions' && in_array('xdebug', self::bareNames($words), true)) {
                    $hasXdebug = true;
                }
                $kept[] = $segment;
            }
            if ($pecl === []) {
                continue;
            }
            $hasXdebug = $hasXdebug || in_array('xdebug', self::bareNames($pecl), true);
            array_splice($kept, $installAt, 0, ['install-php-extensions ' . implode(' ', $pecl)]);
            array_splice($blocks, $i, 1, [self::joinRun($blocks[$i], $kept)]);
        }

        return $hasXdebug
            ? $blocks
            : self::insertAfterStageArgs($blocks, $stages[$dev]['from'], 'RUN install-php-extensions xdebug');
    }

    /**
     * Adds `RUN docker-php-ext-enable opcache` to the app stage when nothing there enables it.
     *
     * @param list<string> $blocks
     * @param list<array{image: string, name: string, from: int, to: int}> $stages
     * @return list<string>
     */
    private static function normalizeApp(array $blocks, array $stages): array
    {
        $app = self::stageNamed($stages, 'app');
        if ($app === null) {
            return $blocks;
        }
        for ($i = $stages[$app]['from'] + 1; $i < $stages[$app]['to']; $i++) {
            if (preg_match('/^\s*RUN\s.*\bdocker-php-ext-enable\b[^&]*\bopcache\b/is', $blocks[$i]) === 1) {
                return $blocks;
            }
        }
        return self::insertAfterStageArgs($blocks, $stages[$app]['from'], 'RUN docker-php-ext-enable opcache');
    }

    /**
     * @param list<string> $blocks
     * @return list<string>
     */
    private static function insertAfterStageArgs(array $blocks, int $from, string $instruction): array
    {
        $at = $from + 1;
        while (isset($blocks[$at]) && preg_match('/^\s*ARG\s/i', $blocks[$at]) === 1) {
            $at++;
        }
        $nextIsBlank = isset($blocks[$at]) && trim($blocks[$at]) === '';
        array_splice($blocks, $at, 0, $nextIsBlank ? ['', $instruction] : ['', $instruction, '']);
        return $blocks;
    }

    /**
     * The `&&`-separated commands of a RUN instruction, each keeping its own inner line breaks;
     * null for anything else, or for a RUN whose `&&` can't be split safely (inside quotes).
     *
     * @return list<string>|null
     */
    private static function runSegments(string $block): ?array
    {
        if (preg_match('/^RUN\s+(.*)$/s', $block, $m) !== 1 || preg_match('/["\'][^"\']*&&/', $m[1]) === 1) {
            return null;
        }
        $segments = [];
        foreach (explode('&&', $m[1]) as $piece) {
            $piece = rtrim(ltrim($piece));
            $piece = rtrim(str_ends_with($piece, '\\') ? substr($piece, 0, -1) : $piece);
            if ($piece !== '') {
                $segments[] = $piece;
            }
        }
        return $segments;
    }

    /**
     * The commands rejoined in the instruction's own style: ` \` + newline + its `&&` indent, or a
     * one-line `a && b` kept on one line.
     *
     * @param list<string> $segments
     */
    private static function joinRun(string $original, array $segments): string
    {
        $separator = match (true) {
            preg_match('/\\\\\n([ \t]*)&&/', $original, $m) === 1 => " \\\n{$m[1]}&& ",
            str_contains($original, '&&') => ' && ',
            default => " \\\n && ",
        };
        return 'RUN ' . implode($separator, $segments);
    }

    /** @return list<string> */
    private static function words(string $segment): array
    {
        return array_values(array_filter(
            preg_split('/[\s\\\\]+/', trim($segment)) ?: [],
            static fn (string $w): bool => $w !== '',
        ));
    }

    /**
     * `xdebug-3.4.0` → `xdebug`.
     *
     * @param list<string> $names
     * @return list<string>
     */
    private static function bareNames(array $names): array
    {
        return array_map(static fn (string $n): string => (string) preg_replace('/-\d.*$/', '', $n), $names);
    }

    /**
     * Drops removed (null) blocks, along with an extension comment right above one and the blank
     * line that would otherwise double up with the one before it.
     *
     * @param array<int, string|null> $blocks
     * @return list<string>
     */
    private static function dropRemoved(array $blocks): array
    {
        $out = [];
        $keys = array_keys($blocks);
        foreach ($keys as $k => $i) {
            $block = $blocks[$i];
            if ($block === null) {
                $last = $out === [] ? null : $out[count($out) - 1];
                if ($last !== null && preg_match('/^\s*#.*(?:extension|composer)/i', $last) === 1) {
                    array_pop($out);
                }
                continue;
            }
            $previousRemoved = $k > 0 && $blocks[$keys[$k - 1]] === null;
            $last = $out === [] ? null : $out[count($out) - 1];
            if ($previousRemoved && trim($block) === '' && $last !== null && trim($last) === '') {
                continue;
            }
            $out[] = $block;
        }
        return $out;
    }
}
