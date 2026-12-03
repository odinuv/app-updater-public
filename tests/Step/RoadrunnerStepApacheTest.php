<?php

declare(strict_types=1);

namespace App\Tests\Step;

use App\Step\AbstractStep;
use App\Step\RoadrunnerStep;
use ErrorException;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use ReflectionClass;
use ReflectionMethod;
use ReflectionProperty;

/** RoadrunnerStep's removal of what only Apache used. */
final class RoadrunnerStepApacheTest extends TestCase
{
    private string $dir = '';

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/rra-' . bin2hex(random_bytes(4));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        $this->removeTree($this->dir);
    }

    private function removeTree(string $path): void
    {
        if (is_dir($path)) {
            foreach ((array) scandir($path) as $item) {
                if (is_string($item) && $item !== '.' && $item !== '..') {
                    $this->removeTree($path . '/' . $item);
                }
            }
            @rmdir($path);
        } elseif (file_exists($path)) {
            @unlink($path);
        }
    }

    private function step(): RoadrunnerStep
    {
        $step = (new ReflectionClass(RoadrunnerStep::class))->newInstanceWithoutConstructor();
        (new ReflectionProperty(AbstractStep::class, 'logger'))->setValue($step, new NullLogger());

        return $step;
    }

    private function write(string $relPath, string $content = ''): void
    {
        $path = $this->dir . '/' . $relPath;
        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0777, true);
        }
        file_put_contents($path, $content);
    }


    public function testRemovesApachePack(): void
    {
        $path = $this->dir . '/composer.json';
        file_put_contents($path, (string) json_encode([
            'require' => ['php' => '^8.4', 'symfony/apache-pack' => '^1.0', 'symfony/yaml' => '^7.4'],
        ]));

        (new ReflectionMethod(RoadrunnerStep::class, 'updateComposerJson'))
            ->invoke($this->step(), $path, $this->dir . '/missing-skeleton.json');

        /** @var array{require: array<string, string>} $data */
        $data = json_decode((string) file_get_contents($path), true);
        self::assertArrayNotHasKey('symfony/apache-pack', $data['require']);
        self::assertArrayHasKey('symfony/yaml', $data['require']);
    }
}
