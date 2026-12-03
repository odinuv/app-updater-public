<?php

declare(strict_types=1);

namespace App\Tests\Step;

use App\Step\RoadrunnerV3Step;
use App\Step\StepContext;
use App\Step\StepStatus;
use App\Support\AppNamespace;
use App\Support\EphemeralBuildRetry;
use App\Support\ShellRunner;
use App\Support\TargetVersions;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use ReflectionClass;

final class RoadrunnerV3StepTest extends TestCase
{
    public function testPointsTheRuntimeAtTheAppClass(): void
    {
        $yaml = "server:\n  env:\n    - APP_RUNTIME: Runtime\\RoadRunnerSymfonyNyholm\\Runtime\n";
        self::assertSame(
            "server:\n  env:\n    - APP_RUNTIME: App\\Roadrunner\\Runtime\n",
            RoadrunnerV3Step::replaceRuntimeClass($yaml),
        );

        $quoted = "APP_RUNTIME: \"Runtime\\\\RoadRunnerSymfonyNyholm\\\\Runtime\"\n";
        self::assertSame(
            "APP_RUNTIME: \"App\\\\Roadrunner\\\\Runtime\"\n",
            RoadrunnerV3Step::replaceRuntimeClass($quoted),
        );
    }

    public function testDropsTheImportInsideAppRoadrunner(): void
    {
        // LogsHandlerFactory compares against Runtime::class, which then resolves in its own namespace.
        $php = "<?php\n\nnamespace App\\Roadrunner;\n\n"
            . "use Monolog\\Handler\\StreamHandler;\nuse Runtime\\RoadRunnerSymfonyNyholm\\Runtime;\n"
            . "use Spiral\\Goridge\\RPC\\RPC;\n";
        self::assertSame(
            "<?php\n\nnamespace App\\Roadrunner;\n\n"
            . "use Monolog\\Handler\\StreamHandler;\nuse Spiral\\Goridge\\RPC\\RPC;\n",
            RoadrunnerV3Step::replaceRuntimeClass($php),
        );

        $test = "<?php\n\nnamespace App\\Tests\\Roadrunner;\n\nuse Runtime\\RoadRunnerSymfonyNyholm\\Runtime;\n";
        self::assertSame(
            "<?php\n\nnamespace App\\Tests\\Roadrunner;\n\nuse App\\Roadrunner\\Runtime;\n",
            RoadrunnerV3Step::replaceRuntimeClass($test),
        );
    }

    public function testRuntimeIsInTheAppsNamespace(): void
    {
        $ns = new AppNamespace('Keboola\\App\\', 'Keboola\\App\\Tests\\');

        self::assertSame(
            "- APP_RUNTIME: Keboola\\App\\Roadrunner\\Runtime\n",
            RoadrunnerV3Step::replaceRuntimeClass(
                "- APP_RUNTIME: Runtime\\RoadRunnerSymfonyNyholm\\Runtime\n",
                $ns,
            ),
        );
        self::assertSame(
            "<?php\n\nnamespace Keboola\\App\\Roadrunner;\n\nuse Spiral\\Goridge\\RPC\\RPC;\n",
            RoadrunnerV3Step::replaceRuntimeClass(
                "<?php\n\nnamespace Keboola\\App\\Roadrunner;\n\n"
                    . "use Runtime\\RoadRunnerSymfonyNyholm\\Runtime;\nuse Spiral\\Goridge\\RPC\\RPC;\n",
                $ns,
            ),
        );
    }

    public function testReversesOnlyTheHttpMiddleware(): void
    {
        $yaml = "grpc:\n  middleware: [a, b]\n\nhttp:\n  address: 0.0.0.0:8080\n"
            . "  middleware: [static, gzip, http_metrics]\n\n  pool:\n    num_workers: 3\n";
        self::assertSame(
            "grpc:\n  middleware: [a, b]\n\nhttp:\n  address: 0.0.0.0:8080\n"
            . "  middleware: [http_metrics, gzip, static]\n\n  pool:\n    num_workers: 3\n",
            RoadrunnerV3Step::reverseHttpMiddleware($yaml),
        );
    }

    public function testAppWithoutTheNyholmRuntimeIsLeftAlone(): void
    {
        $dir = sys_get_temp_dir() . '/rr3-' . bin2hex(random_bytes(4));
        mkdir($dir);
        $composer = (string) json_encode(['require' => ['spiral/roadrunner-http' => '^4.2']]);
        file_put_contents($dir . '/composer.json', $composer);
        file_put_contents($dir . '/composer.lock', '{"packages": []}');

        // The build retry must not be reached: built without its dependencies.
        $step = new RoadrunnerV3Step(
            new ShellRunner(new NullLogger()),
            new NullLogger(),
            (new ReflectionClass(EphemeralBuildRetry::class))->newInstanceWithoutConstructor(),
            new TargetVersions(dirname(__DIR__, 2)),
        );

        try {
            $result = $step->run(new StepContext($dir, 'composer', 'composer ci', '8.4', false));

            self::assertSame(StepStatus::NothingToDo, $result->status);
            self::assertSame($composer, file_get_contents($dir . '/composer.json'));
        } finally {
            @unlink($dir . '/composer.json');
            @unlink($dir . '/composer.lock');
            @rmdir($dir);
        }
    }

