<?php

declare(strict_types=1);

namespace App\Tests\Step;

use App\Step\DoctrineStep;
use App\Step\StepContext;
use App\Step\StepStatus;
use App\Support\ComposerRunner;
use App\Support\ComposerUpgradeTrial;
use App\Support\EphemeralBuildRetry;
use App\Support\ShellRunner;
use FilesystemIterator;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;
use SplFileInfo;

final class DoctrineStepTest extends TestCase
{
    private string $dir = '';

    protected function tearDown(): void
    {
        if ($this->dir === '' || !is_dir($this->dir)) {
            return;
        }
        $items = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->dir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($items as $item) {
            if ($item instanceof SplFileInfo) {
                $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
            }
        }
        rmdir($this->dir);
    }

    public function testPackagesAlreadyOnTheTargetMajorAreLeftAlone(): void
    {
        $this->dir = sys_get_temp_dir() . '/doc-' . bin2hex(random_bytes(4));
        mkdir($this->dir);
        $composer = (string) json_encode(['require' => [
            'php'                                 => '^8.2',
            'doctrine/dbal'                       => '^3.6',
            'doctrine/doctrine-migrations-bundle' => '^3.2',
        ]], JSON_PRETTY_PRINT);
        file_put_contents($this->dir . '/composer.json', $composer);
        file_put_contents($this->dir . '/composer.lock', (string) json_encode(['packages' => [
            ['name' => 'doctrine/dbal', 'version' => '3.10.6'],
            ['name' => 'doctrine/doctrine-migrations-bundle', 'version' => '3.7.1'],
        ]]));

        // The trial and build retry must not be reached: built without their dependencies.
        $step = new DoctrineStep(
            new ShellRunner(new NullLogger()),
            new NullLogger(),
            (new ReflectionClass(EphemeralBuildRetry::class))->newInstanceWithoutConstructor(),
            (new ReflectionClass(ComposerUpgradeTrial::class))->newInstanceWithoutConstructor(),
        );
        $result = $step->run(new StepContext($this->dir, 'composer', 'composer ci', '8.2', false));

        self::assertSame(StepStatus::NothingToDo, $result->status);
        self::assertSame($composer, file_get_contents($this->dir . '/composer.json'));
    }

    public function testLeavesCollateOutsideDefaultTableOptions(): void
    {
        $yaml = "doctrine:\n    dbal:\n        options:\n            collate: x\n";
        self::assertSame($yaml, DoctrineStep::migrateDoctrineBundle3Config($yaml));
    }

    public function testDropsUnreferencedAnnotationsWithTheOrm3Bump(): void
    {
        // attribute-mapped entities, yet `doctrine/annotations:^3.0`
        // was required alongside ORM 3 and sank the attempt (the package stops at 2.0.2).
        $this->makeRepo("<?php\n#[ORM\\Entity]\nclass Foo {}\n");
        $trial = $this->recordingTrial([]);

        $result = $this->step($trial)->run($this->ctx());

        self::assertSame(StepStatus::NothingToDo, $result->status);
        self::assertCount(1, $trial->runs);
        self::assertStringNotContainsString('doctrine/annotations', $trial->runs[0]['command']);
        self::assertStringContainsString('doctrine/orm:^3.0', $trial->runs[0]['command']);
        self::assertArrayNotHasKey('doctrine/annotations', $trial->runs[0]['require']);
    }

    public function testReferencedAnnotationsStayAndTheRestIsRetriedWithoutThem(): void
    {
        $this->makeRepo("<?php\n/**\n * @ORM\\Entity(repositoryClass=FooRepository::class)\n */\nclass Foo {}\n");
        $trial = $this->recordingTrial([
            'doctrine/annotations:^3.0' => "Problem 1\n    - Root composer.json requires doctrine/annotations ^3.0, "
                . 'found doctrine/annotations[v1.0, ..., 1.14.x-dev, 2.0.0, 2.0.1, 2.0.2, 2.0.x-dev] '
                . "but it does not match the constraint.\n",
        ]);

        $this->step($trial)->run($this->ctx());

        self::assertCount(2, $trial->runs);
        self::assertStringContainsString('doctrine/annotations:^3.0', $trial->runs[0]['command']);
        self::assertStringNotContainsString('doctrine/annotations', $trial->runs[1]['command']);
        self::assertStringContainsString('doctrine/orm:^3.0', $trial->runs[1]['command']);
        self::assertSame('^2.0.1', $trial->runs[1]['require']['doctrine/annotations'] ?? null);
    }

    public function testNoRetryWhenComposerNamedNoMissingRelease(): void
    {
        $this->makeRepo("<?php\n/** @ORM\\Entity() */\nclass Foo {}\n");
        $trial = $this->recordingTrial([]);

        $this->step($trial)->run($this->ctx());

        self::assertCount(1, $trial->runs);
    }

    public function testDetectsAnnotationUsage(): void
    {
        self::assertTrue(DoctrineStep::referencesAnnotations("/**\n * @Route(\"/x\")\n */", 'php'));
        self::assertTrue(DoctrineStep::referencesAnnotations('use Doctrine\\Common\\Annotations\\Reader;', 'php'));
        self::assertTrue(DoctrineStep::referencesAnnotations(
            "orm:\n  mappings:\n    App:\n      type: annotation\n",
            'yaml',
        ));
        self::assertFalse(DoctrineStep::referencesAnnotations(
            "/**\n * @param string \$x\n * @return void\n */",
            'php',
        ));
        self::assertFalse(DoctrineStep::referencesAnnotations("#[ORM\\Column(type: 'string')]", 'php'));
        self::assertFalse(DoctrineStep::referencesAnnotations(
            "orm:\n  mappings:\n    App:\n      type: attribute\n",
            'yaml',
        ));
    }

    private function makeRepo(string $entity): void
    {
        $this->dir = sys_get_temp_dir() . '/doc-' . bin2hex(random_bytes(4));
        mkdir($this->dir . '/src', 0777, true);
        file_put_contents($this->dir . '/src/Foo.php', $entity);
        file_put_contents($this->dir . '/composer.json', (string) json_encode(['require' => [
            'php'                      => '^8.4',
            'doctrine/annotations'     => '^2.0.1',
            'doctrine/doctrine-bundle' => '^2.13',
            'doctrine/orm'             => '^2.19.7',
        ]], JSON_PRETTY_PRINT));
        file_put_contents($this->dir . '/composer.lock', (string) json_encode(['packages' => [
            ['name' => 'doctrine/annotations', 'version' => '2.0.2'],
            ['name' => 'doctrine/doctrine-bundle', 'version' => '2.19.3'],
            ['name' => 'doctrine/orm', 'version' => '2.20.14'],
        ]]));
    }

    private function ctx(): StepContext
    {
        return new StepContext($this->dir, 'composer', 'composer ci', '8.4', false);
    }

    private function step(ComposerUpgradeTrial $trial): DoctrineStep
    {
        // Every scripted run conflicts, so the build retry is never reached.
        return new DoctrineStep(
            new ShellRunner(new NullLogger()),
            new NullLogger(),
            (new ReflectionClass(EphemeralBuildRetry::class))->newInstanceWithoutConstructor(),
            $trial,
        );
    }

    /**
     * @param array<string, string> $outputs command-substring => composer output
     */
    private function recordingTrial(array $outputs): RecordingTrial
    {
        return new RecordingTrial(
            new ComposerRunner(new ShellRunner(new NullLogger()), new NullLogger()),
            $outputs,
            fn (): string => (string) file_get_contents($this->dir . '/composer.json'),
        );
    }
}
