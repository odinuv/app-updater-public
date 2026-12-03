<?php

declare(strict_types=1);

namespace App\Tests\Step;

use App\Step\MonologStep;
use App\Step\StepContext;
use App\Step\StepStatus;
use App\Support\ComposerUpgradeTrial;
use App\Support\EphemeralBuildRetry;
use App\Support\ShellRunner;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use ReflectionClass;

final class MonologStepTest extends TestCase
{
    private function step(): MonologStep
    {
        // Only migrateRecordApi() and the early exits are exercised: no trial or build runs.
        return new MonologStep(
            new ShellRunner(new NullLogger()),
            new NullLogger(),
            (new ReflectionClass(EphemeralBuildRetry::class))->newInstanceWithoutConstructor(),
            (new ReflectionClass(ComposerUpgradeTrial::class))->newInstanceWithoutConstructor(),
        );
    }

    public function testRetypesAHandlerAndUsesRecordProperties(): void
    {
        // keboola/data-loader-api's RoadrunnerLogsHandler, trimmed.
        $handler = <<<'PHP'
<?php

declare(strict_types=1);

namespace App\Roadrunner;

use Monolog\Handler\AbstractProcessingHandler;
use Monolog\Logger;

final class RoadrunnerLogsHandler extends AbstractProcessingHandler
{
    public function __construct(int|string $level = Logger::DEBUG)
    {
        parent::__construct($level);
    }

    protected function write(array $record): void
    {
        $message = (string) $record['formatted'];
        $this->log($record['level_name'], $message, $record['level']);
    }
}

PHP;

        self::assertSame(<<<'PHP'
<?php

declare(strict_types=1);

namespace App\Roadrunner;

use Monolog\Handler\AbstractProcessingHandler;
use Monolog\Logger;
use Monolog\LogRecord;

final class RoadrunnerLogsHandler extends AbstractProcessingHandler
{
    public function __construct(int|string $level = Logger::DEBUG)
    {
        parent::__construct($level);
    }

    protected function write(LogRecord $record): void
    {
        $message = (string) $record->formatted;
        $this->log($record->level->getName(), $message, $record->level->value);
    }
}

PHP, $this->step()->migrateRecordApi($handler, true));
    }

    public function testRetypesAProcessorAndItsReturnType(): void
    {
        $processor = "<?php\n\nnamespace App;\n\nuse Monolog\\Processor\\ProcessorInterface;\n\n"
            . "final class RunIdProcessor implements ProcessorInterface\n{\n"
            . "    public function __invoke(array \$record): array\n    {\n"
            . "        \$record['extra']['runId'] = 'r1';\n        return \$record;\n    }\n}\n";

        $migrated = $this->step()->migrateRecordApi($processor, true);

        self::assertStringContainsString('public function __invoke(LogRecord $record): LogRecord', $migrated);
        // Writes to `extra` persist on the object; through the array BC layer they would not.
        self::assertStringContainsString("\$record->extra['runId'] = 'r1';", $migrated);
        self::assertStringContainsString(
            "use Monolog\\LogRecord;\nuse Monolog\\Processor\\ProcessorInterface;\n",
            $migrated,
        );
    }

    public function testInsertsTheLogRecordImportInSortedPosition(): void
    {
        $handler = "<?php\n\nnamespace App\\Roadrunner;\n\n"
            . "use Monolog\\Handler\\AbstractProcessingHandler;\nuse Monolog\\Logger;\n"
            . "use RoadRunner\\Logger\\Logger as RoadrunnerLogger;\n\n"
            . "class RoadrunnerLogsHandler extends AbstractProcessingHandler\n{\n"
            . "    protected function write(array \$record): void\n    {\n    }\n}\n";

        self::assertStringContainsString(
            "use Monolog\\Handler\\AbstractProcessingHandler;\nuse Monolog\\Logger;\nuse Monolog\\LogRecord;\n"
            . "use RoadRunner\\Logger\\Logger as RoadrunnerLogger;\n",
            $this->step()->migrateRecordApi($handler, true),
        );
    }

