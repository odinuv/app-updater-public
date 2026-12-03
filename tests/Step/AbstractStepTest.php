<?php

declare(strict_types=1);

namespace App\Tests\Step;

use App\Step\AbstractStep;
use App\Step\PhpUnitRunStep;
use App\Step\StepContext;
use App\Step\StepResult;
use App\Support\ShellRunner;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use ReflectionClass;
use ReflectionMethod;

final class AbstractStepTest extends TestCase
{
    private string $tmpDir = '';

    protected function tearDown(): void
    {
        if ($this->tmpDir !== '' && is_dir($this->tmpDir)) {
            foreach ((array) glob($this->tmpDir . '/*') as $f) {
                if (is_string($f)) {
                    @unlink($f);
                }
            }
            @rmdir($this->tmpDir);
        }
        parent::tearDown();
    }

    private function relativize(string $path, string $workDir, string $subdirPrefix): string
    {
        $method = new ReflectionMethod(AbstractStep::class, 'relativizeReportedPath');
        $result = $method->invoke(null, $path, $workDir, $subdirPrefix);
        return is_string($result) ? $result : '';
    }

    public function testRelativizeContainerPathWhenWorkDirIsRepoRoot(): void
    {
        self::assertSame(
            'src/A.php',
            $this->relativize('/code/src/A.php', 'D:/x/app', ''),
        );
    }

    public function testRelativizeAlreadyRelativePath(): void
    {
        self::assertSame(
            'src/A.php',
            $this->relativize('src/A.php', 'D:/x/upgrade/libs/foo', 'libs/foo/'),
        );
    }

    private function syncBaselineInclude(string $baselineContentOrNull, string $distNeon): string
    {
        $this->tmpDir = sys_get_temp_dir() . '/abs-' . bin2hex(random_bytes(6));
        mkdir($this->tmpDir, 0777, true);
        file_put_contents($this->tmpDir . '/phpstan.neon.dist', $distNeon);
        $baselinePath = $this->tmpDir . '/phpstan-baseline.neon';
        if ($baselineContentOrNull !== '') {
            file_put_contents($baselinePath, $baselineContentOrNull);
        }

        $instance = (new ReflectionClass(PhpUnitRunStep::class))->newInstanceWithoutConstructor();
        $method = new ReflectionMethod(AbstractStep::class, 'syncBaselineInclude');
        $ctx = new StepContext(
            workDir: $this->tmpDir,
            composerCommand: 'composer',
            buildCommand: 'composer ci',
            phpVersion: '8.4',
            isLibrary: true,
        );
        $method->invoke($instance, $ctx, $this->tmpDir . '/phpstan.neon.dist');

        return (string) file_get_contents($this->tmpDir . '/phpstan.neon.dist');
    }

    public function testSyncBaselineIncludeAddsIncludeWhenMeaningfulBaselineExists(): void
    {
        $baseline = "parameters:\n    ignoreErrors:\n        -\n"
            . "            message: '#x#'\n            path: src/A.php\n";
        $dist = "includes:\n    - vendor/phpstan/phpstan-phpunit/extension.neon\n";

        $out = $this->syncBaselineInclude($baseline, $dist);

        self::assertStringContainsString('phpstan-baseline.neon', $out);
    }

    public function testSyncBaselineIncludeRemovesIncludeWhenNoBaselineFile(): void
    {
        // The dangling-include bug: config references a baseline that was never written
        // (phpstan refuses --generate-baseline with zero errors). The include must be dropped.
        $dist = "includes:\n    - vendor/phpstan/phpstan-phpunit/extension.neon\n    - phpstan-baseline.neon\n";

        $out = $this->syncBaselineInclude('', $dist);

        self::assertStringNotContainsString('phpstan-baseline.neon', $out);
        self::assertStringContainsString('phpstan-phpunit/extension.neon', $out);
    }

    public function testSyncBaselineIncludeRemovesIncludeAndFileWhenBaselineEmpty(): void
    {
        $dist = "includes:\n    - phpstan-baseline.neon\n";

        $out = $this->syncBaselineInclude("parameters:\n    ignoreErrors: []\n", $dist);

        self::assertStringNotContainsString('phpstan-baseline.neon', $out);
        self::assertFileDoesNotExist($this->tmpDir . '/phpstan-baseline.neon');
    }

