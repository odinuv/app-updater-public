<?php

declare(strict_types=1);

namespace App\Tests\Feedback;

use App\Feedback\ForbiddenTerms;
use PHPUnit\Framework\TestCase;

final class ForbiddenTermsTest extends TestCase
{
    public function testBuildsAndFilters(): void
    {
        $terms = ForbiddenTerms::build(
            'platform-libraries',
            'platform-libraries-k8s-client',
            'libs/k8s-client',
            ['Keboola\\K8sClient\\', 'Keboola', 'K8sClient'],
            ['libs/k8s-client/src/ClientFacade.php', 'libs/k8s-client/tests/ClientFacadeTest.php'],
        );

        $expected = ['platform-libraries', 'platform-libraries-k8s-client', 'k8s-client', 'K8sClient', 'ClientFacade'];
        foreach ($expected as $t) {
            self::assertContains($t, $terms);
        }
        foreach (['libs', 'Keboola', 'src', 'tests'] as $t) {
            self::assertNotContains($t, $terms);
        }
        self::assertSame(count($terms), count(array_unique(array_map('strtolower', $terms))));
    }

    public function testDedupesCaseInsensitivelyAndDropsShort(): void
    {
        $terms = ForbiddenTerms::build('Drachenfunke', 'drachenfunke', '', ['App\\Drachenfunke'], ['src/Drachenfunke.php', 'a/Ab.php']);

        self::assertSame(['Drachenfunke', 'App\Drachenfunke'], $terms);
    }

    public function testOnlyPhpFilesContributeClassNames(): void
    {
        $terms = ForbiddenTerms::build('repository', 'repository', '', [], [
            'phpunit.xml.dist', 'Dockerfile', 'docker-compose.yml', 'phpstan-baseline.neon',
            'libs/x/src/ClientFacade.php',
        ]);

        self::assertContains('ClientFacade', $terms);
        foreach (['phpunit.xml', 'Dockerfile', 'docker-compose', 'phpstan-baseline'] as $t) {
            self::assertNotContains($t, $terms);
        }
    }

    public function testStoplistWordsAreDropped(): void
    {
        $words = ['app', 'src', 'lib', 'libs', 'client', 'bundle', 'service', 'keboola', 'test', 'tests'];
        $terms = ForbiddenTerms::build('Client', 'Bundle', 'libs/service', ['Keboola\Tests'], []);

        self::assertSame([], array_intersect(array_map('strtolower', $terms), $words));
    }

    public function testFrameworkAndTestBasenamesAreDropped(): void
    {
        $files = array_map(static fn (string $c): string => 'src/' . $c . '.php', [
            'Component', 'ConfigDefinition', 'DatadirTest', 'bootstrap', 'Kernel', 'Controller', 'Application',
            'AppKernel', 'FunctionalTest', 'TestCase', 'AbstractTestCase', 'Extension', 'Configuration',
            'CompilerPass', 'Subscriber', 'Listener', 'Handler', 'Repository', 'Migration', 'Fixtures',
        ]);
        $files[] = 'src/InvoiceReconciler.php';

        self::assertSame(['InvoiceReconciler'], ForbiddenTerms::build('', '', '', [], $files));
    }

    public function testNamespacesFromComposerJson(): void
    {
        $json = (string) json_encode([
            'autoload' => ['psr-4' => ['Keboola\\K8sClient\\' => 'src/']],
            'autoload-dev' => ['psr-4' => ['Keboola\\K8sClient\\Tests\\' => 'tests/']],
        ]);

        $ns = ForbiddenTerms::namespacesFromComposerJson($json);

        self::assertContains('Keboola\\K8sClient', $ns);
        self::assertContains('Keboola\\K8sClient\\Tests', $ns);
        self::assertContains('K8sClient', $ns);
        self::assertContains('Tests', $ns);
        self::assertContains('Keboola', $ns);
    }

    public function testInvalidComposerJsonGivesEmpty(): void
    {
        self::assertSame([], ForbiddenTerms::namespacesFromComposerJson('{nope'));
        self::assertSame([], ForbiddenTerms::namespacesFromComposerJson('[1]'));
        self::assertSame([], ForbiddenTerms::namespacesFromComposerJson('{"autoload": "x"}'));
    }
}
