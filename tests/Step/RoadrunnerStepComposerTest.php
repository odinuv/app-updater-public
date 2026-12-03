<?php

declare(strict_types=1);

namespace App\Tests\Step;

use App\Step\RoadrunnerStep;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;

/** RoadrunnerStep's composer.json edits for the RoadRunner packages. */
final class RoadrunnerStepComposerTest extends TestCase
{
    private string $dir = '';

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/rrc-' . bin2hex(random_bytes(4));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        foreach ((array) glob($this->dir . '/*') as $file) {
            if (is_string($file)) {
                @unlink($file);
            }
        }
        @rmdir($this->dir);
    }

    /**
     * The `config.allow-plugins` value after the update.
     *
     * @param array<string, mixed> $composer
     */
    private function allowPluginsAfterUpdate(array $composer): mixed
    {
        $path = $this->dir . '/composer.json';
        file_put_contents($path, (string) json_encode($composer));
        $step = (new ReflectionClass(RoadrunnerStep::class))->newInstanceWithoutConstructor();
        (new ReflectionMethod(RoadrunnerStep::class, 'updateComposerJson'))
            ->invoke($step, $path, $this->dir . '/missing-skeleton.json');

        $updated = json_decode((string) file_get_contents($path), true);
        $config = is_array($updated) ? ($updated['config'] ?? null) : null;

        return is_array($config) ? ($config['allow-plugins'] ?? null) : null;
    }

    public function testAllowsTheSymfonyRuntimePlugin(): void
    {
        self::assertSame(
            ['symfony/flex' => true, 'symfony/runtime' => true],
            $this->allowPluginsAfterUpdate([
                'require' => ['php' => '^8.4'],
                'config'  => ['allow-plugins' => ['symfony/flex' => true]],
            ]),
        );
    }

    public function testUpdateIgnoresTheSocketsExtensionTheOldImageMayLack(): void
    {
        self::assertStringContainsString('--ignore-platform-req=ext-sockets', RoadrunnerStep::COMPOSER_UPDATE_ARGS);
        self::assertStringNotContainsString('--ignore-platform-reqs', RoadrunnerStep::COMPOSER_UPDATE_ARGS);
    }

    public function testKeepsAnExplicitPluginChoice(): void
    {
        self::assertSame(
            ['symfony/runtime' => false],
            $this->allowPluginsAfterUpdate(['config' => ['allow-plugins' => ['symfony/runtime' => false]]]),
        );
        self::assertTrue($this->allowPluginsAfterUpdate(['config' => ['allow-plugins' => true]]));
    }
}