    private function findPhpunitScriptName(string $composerJson, string $buildCommand = 'composer ci'): ?string
    {
        $this->tmpDir = sys_get_temp_dir() . '/abs-' . bin2hex(random_bytes(6));
        mkdir($this->tmpDir, 0777, true);
        file_put_contents($this->tmpDir . '/composer.json', $composerJson);

        $instance = (new ReflectionClass(PhpUnitRunStep::class))->newInstanceWithoutConstructor();
        $method = new ReflectionMethod(AbstractStep::class, 'findPhpunitScriptName');
        $ctx = new StepContext(
            workDir: $this->tmpDir,
            composerCommand: 'composer',
            buildCommand: $buildCommand,
            phpVersion: '8.4',
            isLibrary: true,
        );
        $result = $method->invoke($instance, $ctx);
        return is_string($result) ? $result : null;
    }

    public function testFindsPhpunitNestedInBuildViaCi(): void
    {
        // ci -> [@build], build -> [..., @phpunit]: the script name must be resolved
        // through the @-reference chain, not just the top-level ci entries.
        $json = (string) json_encode([
            'scripts' => [
                'phpunit' => 'phpunit',
                'phpstan' => 'phpstan analyse',
                'build'   => ['@composer validate', '@phpcs', '@phpstan', '@phpunit'],
                'ci'      => ['@build'],
            ],
        ]);
        self::assertSame('phpunit', $this->findPhpunitScriptName($json));
    }

    public function testFindsPhpunitDirectlyInCi(): void
    {
        $json = (string) json_encode([
            'scripts' => [
                'phpunit' => 'phpunit',
                'ci'      => ['@phpcs', '@phpunit'],
            ],
        ]);
        self::assertSame('phpunit', $this->findPhpunitScriptName($json));
    }

    public function testReturnsNullWhenNoPhpunitInChain(): void
    {
        $json = (string) json_encode([
            'scripts' => [
                'phpstan' => 'phpstan analyse',
                'build'   => ['@composer validate', '@phpcs', '@phpstan'],
                'ci'      => ['@build'],
            ],
        ]);
        self::assertNull($this->findPhpunitScriptName($json));
    }

    public function testFindsPhpunitWhenBuildCommandIsBareComposeService(): void
    {
        // BUILD_COMMAND is "docker compose run --rm ci" — the `ci` compose service's
        // entrypoint is `composer ci`, so there's no literal `composer <script>` token to parse.
        // The CI script name must be recovered from the trailing token (`ci`), which names a
        // real composer script resolving to @phpunit.
        $json = (string) json_encode([
            'scripts' => [
                'phpunit' => 'phpunit',
                'phpstan' => 'phpstan analyse',
                'ci'      => ['@composer validate', '@phpcs', '@phpstan', '@phpunit'],
            ],
        ]);
        self::assertSame('phpunit', $this->findPhpunitScriptName($json, 'docker compose run --rm ci'));
    }

    public function testBareComposeServiceIgnoresNonScriptTrailingTokens(): void
    {
        // A trailing flag/arg that isn't a composer script must not be mistaken for the CI
        // script; only a token naming a real script counts (here none does → null).
        $json = (string) json_encode([
            'scripts' => ['phpunit' => 'phpunit', 'ci' => ['@phpunit']],
        ]);
        self::assertNull($this->findPhpunitScriptName($json, 'docker compose run --rm app --no-cache'));
    }

    private function buildPhpunitCommand(string $composerCommand, string $buildCommand, string $phpunitScript): string
    {
        $instance = (new ReflectionClass(PhpUnitRunStep::class))->newInstanceWithoutConstructor();
        $method = new ReflectionMethod(AbstractStep::class, 'buildPhpunitCommand');
        $ctx = new StepContext(
            workDir: '/code',
            composerCommand: $composerCommand,
            buildCommand: $buildCommand,
            phpVersion: '8.4',
            isLibrary: true,
        );
        $result = $method->invoke($instance, $ctx, $phpunitScript);
        return is_string($result) ? $result : '';
    }

    public function testBuildPhpunitCommandUsesDockerizedBuildEnv(): void
    {
        // Host composer for COMPOSER_COMMAND, dockerised BUILD_COMMAND: phpunit must run in
        // the container (where the test DB lives), not via host composer.
        self::assertSame(
            'docker compose run --rm dev composer phpunit',
            $this->buildPhpunitCommand('composer', 'docker compose run --rm dev composer ci', 'phpunit'),
        );
    }

