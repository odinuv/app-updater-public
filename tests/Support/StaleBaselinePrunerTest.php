<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Support\ShellRunner;
use App\Support\StaleBaselinePruner;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class StaleBaselinePrunerTest extends TestCase
{
    private const STALE_ONLY = <<<'OUT'
        ./composer.json is valid
         ------ -----------------------------------------------------------------------
          Line   tests/Controller/Variables/CreateVariablePayloadTest.php
         ------ -----------------------------------------------------------------------
                 Ignored error pattern #^PHPDoc tag @var with type
                 Symfony\\Component\\HttpKernel\\HttpKernelInterface is not subtype of
                 native type Symfony\\Component\\HttpKernel\\KernelInterface\|null\.$#
                 (varTag.nativeType) in path
                 /code/tests/Controller/Variables/CreateVariablePayloadTest.php was
                 not matched in reported errors.
                 🪪  ignore.unmatched (non-ignorable)
         ------ -----------------------------------------------------------------------

         [ERROR] Found 1 error

        Script phpstan analyse handling the phpstan event returned with error code 1
        OUT;

    public function testStaleEntriesOnly(): void
    {
        self::assertTrue(StaleBaselinePruner::onlyStaleBaselineEntries(self::STALE_ONLY));
    }

    public function testRealErrorAlongsideStaleOneIsNotPrunable(): void
    {
        $output = str_replace(
            '[ERROR] Found 1 error',
            "12  Parameter #1 \$x expects int, string given.\n    🪪  argument.type\n\n [ERROR] Found 2 errors",
            self::STALE_ONLY,
        );
        self::assertFalse(StaleBaselinePruner::onlyStaleBaselineEntries($output));
    }

    public function testWithoutIdentifiersCountsUnmatchedMessages(): void
    {
        // Older PHPStan prints no identifier lines: every reported error must be an unmatched pattern.
        $output = str_replace("         🪪  ignore.unmatched (non-ignorable)\n", '', self::STALE_ONLY);
        self::assertTrue(StaleBaselinePruner::onlyStaleBaselineEntries($output));

        $two = str_replace('[ERROR] Found 1 error', '[ERROR] Found 2 errors', $output);
        self::assertFalse(StaleBaselinePruner::onlyStaleBaselineEntries($two));
    }

    public function testNonPhpstanFailureIsNotPrunable(): void
    {
        self::assertFalse(StaleBaselinePruner::onlyStaleBaselineEntries("FAILURES!\nTests: 96, Failures: 10."));
        self::assertFalse(StaleBaselinePruner::onlyStaleBaselineEntries(''));
    }
    public function testRegenerateCommandAllowsAnEmptyBaseline(): void
    {
        // Without it PHPStan refuses "no errors" and leaves the old, stale baseline in place.
        self::assertSame(
            'composer phpstan -- --generate-baseline=phpstan-baseline.neon --allow-empty-baseline 2>&1',
            StaleBaselinePruner::regenerateCommand('composer'),
        );
    }

    public function testPruneDropsTheBaselineWhenEveryEntryIsGone(): void
    {
        $dir = dirname(__DIR__, 2) . '/var/test-tmp/sbp-' . bin2hex(random_bytes(6));
        mkdir($dir, 0777, true);
        $baseline = "parameters:\n    ignoreErrors:\n        -\n            message: '#^x$#'\n";
        file_put_contents($dir . '/phpstan-baseline.neon', $baseline);
        $dist = "includes:\n    - phpstan-baseline.neon\nparameters:\n    level: 5\n";
        file_put_contents($dir . '/phpstan.neon.dist', $dist);
        // Fake composer behaving like PHPStan with zero errors: refuses unless the flag is passed.
        file_put_contents($dir . '/composer.php', implode("\n", [
            '<?php',
            'if (!in_array("--allow-empty-baseline", $argv, true)) {',
            '    echo "Baseline could not be generated."; exit(1);',
            '}',
            'file_put_contents(__DIR__ . "/phpstan-baseline.neon", "parameters:\n    ignoreErrors: []\n");',
        ]));

        try {
            $pruner = new StaleBaselinePruner(new ShellRunner(new NullLogger()));
            self::assertTrue($pruner->prune($dir, 'php composer.php'));
            self::assertFileDoesNotExist($dir . '/phpstan-baseline.neon');
            $dist = (string) file_get_contents($dir . '/phpstan.neon.dist');
            self::assertStringNotContainsString('phpstan-baseline.neon', $dist);
        } finally {
            foreach ((array) glob($dir . '/*') as $f) {
                @unlink((string) $f);
            }
            @rmdir($dir);
        }
    }
}