    public function testRetypesTestCallbacksButKeepsTheirArrayReads(): void
    {
        $test = "<?php\n\nnamespace App\\Tests;\n\nuse Monolog\\Handler\\TestHandler;\n\n"
            . "\$handler->hasRecordThatPasses(fn (array \$record): bool => \$record['level'] === 300, 300);\n"
            . "\$handler->hasRecordThatPasses(function (array \$record) {\n"
            . "    return \$record['message'] === 'x';\n}, 200);\n";

        $migrated = $this->step()->migrateRecordApi($test, false);

        self::assertStringContainsString("fn (LogRecord \$record): bool => \$record['level'] === 300", $migrated);
        self::assertStringContainsString(
            "function (LogRecord \$record) {\n    return \$record['message'] === 'x';",
            $migrated,
        );
        self::assertStringContainsString("use Monolog\\LogRecord;\n", $migrated);
    }

    public function testLeavesFilesWithoutMonologAlone(): void
    {
        $other = "<?php\n\nnamespace App;\n\nfinal class Validator\n{\n"
            . "    public function format(array \$record): array\n    {\n        return \$record;\n    }\n}\n";

        self::assertSame($other, $this->step()->migrateRecordApi($other, true));
    }

    public function testNothingToDoWhenMonologIsNotADirectDependency(): void
    {
        $dir = sys_get_temp_dir() . '/mono-' . bin2hex(random_bytes(4));
        mkdir($dir);
        file_put_contents($dir . '/composer.json', (string) json_encode(['require' => ['php' => '^8.4']]));

        try {
            $result = $this->step()->run(new StepContext($dir, 'composer', 'composer ci', '8.4', false));
        } finally {
            @unlink($dir . '/composer.json');
            @rmdir($dir);
        }

        self::assertSame(StepStatus::NothingToDo, $result->status);
    }

    public function testAdoptsATransitiveMonologTheAppsOwnCodeImplements(): void
    {
        $handler = "<?php\n\nnamespace App\\Roadrunner;\n\nuse Monolog\\Handler\\AbstractProcessingHandler;\n\n"
            . "class RoadrunnerLogsHandler extends AbstractProcessingHandler\n{\n"
            . "    protected function write(array \$record): void\n    {\n    }\n}\n";
        // Uses Monolog without implementing its record API.
        $user = "<?php\n\nnamespace App;\n\nuse Monolog\\Logger;\n\n"
            . "final class Service\n{\n    public function __construct(private Logger \$logger)\n    {\n    }\n}\n";

        $handlerFiles = ['src/Roadrunner/RoadrunnerLogsHandler.php' => $handler];
        self::assertSame('^2.0', $this->adoptionFloorFor($handlerFiles, '2.11.1'));
        self::assertNull($this->adoptionFloorFor($handlerFiles, '3.12.1'));
        self::assertNull($this->adoptionFloorFor(['src/Service.php' => $user], '2.11.1'));
    }

    /**
     * @param array<string, string> $files
     */
    private function adoptionFloorFor(array $files, string $lockedVersion): ?string
    {
        $dir = dirname(__DIR__, 2) . '/var/test-mono-' . bin2hex(random_bytes(4));
        try {
            foreach ($files as $path => $content) {
                @mkdir(dirname($dir . '/' . $path), 0777, true);
                file_put_contents($dir . '/' . $path, $content);
            }
            return $this->step()->adoptionFloor($dir, $lockedVersion);
        } finally {
            foreach (array_keys($files) as $path) {
                @unlink($dir . '/' . $path);
            }
            foreach (['src/Roadrunner', 'src', ''] as $sub) {
                @rmdir(rtrim($dir . '/' . $sub, '/'));
            }
        }
    }
}
