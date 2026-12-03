<?php

declare(strict_types=1);

namespace App\Support;

/**
 * The PSR-4 prefixes a target maps `src/` and `tests/` to, and the rewrite of skeleton code into
 * them. keboola/symfony-skeleton names its classes `App\…` and `App\Tests\…`; an app rooted at
 * `Keboola\App\` that gets the skeleton's RoadRunner classes
 * verbatim fails `cache:clear`, because the file under `src/Roadrunner/` declares a class its
 * autoloader doesn't expect there.
 */
final readonly class AppNamespace
{
    public const string SKELETON_SRC = 'App\\';
    public const string SKELETON_TESTS = 'App\\Tests\\';

    public function __construct(
        public string $src = self::SKELETON_SRC,
        public string $tests = self::SKELETON_TESTS,
    ) {
    }

    /** The skeleton's prefixes where composer.json maps no `src/` or `tests/`. */
    public static function ofComposerJson(string $content): self
    {
        $data = json_decode($content, true);
        if (!is_array($data)) {
            return new self();
        }

        return new self(
            self::prefixFor($data['autoload'] ?? null, 'src') ?? self::SKELETON_SRC,
            self::prefixFor($data['autoload-dev'] ?? null, 'tests') ?? self::SKELETON_TESTS,
        );
    }

    /**
     * Skeleton class names, in plain and backslash-escaped (double-quoted YAML) spelling, moved to
     * this app's prefixes. A name merely ending in `App\` (`Keboola\App\…`) is left alone.
     */
    public function rewrite(string $content): string
    {
        if ($this->src === self::SKELETON_SRC && $this->tests === self::SKELETON_TESTS) {
            return $content;
        }

        return (string) preg_replace_callback(
            '/(?<![\w\\\\])App(\\\\{1,2})(Tests\1)?/',
            function (array $m): string {
                $prefix = ($m[2] ?? '') !== '' ? $this->tests : $this->src;
                return $m[1] === '\\' ? $prefix : str_replace('\\', '\\\\', $prefix);
            },
            $content,
        );
    }

    private static function prefixFor(mixed $autoload, string $dir): ?string
    {
        if (!is_array($autoload) || !is_array($autoload['psr-4'] ?? null)) {
            return null;
        }
        foreach ($autoload['psr-4'] as $prefix => $paths) {
            foreach ((array) $paths as $path) {
                if (is_string($prefix) && is_string($path) && trim($path, './') === $dir) {
                    return $prefix;
                }
            }
        }

        return null;
    }
}
