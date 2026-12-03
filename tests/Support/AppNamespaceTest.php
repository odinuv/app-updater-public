<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Support\AppNamespace;
use PHPUnit\Framework\TestCase;

final class AppNamespaceTest extends TestCase
{
    private const string DRACHENFUNKE_SERVICE = '{"autoload": {"psr-4": {"Keboola\\\\App\\\\": "src/"}},'
        . ' "autoload-dev": {"psr-4": {"Keboola\\\\App\\\\Tests\\\\": "tests/"}}}';

    public function testReadsThePrefixesMappedToSrcAndTests(): void
    {
        $ns = AppNamespace::ofComposerJson(self::DRACHENFUNKE_SERVICE);

        self::assertSame('Keboola\\App\\', $ns->src);
        self::assertSame('Keboola\\App\\Tests\\', $ns->tests);
    }

    public function testFallsBackToTheSkeletonsPrefixes(): void
    {
        $ns = AppNamespace::ofComposerJson('{"autoload": {"psr-4": {"Lib\\\\": "lib/"}}}');

        self::assertSame(AppNamespace::SKELETON_SRC, $ns->src);
        self::assertSame(AppNamespace::SKELETON_TESTS, $ns->tests);
    }

    public function testRewritesSkeletonCodeIntoTheAppsNamespace(): void
    {
        $ns = AppNamespace::ofComposerJson(self::DRACHENFUNKE_SERVICE);

        self::assertSame(
            "namespace Keboola\\App\\Tests\\Roadrunner;\n\nuse Keboola\\App\\Roadrunner\\Runner;\n",
            $ns->rewrite("namespace App\\Tests\\Roadrunner;\n\nuse App\\Roadrunner\\Runner;\n"),
        );
        // docker/.rr.yaml, plain and double-quoted.
        self::assertSame(
            "- APP_RUNTIME: Keboola\\App\\Roadrunner\\Runtime\n"
                . "- APP_RUNTIME: \"Keboola\\\\App\\\\Roadrunner\\\\Runtime\"\n",
            $ns->rewrite(
                "- APP_RUNTIME: App\\Roadrunner\\Runtime\n- APP_RUNTIME: \"App\\\\Roadrunner\\\\Runtime\"\n",
            ),
        );
    }

    public function testLeavesNamesThatOnlyEndInApp(): void
    {
        $ns = AppNamespace::ofComposerJson(self::DRACHENFUNKE_SERVICE);
        $own = "use Keboola\\App\\Roadrunner\\Runner;\nuse MyApp\\Foo;\n";

        self::assertSame($own, $ns->rewrite($own));
    }
}
