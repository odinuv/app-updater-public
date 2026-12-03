<?php

declare(strict_types=1);

namespace App\Tests\Step;

use App\Step\AbstractStep;
use App\Step\StepContext;
use App\Step\SymfonyStep;
use App\Support\ConstraintPolicy;
use App\Support\TargetVersions;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use ReflectionClass;
use ReflectionMethod;
use ReflectionProperty;

final class SymfonyStepTest extends TestCase
{
    private function step(): SymfonyStep
    {
        $step = (new ReflectionClass(SymfonyStep::class))->newInstanceWithoutConstructor();
        // AbstractStep::$logger is normally constructor-injected; set it so methods that log work.
        $logger = new ReflectionProperty(AbstractStep::class, 'logger');
        $logger->setValue($step, new NullLogger());
        return $step;
    }

    private function call(string $method, mixed ...$args): mixed
    {
        return (new ReflectionMethod(SymfonyStep::class, $method))->invoke($this->step(), ...$args);
    }

    private function ctx(string $targetPhp, string $detectedPhp = '7.4'): StepContext
    {
        return new StepContext(
            '/x',
            'composer',
            'composer ci',
            $detectedPhp,
            isLibrary: true,
            targetPhpVersion: $targetPhp,
        );
    }

    public function testSymfonyMajorMovedComparesOnlySymfonyMajors(): void
    {
        $lock = static fn (string $bridge, string $monolog, string $flex = 'v1.22.0'): string => (string) json_encode([
            'packages' => [
                ['name' => 'symfony/monolog-bridge', 'version' => $bridge],
                ['name' => 'monolog/monolog', 'version' => $monolog],
                ['name' => 'symfony/flex', 'version' => $flex],
            ],
            'packages-dev' => [['name' => 'symfony/browser-kit', 'version' => 'v6.4.48']],
        ]);

        self::assertFalse($this->call('symfonyMajorMoved', $lock('v6.4.45', '2.11.1'), $lock('v6.4.45', '3.0.0')));
        self::assertTrue($this->call('symfonyMajorMoved', $lock('v6.4.45', '2.11.1'), $lock('v7.4.18', '3.0.0')));
        self::assertFalse($this->call('symfonyMajorMoved', $lock('v6.4.45', '3.0.0'), $lock('v6.4.49', '3.0.0')));
        self::assertFalse(
            $this->call('symfonyMajorMoved', $lock('v6.4.45', '3.0.0'), $lock('v6.4.45', '3.0.0', 'v2.12.0')),
        );
    }

    public function testSymfonyMajorMovedIgnoresNewlyLockedPackages(): void
    {
        $before = (string) json_encode(['packages' => [['name' => 'symfony/http-kernel', 'version' => 'v6.4.47']]]);
        $after = (string) json_encode(['packages' => [
            ['name' => 'symfony/http-kernel', 'version' => 'v6.4.49'],
            ['name' => 'symfony/polyfill-php85', 'version' => 'v1.43.0'],
        ]]);

        self::assertFalse($this->call('symfonyMajorMoved', $before, $after));
    }

    public function testFlexIsRaisedOnlyWhenItBlocksSymfony74(): void
    {
        self::assertSame('^2.10', $this->call('raisedFlexConstraint', '^1.19', 8, '^2.10'));
        self::assertSame('^2.10', $this->call('raisedFlexConstraint', '^1.19', 7, '^2.10'));
        self::assertNull($this->call('raisedFlexConstraint', '^1.19', 6, '^2.10'));
        self::assertNull($this->call('raisedFlexConstraint', '^2.0', 8, '^2.10'));
        self::assertNull($this->call('raisedFlexConstraint', '^1.17|^2.4', 8, '^2.10'));

        // The shipped policy value is what run() writes, through ConstraintPolicy.
        $policy = (new TargetVersions(dirname(__DIR__, 2)))->symfonyFlexConstraint();
        ConstraintPolicy::enforce('^1.19', $policy);
        self::assertSame($policy, $this->call('raisedFlexConstraint', '^1.19', 8, $policy));
    }

    public function testResolveTargetMajorUsesTargetPhp(): void
    {
        self::assertSame(8, $this->call('resolveTargetMajor', $this->ctx('8.4')));
        self::assertSame(7, $this->call('resolveTargetMajor', $this->ctx('8.2')));
        self::assertSame(6, $this->call('resolveTargetMajor', $this->ctx('8.1')));
        self::assertSame(8, $this->call('resolveTargetMajor', $this->ctx('8.9'))); // default
    }

