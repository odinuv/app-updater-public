<?php

declare(strict_types=1);

namespace App\Support;

use RuntimeException;
use Symfony\Component\Yaml\Yaml;

/**
 * Reads `config/targets/php.yaml` — the source of truth for the package constraints and
 * composer scripts the pipeline writes into target repos. Kept here rather than in the skeleton
 * checkout so version edits live beside the code using them; the skeleton still supplies the
 * files that genuinely need merging (Dockerfile, phpstan.neon.dist rules, phpunit.xml.dist).
 */
final class TargetVersions
{
    /**
     * @var array{
     *     coding_standard: array{
     *         package: string,
     *         constraint: string,
     *         scripts: array<string, string>,
     *     },
     *     phpstan: array{
     *         packages: array<string, string>,
     *         always_required: list<string>,
     *         scripts: array<string, string>,
     *     },
     *     symfony: array{flex: string},
     *     php_extensions: array{installer_version: string, base: list<string>},
     *     roadrunner_v3: array{packages: array<string, string>},
     * }
     */
    private readonly array $data;

    public function __construct(string $projectDir)
    {
        $path = $projectDir . '/config/targets/php.yaml';
        if (!file_exists($path)) {
            throw new RuntimeException(sprintf(
                'TargetVersions: %s not found. The pipeline cannot resolve target package constraints.',
                $path,
            ));
        }

        $parsed = Yaml::parseFile($path);
        if (!is_array($parsed)) {
            throw new RuntimeException(sprintf('TargetVersions: %s did not decode to an array.', $path));
        }

        $this->assertShape($parsed, $path);
        /** @var array{
         *   coding_standard: array{package: string, constraint: string, scripts: array<string, string>},
         *   phpstan: array{
         *     packages: array<string, string>,
         *     always_required: list<string>,
         *     scripts: array<string, string>,
         *   },
         *   symfony: array{flex: string},
         *   php_extensions: array{installer_version: string, base: list<string>},
         *   roadrunner_v3: array{packages: array<string, string>},
         * } $parsed */
        $this->data = $parsed;
    }

    public function codingStandardPackage(): string
    {
        return $this->data['coding_standard']['package'];
    }

    public function codingStandardConstraint(): string
    {
        return $this->data['coding_standard']['constraint'];
    }

    /** @return array<string, string> */
    public function codingStandardScripts(): array
    {
        return $this->data['coding_standard']['scripts'];
    }

    /** @return array<string, string> */
    public function phpstanPackages(): array
    {
        return $this->data['phpstan']['packages'];
    }

    /** @return list<string> */
    public function phpstanAlwaysRequired(): array
    {
        return $this->data['phpstan']['always_required'];
    }

    public function phpstanScript(): string
    {
        return $this->data['phpstan']['scripts']['phpstan'];
    }

    /** For repos without per-env configs: no `-c` flag, phpstan auto-discovers the .dist. */
    public function phpstanScriptNoEnv(): string
    {
        return $this->data['phpstan']['scripts']['phpstan_no_env'];
    }

    /** The symfony/flex constraint SymfonyStep writes when a 1.x Flex would hold Symfony on 6.4. */
    public function symfonyFlexConstraint(): string
    {
        return $this->data['symfony']['flex'];
    }

    /** The mlocati/php-extension-installer image tag every RoadRunner Dockerfile pins. */
    public function phpExtensionInstallerVersion(): string
    {
        return $this->data['php_extensions']['installer_version'];
    }

    /** @return list<string> extensions every RoadRunner base stage installs, before repo-specific ones */
    public function phpBaseExtensions(): array
    {
        return $this->data['php_extensions']['base'];
    }

    /** @return array<string, string> */
    public function roadrunnerV3Packages(): array
    {
        return $this->data['roadrunner_v3']['packages'];
    }

    /** @param array<mixed> $parsed */
    private function assertShape(array $parsed, string $path): void
    {
        foreach ([
            ['coding_standard', 'package'],
            ['coding_standard', 'constraint'],
            ['coding_standard', 'scripts', 'phpcs'],
            ['coding_standard', 'scripts', 'phpcbf'],
            ['phpstan', 'packages'],
            ['phpstan', 'always_required'],
            ['phpstan', 'scripts', 'phpstan'],
            ['phpstan', 'scripts', 'phpstan_no_env'],
            ['symfony', 'flex'],
            ['php_extensions', 'installer_version'],
            ['php_extensions', 'base'],
            ['roadrunner_v3', 'packages'],
        ] as $keyPath) {
            $cursor = $parsed;
            foreach ($keyPath as $segment) {
                if (!is_array($cursor) || !array_key_exists($segment, $cursor)) {
                    throw new RuntimeException(sprintf(
                        'TargetVersions: %s is missing required key "%s".',
                        $path,
                        implode('.', $keyPath),
                    ));
                }
                $cursor = $cursor[$segment];
            }
        }
    }
}