    public function testCopiesTheSkeletonsRuntimeTestsTheAppLacks(): void
    {
        $root = sys_get_temp_dir() . '/rr3t-' . bin2hex(random_bytes(4));
        mkdir($root . '/skeleton/tests/Roadrunner', 0o777, true);
        mkdir($root . '/app/tests/Roadrunner', 0o777, true);
        file_put_contents($root . '/skeleton/tests/Roadrunner/RunnerTest.php', 'skeleton runner');
        file_put_contents($root . '/skeleton/tests/Roadrunner/LogsHandlerFactoryTest.php', 'skeleton factory');
        file_put_contents($root . '/app/tests/Roadrunner/LogsHandlerFactoryTest.php', 'own factory');
        mkdir($root . '/skeleton/src/Roadrunner', 0o777, true);
        mkdir($root . '/app/src/Roadrunner', 0o777, true);
        file_put_contents($root . '/skeleton/src/Roadrunner/Runner.php', "runner\n");
        file_put_contents($root . '/app/src/Roadrunner/Runner.php', "runner\r\n");

        try {
            self::assertSame(
                ['tests/Roadrunner/RunnerTest.php' => 'skeleton runner'],
                RoadrunnerV3Step::skeletonTestsToCopy($root . '/skeleton', $root . '/app'),
            );
            self::assertSame([], RoadrunnerV3Step::skeletonTestsToCopy($root . '/skeleton', $root . '/no-tests'));
            self::assertSame([], RoadrunnerV3Step::skeletonTestsToCopy('', $root . '/app'));
        } finally {
            @unlink($root . '/skeleton/tests/Roadrunner/RunnerTest.php');
            @unlink($root . '/skeleton/tests/Roadrunner/LogsHandlerFactoryTest.php');
            @unlink($root . '/app/tests/Roadrunner/LogsHandlerFactoryTest.php');
            foreach (['skeleton', 'app'] as $side) {
                @unlink("{$root}/{$side}/src/Roadrunner/Runner.php");
                @rmdir("{$root}/{$side}/src/Roadrunner");
                @rmdir("{$root}/{$side}/src");
                @rmdir("{$root}/{$side}/tests/Roadrunner");
                @rmdir("{$root}/{$side}/tests");
                @rmdir("{$root}/{$side}");
            }
            @rmdir($root);
        }
    }

    public function testSkipsASkeletonTestWhoseSubjectTheAppHasItsOwnVersionOf(): void
    {
        $root = sys_get_temp_dir() . '/rr3t-' . bin2hex(random_bytes(4));
        $rel = 'tests/Roadrunner/RoadrunnerLogsHandlerTest.php';
        $subject = 'src/Roadrunner/RoadrunnerLogsHandler.php';
        foreach (['skeleton', 'app'] as $side) {
            mkdir("{$root}/{$side}/tests/Roadrunner", 0o777, true);
            mkdir("{$root}/{$side}/src/Roadrunner", 0o777, true);
        }
        file_put_contents("{$root}/skeleton/{$rel}", 'skeleton handler test');
        file_put_contents("{$root}/skeleton/{$subject}", 'skeleton handler with fallback');
        file_put_contents("{$root}/app/{$subject}", 'own older handler');

        try {
            self::assertSame([], RoadrunnerV3Step::skeletonTestsToCopy($root . '/skeleton', $root . '/app'));

            unlink("{$root}/app/{$subject}");
            self::assertSame([], RoadrunnerV3Step::skeletonTestsToCopy($root . '/skeleton', $root . '/app'));

            file_put_contents("{$root}/app/{$subject}", 'skeleton handler with fallback');
            self::assertSame(
                [$rel => 'skeleton handler test'],
                RoadrunnerV3Step::skeletonTestsToCopy($root . '/skeleton', $root . '/app'),
            );
        } finally {
            foreach (['skeleton', 'app'] as $side) {
                @unlink("{$root}/{$side}/{$rel}");
                @unlink("{$root}/{$side}/{$subject}");
                @rmdir("{$root}/{$side}/tests/Roadrunner");
                @rmdir("{$root}/{$side}/tests");
                @rmdir("{$root}/{$side}/src/Roadrunner");
                @rmdir("{$root}/{$side}/src");
                @rmdir("{$root}/{$side}");
            }
            @rmdir($root);
        }
    }
}
