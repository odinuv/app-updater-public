<?php

declare(strict_types=1);

namespace App\Support;

use LogicException;
use RuntimeException;

final class ComposerJson
{
    /** @var array<string, mixed> */
    private array $data;

    private function __construct(private readonly string $path, string $content)
    {
        $data = json_decode($content, true);
        if (!is_array($data)) {
            throw new RuntimeException(sprintf('Failed to parse composer.json at %s', $path));
        }
        /** @var array<string, mixed> $data */
        $this->data = $data;
    }

    public static function read(string $path): self
    {
        if (!file_exists($path)) {
            throw new RuntimeException(sprintf('composer.json not found at %s', $path));
        }
        return new self($path, (string) file_get_contents($path));
    }

    private const string IN_MEMORY_PATH = '(in-memory)';

    /**
     * Parses composer.json content with no file behind it — `git show <ref>:composer.json`
     * output. Read-only: write() throws.
     */
    public static function fromString(string $content): self
    {
        return new self(self::IN_MEMORY_PATH, $content);
    }

    public function write(): void
    {
        if ($this->path === self::IN_MEMORY_PATH) {
            throw new LogicException('Cannot write a ComposerJson instance created via fromString().');
        }
        $json = json_encode($this->data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        file_put_contents($this->path, $json . "\n");
    }


    /** Flex's `extra.symfony.require`, which caps every symfony/* package to one line. */
    public function getSymfonyRequire(): ?string
    {
        $extra = $this->data['extra'] ?? null;
        $symfony = is_array($extra) ? ($extra['symfony'] ?? null) : null;
        $require = is_array($symfony) ? ($symfony['require'] ?? null) : null;
        return is_string($require) ? $require : null;
    }

    /** Sets `extra.symfony.require`, or removes it (and an emptied `extra.symfony`) on null. */
    public function setSymfonyRequire(?string $constraint): void
    {
        $extra = is_array($this->data['extra'] ?? null) ? $this->data['extra'] : [];
        $symfony = is_array($extra['symfony'] ?? null) ? $extra['symfony'] : [];
        if ($constraint === null) {
            unset($symfony['require']);
        } else {
            $symfony['require'] = $constraint;
        }
        if ($symfony === []) {
            unset($extra['symfony']);
        } else {
            $extra['symfony'] = $symfony;
        }
        if ($extra === []) {
            unset($this->data['extra']);
        } else {
            $this->data['extra'] = $extra;
        }
    }

    /** @return array<string, mixed> */
    public function getRequireDev(): array
    {
        $value = $this->data['require-dev'] ?? [];
        /** @var array<string, mixed> $arr */
        $arr = is_array($value) ? $value : [];
        return $arr;
    }

    /** @return array<string, mixed> */
    public function getRequire(): array
    {
        $value = $this->data['require'] ?? [];
        /** @var array<string, mixed> $arr */
        $arr = is_array($value) ? $value : [];
        return $arr;
    }

    /** @return list<string> */
    public function getAllDependencyKeys(): array
    {
        /** @var list<string> $keys */
        $keys = array_keys(array_merge($this->getRequire(), $this->getRequireDev()));
        return $keys;
    }

    public function hasRequireDevPackage(string $package): bool
    {
        return isset($this->getRequireDev()[$package]);
    }

    public function getRequireDevPackage(string $package): ?string
    {
        $value = $this->getRequireDev()[$package] ?? null;
        return is_string($value) ? $value : null;
    }

    /**
     * @param bool $enforce false skips ConstraintPolicy, for step code doing its own check
     *        against something other than the file's current value — e.g. a trial loop whose
     *        own earlier, higher write would otherwise make every lower candidate a downgrade.
     */
    public function setRequireDevPackage(string $package, string $version, bool $enforce = true): void
    {
        if ($enforce) {
            ConstraintPolicy::enforce($this->getRequireDevPackage($package), $version);
        }

        if (!is_array($this->data['require-dev'] ?? null)) {
            $this->data['require-dev'] = [];
        }
        /** @var array<string, mixed> $requireDev */
        $requireDev = $this->data['require-dev'];
        $requireDev[$package] = $version;
        $this->data['require-dev'] = $requireDev;
    }

    public function getRequirePackage(string $package): ?string
    {
        $value = $this->getRequire()[$package] ?? null;
        return is_string($value) ? $value : null;
    }

    public function setRequirePackage(string $package, string $version): void
    {
        ConstraintPolicy::enforce($this->getRequirePackage($package), $version);

        if (!is_array($this->data['require'] ?? null)) {
            $this->data['require'] = [];
        }
        /** @var array<string, mixed> $require */
        $require = $this->data['require'];
        $require[$package] = $version;
        $this->data['require'] = $require;
    }

    /**
     * Sorts `require` the way `composer require` does under `config.sort-packages`: platform
     * packages first (php, then ext-*, then lib-*), the rest by name. Without the setting the
     * order is the repo's own and stays.
     */
    public function sortRequireIfConfigured(): void
    {
        $config = $this->data['config'] ?? null;
        if (!is_array($config) || ($config['sort-packages'] ?? false) !== true
            || !is_array($this->data['require'] ?? null)
        ) {
            return;
        }
        /** @var array<string, mixed> $require */
        $require = $this->data['require'];
        $prefix = static fn (string $name): string => (string) preg_replace(
            ['/^php(?:-[\w-]+)?$/', '/^ext-/', '/^lib-/', '/^(?!\d-)(?!.*\/)/', '/^(?!\d-)/'],
            ['0-$0', '2-$0', '3-$0', '4-$0', '5-$0'],
            $name,
        );
        uksort($require, static fn (string $a, string $b): int => strnatcmp($prefix($a), $prefix($b)));
        $this->data['require'] = $require;
    }

    public function removeRequirePackage(string $package): void
    {
        if (!is_array($this->data['require'] ?? null)) {
            return;
        }
        /** @var array<string, mixed> $require */
        $require = $this->data['require'];
        unset($require[$package]);
        $this->data['require'] = $require;
    }

    public function removeRequireDevPackage(string $package): void
    {
        if (!is_array($this->data['require-dev'] ?? null)) {
            return;
        }
        /** @var array<string, mixed> $requireDev */
        $requireDev = $this->data['require-dev'];
        unset($requireDev[$package]);
        $this->data['require-dev'] = $requireDev;
    }


    public function getScript(string $name): mixed
    {
        $scripts = $this->data['scripts'] ?? [];
        return is_array($scripts) ? ($scripts[$name] ?? null) : null;
    }

    /** @return array<string, mixed> */
    public function getAllScripts(): array
    {
        $scripts = $this->data['scripts'] ?? [];
        /** @var array<string, mixed> $arr */
        $arr = is_array($scripts) ? $scripts : [];
        return $arr;
    }

    public function setScript(string $name, mixed $value): void
    {
        $scripts = $this->data['scripts'] ?? [];
        if (!is_array($scripts)) {
            $scripts = [];
        }

        // A new key goes first, keeping the existing order intact.
        if (!array_key_exists($name, $scripts)) {
            $scripts = array_merge([$name => $value], $scripts);
        } else {
            $scripts[$name] = $value;
        }

        $this->data['scripts'] = $scripts;
    }


    public function getAllowPlugin(string $plugin): ?bool
    {
        $config = $this->data['config'] ?? [];
        if (!is_array($config)) {
            return null;
        }
        $allowPlugins = $config['allow-plugins'] ?? [];
        if (!is_array($allowPlugins)) {
            return null;
        }
        $value = $allowPlugins[$plugin] ?? null;
        return is_bool($value) ? $value : null;
    }

    public function setAllowPlugin(string $plugin, bool $value): void
    {
        if (!is_array($this->data['config'] ?? null)) {
            $this->data['config'] = [];
        }
        /** @var array<string, mixed> $config */
        $config = $this->data['config'];
        if (!is_array($config['allow-plugins'] ?? null)) {
            $this->data['config']['allow-plugins'] = [];
        }
        /** @var array<string, mixed> $config */
        $config = $this->data['config'];
        /** @var array<string, mixed> $allowPlugins */
        $allowPlugins = $config['allow-plugins'];
        $allowPlugins[$plugin] = $value;
        $config['allow-plugins'] = $allowPlugins;
        $this->data['config'] = $config;
    }


    public function getType(): string
    {
        $value = $this->data['type'] ?? '';
        return is_string($value) ? $value : '';
    }
}