    public function testBuildPhpunitCommandHostOnlyUnchanged(): void
    {
        self::assertSame(
            'composer phpunit',
            $this->buildPhpunitCommand('composer', 'composer ci', 'phpunit'),
        );
    }

    public function testBuildPhpunitCommandKeepaliveUnchanged(): void
    {
        self::assertSame(
            'docker exec kl composer phpunit',
            $this->buildPhpunitCommand('docker exec kl composer', 'docker exec kl composer ci', 'phpunit'),
        );
    }

    public function testBuildPhpunitCommandBareComposeServiceUsesKeepalive(): void
    {
        // BUILD_COMMAND "docker compose run --rm ci" has no literal `composer` token to swap,
        // so phpunit must run via the keepalive composer command — NOT "docker compose run
        // --rm phpunit" (a nonexistent service).
        self::assertSame(
            'docker exec kl composer phpunit',
            $this->buildPhpunitCommand('docker exec kl composer', 'docker compose run --rm ci', 'phpunit'),
        );
    }

    public function testBuildPhpunitCommandFallsBackWhenNoBuildCommand(): void
    {
        self::assertSame(
            'composer phpunit',
            $this->buildPhpunitCommand('composer', '', 'phpunit'),
        );
    }

    public function testBuildPhpunitCommandHonoursScriptName(): void
    {
        self::assertSame(
            'docker compose run --rm dev composer tests',
            $this->buildPhpunitCommand('composer', 'docker compose run --rm dev composer ci', 'tests'),
        );
    }

    private function extractCiScriptName(string $composerCommand, string $buildCommand): ?string
    {
        $instance = (new ReflectionClass(PhpUnitRunStep::class))->newInstanceWithoutConstructor();
        $method = new ReflectionMethod(AbstractStep::class, 'extractCiScriptName');
        $ctx = new StepContext(
            workDir: '/code',
            composerCommand: $composerCommand,
            buildCommand: $buildCommand,
            phpVersion: '8.4',
            isLibrary: true,
        );
        $result = $method->invoke($instance, $ctx);
        return is_string($result) ? $result : null;
    }

    public function testPlainComposerCiCommand(): void
    {
        self::assertSame('ci', $this->extractCiScriptName('composer', 'composer ci'));
    }

    public function testMakeWrapper(): void
    {
        self::assertSame('ci', $this->extractCiScriptName('make', 'make ci'));
    }

    public function testMatchingDockerWrapper(): void
    {
        self::assertSame('ci', $this->extractCiScriptName(
            'docker compose run --rm dev composer',
            'docker compose run --rm dev composer ci',
        ));
    }

    public function testDockerComposeWordDoesNotFalseMatch(): void
    {
        // "compose" in "docker compose" must not be mistaken for "composer".
        self::assertSame('tests', $this->extractCiScriptName(
            'composer',
            'docker compose run --rm app composer tests',
        ));
    }

    public function testUnrecognisedCommandReturnsNull(): void
    {
        self::assertNull($this->extractCiScriptName('composer', 'gradle build'));
    }

    private function buildSingleFilePhpstanCommand(string $composerCommand, string $relativePath): string
    {
        $instance = (new ReflectionClass(PhpUnitRunStep::class))->newInstanceWithoutConstructor();
        $method = new ReflectionMethod(AbstractStep::class, 'buildSingleFilePhpstanCommand');
        $ctx = new StepContext(
            workDir: '/code',
            composerCommand: $composerCommand,
            buildCommand: '',
            phpVersion: '8.4',
            isLibrary: true,
        );
        $result = $method->invoke($instance, $ctx, $relativePath);
        return is_string($result) ? $result : '';
    }

    public function testSingleFilePhpstanCommandEscapesThePath(): void
    {
        self::assertSame(
            'composer phpstan -- --error-format=json --no-progress ' . escapeshellarg('src/Foo.php') . ' 2>&1',
            $this->buildSingleFilePhpstanCommand('composer', 'src/Foo.php'),
        );
    }

    public function testSingleFilePhpstanCommandQuotesAPathWithSpaces(): void
    {
        // The path comes from phpstan-baseline.neon: it is data reaching a shell, so it must
        // arrive as exactly one argument however it is spelled.
        $command = $this->buildSingleFilePhpstanCommand('composer', 'src/My Tests/A B.php');

        self::assertStringContainsString(escapeshellarg('src/My Tests/A B.php'), $command);
        self::assertStringNotContainsString('progress src/My', $command);
    }
}