    public function testResolveTargetMajorFallsBackToDetectedPhp(): void
    {
        // No target set → uses the detected PHP.
        self::assertSame(7, $this->call('resolveTargetMajor', $this->ctx('', '8.3')));
    }

    public function testFillMissingMajorsAddsTargetAndSkippedLts(): void
    {
        self::assertSame('^5.2|^6.2|^7.0|^8.0', $this->call('fillMissingMajors', '^5.2|^6.2|^7.0', 8));
        self::assertSame('^6.4|^7.4|^8.0', $this->call('fillMissingMajors', '^6.4|^8.0', 8));
        self::assertSame('^5.4|^6.4|^7.4|^8.0', $this->call('fillMissingMajors', '^5.4', 8));
        // Two alternatives of one major both survive.
        self::assertSame('^6.2|^6.4|^7.0', $this->call('fillMissingMajors', '^6.2|^6.4', 7));
    }

    public function testFillMissingMajorsTurnsBareAlternativesIntoCarets(): void
    {
        self::assertSame('^7.3|^8.0', $this->call('fillMissingMajors', '7.3', 8));
        self::assertSame('^6.4|^7.4|^8.0', $this->call('fillMissingMajors', '6.4.*', 8));
        self::assertSame('^7.0|^8.0', $this->call('fillMissingMajors', '7', 8));
        // An exact X.Y.Z pin is policy-compliant and stays as written.
        self::assertSame('7.3.1|^8.0', $this->call('fillMissingMajors', '7.3.1', 8));
        self::assertSame('6.4.10|^7.4|^8.0', $this->call('fillMissingMajors', 'v6.4.10', 8));
    }

    public function testFillMissingMajorsLeavesCompleteConstraintAsWritten(): void
    {
        self::assertSame('^6.4 || ^7.4 || ^8.0', $this->call('fillMissingMajors', '^6.4 || ^7.4 || ^8.0', 8));
        self::assertSame('^7.4', $this->call('fillMissingMajors', '^7.4', 7));
    }

    public function testFillMissingMajorsIgnoresIndependentlyVersionedPackages(): void
    {
        // maker-bundle 1.x, the 3.x contracts: not on Symfony's release cycle at all.
        self::assertSame('^1.50', $this->call('fillMissingMajors', '^1.50', 8));
        self::assertSame('^3.0', $this->call('fillMissingMajors', '^3.0', 8));
        // psr-http-message-bridge joined the cycle at 7.x; its 2.x alternative isn't a Symfony major.
        self::assertSame('^2.1|^7.0|^8.0', $this->call('fillMissingMajors', '^2.1|^7.0', 8));
    }

    public function testMajorOfParsesConstraintLabels(): void
    {
        self::assertSame(8, $this->call('majorOf', '^8.0'));
        self::assertSame(7, $this->call('majorOf', '~7.4'));
        self::assertSame(8, $this->call('majorOf', '8.0'));
        self::assertSame(0, $this->call('majorOf', 'dev-main'));
    }

    public function testDoctrineNativeLazyObjectsFixSwapsFlagOnLazyGhostError(): void
    {
        $dir = sys_get_temp_dir() . '/sym-' . bin2hex(random_bytes(6));
        mkdir($dir . '/config/packages', 0777, true);
        $path = $dir . '/config/packages/doctrine.yaml';
        $yaml = "doctrine:\n    orm:\n        auto_generate_proxy_classes: true\n"
            . "        enable_lazy_ghost_objects: true\n        report_fields_where_declared: true\n";
        file_put_contents($path, $yaml);

        $ctx = new StepContext($dir, 'composer', 'composer ci', '8.4', isLibrary: false, targetPhpVersion: '8.4');
        $buildOutput = 'In ORMInvalidArgumentException.php line 165: Symfony LazyGhost is not available.';

        try {
            (new ReflectionMethod(SymfonyStep::class, 'applyDoctrineNativeLazyObjectsFix'))
                ->invoke($this->step(), $ctx, $buildOutput, '^8.0');

            $out = (string) file_get_contents($path);
            self::assertStringContainsString('enable_native_lazy_objects: true', $out);
            self::assertStringNotContainsString('enable_lazy_ghost_objects', $out);
            // Surrounding keys and indentation preserved.
            self::assertStringContainsString("        report_fields_where_declared: true\n", $out);
        } finally {
            @unlink($path);
            @rmdir($dir . '/config/packages');
            @rmdir($dir . '/config');
            @rmdir($dir);
        }
    }

    public function testDoctrineNativeLazyObjectsFixIsNoOpWithoutLazyGhostError(): void
    {
        $dir = sys_get_temp_dir() . '/sym-' . bin2hex(random_bytes(6));
        mkdir($dir . '/config/packages', 0777, true);
        $path = $dir . '/config/packages/doctrine.yaml';
        $yaml = "doctrine:\n    orm:\n        enable_lazy_ghost_objects: true\n";
        file_put_contents($path, $yaml);

        $ctx = new StepContext($dir, 'composer', 'composer ci', '8.4', isLibrary: false, targetPhpVersion: '8.4');

        try {
            // Target major < 8 → skip.
            (new ReflectionMethod(SymfonyStep::class, 'applyDoctrineNativeLazyObjectsFix'))
                ->invoke($this->step(), $ctx, 'Symfony LazyGhost is not available.', '^7.0');
            self::assertStringContainsString('enable_lazy_ghost_objects: true', (string) file_get_contents($path));

            // Major 8 but unrelated build error → skip.
            (new ReflectionMethod(SymfonyStep::class, 'applyDoctrineNativeLazyObjectsFix'))
                ->invoke($this->step(), $ctx, 'some other build failure', '^8.0');
            self::assertStringContainsString('enable_lazy_ghost_objects: true', (string) file_get_contents($path));
        } finally {
            @unlink($path);
            @rmdir($dir . '/config/packages');
            @rmdir($dir . '/config');
            @rmdir($dir);
        }
    }

    public function testMessageHandlerMigrationKeepsOtherInterfacesAndSkipsAbstractClasses(): void
    {
        $php = "<?php\n\nuse Symfony\\Component\\Messenger\\Handler\\MessageHandlerInterface;\n\n"
            . "class A implements Countable, MessageHandlerInterface, Stringable\n{\n}\n";
        self::assertSame(
            "<?php\n\nuse Symfony\\Component\\Messenger\\Attribute\\AsMessageHandler;\n\n"
            . "#[AsMessageHandler]\nclass A implements Countable, Stringable\n{\n}\n",
            $this->call('migrateMessageHandlerInterface', $php),
        );

        // Like Rector's rule: an abstract base loses the interface but gets no attribute, which
        // would register it as a handler.
        $abstract = "<?php\n\nuse Symfony\\Component\\Messenger\\Handler\\MessageHandlerInterface;\n\n"
            . "abstract class Base implements MessageHandlerInterface\n{\n}\n";
        self::assertSame(
            "<?php\n\n\nabstract class Base\n{\n}\n",
            $this->call('migrateMessageHandlerInterface', $abstract),
        );

        $untouched = "<?php\n\nfinal class Other implements Countable\n{\n}\n";
        self::assertSame($untouched, $this->call('migrateMessageHandlerInterface', $untouched));
    }

    public function testWriteConstraintsReplacesOnlyTheGivenPackages(): void
    {
        $dir = sys_get_temp_dir() . '/sym-' . bin2hex(random_bytes(6));
        mkdir($dir, 0777, true);
        $path = $dir . '/composer.json';
        $json = "{\n    \"require\": {\n        \"symfony/config\": \"^6.4|^8.0\",\n"
            . "        \"symfony/yaml\": \"^6.4|^8.0\"\n    }\n}\n";
        file_put_contents($path, $json);

        try {
            (new ReflectionMethod(SymfonyStep::class, 'writeConstraints'))
                ->invoke($this->step(), $path, $json, ['symfony/config' => '^6.4|^7.4|^8.0']);

            /** @var array{require: array<string, string>} $data */
            $data = json_decode((string) file_get_contents($path), true);
            self::assertSame('^6.4|^7.4|^8.0', $data['require']['symfony/config']);
            self::assertSame('^6.4|^8.0', $data['require']['symfony/yaml']);
        } finally {
            @unlink($path);
            @rmdir($dir);
        }
    }
}
