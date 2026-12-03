<?php

declare(strict_types=1);

namespace App\Tests\Feedback;

use App\Command\FeedbackCheckCommand;
use App\Feedback\FeedbackBundle;
use App\GitHub\GhComment;
use App\GitHub\GhPull;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

/** Runs against a scratch git repository. */
final class FeedbackCheckCommandTest extends TestCase
{
    private string $root;
    private string $repo;
    private string $bundle;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/fb-check-' . bin2hex(random_bytes(4));
        $this->repo = $this->root . '/repo';
        mkdir($this->repo . '/src/Step', 0o777, true);
        mkdir($this->repo . '/.github', 0o777, true);
        file_put_contents($this->repo . '/src/A.php', "<?php\n");
        file_put_contents($this->repo . '/src/Step/Old.php', "<?php\n");
        file_put_contents($this->repo . '/composer.json', "{}\n");
        file_put_contents($this->repo . '/.github/w.yml', "on: push\n");
        $this->git('init -q');
        $this->git('add -A');
        $this->git('-c user.name=t -c user.email=t@example.com commit -q -m init');

        $pull = new GhPull(
            'acme/drachenfunke-svc',
            5,
            'https://github.com/acme/drachenfunke-svc/pull/5',
            'T',
            '',
            'closed',
            true,
            'h',
            'main',
            'sha',
            '2026-01-01T00:00:00Z',
            ['automated-update'],
            'bot',
        );
        mkdir($this->root . '/bundles', 0o777, true);
        $this->bundle = FeedbackBundle::write($this->root . '/bundles', $pull, [], '', null, ['drachenfunke']);
    }

    protected function tearDown(): void
    {
        $this->rm($this->root);
    }

    private function git(string $args): void
    {
        exec('git -C ' . escapeshellarg($this->repo) . ' ' . $args . ' 2>&1');
    }

    private function rm(string $path): void
    {
        if (is_file($path) || is_link($path)) {
            @chmod($path, 0o666);
            @unlink($path);
            return;
        }
        foreach (glob($path . '/{,.}*', GLOB_BRACE) ?: [] as $child) {
            if (!in_array(basename($child), ['.', '..'], true)) {
                $this->rm($child);
            }
        }
        @rmdir($path);
    }

    /** @return array{int, array{ok: bool, violations: list<string>, touchesStepLogic: bool, touchesCiConfig: bool}} */
    private function check(?string $base = null): array
    {
        $tester = new CommandTester(new FeedbackCheckCommand($this->root));
        $code = $tester->execute([
            '--bundle' => $this->bundle,
            '--result' => $this->root . '/out/out.json',
            '--workdir' => $this->repo,
        ] + ($base === null ? [] : ['--base' => $base]));
        $decoded = json_decode(trim($tester->getDisplay()), true);
        self::assertIsArray($decoded);
        /** @var array{ok: bool, violations: list<string>, touchesStepLogic: bool, touchesCiConfig: bool} $decoded */
        self::assertSame($decoded, json_decode((string) file_get_contents($this->root . '/out/guard.json'), true));

        return [$code, $decoded];
    }

    public function testCleanChangePasses(): void
    {
        file_put_contents($this->repo . '/src/A.php', "<?php\n\$x = 1;\n");

        [$code, $json] = $this->check();

        self::assertSame(0, $code);
        self::assertSame(
            ['ok' => true, 'violations' => [], 'touchesStepLogic' => false, 'touchesCiConfig' => false],
            $json,
        );
    }

    public function testUntrackedFileWithNulByteFails(): void
    {
        file_put_contents($this->repo . '/src/blob.bin', "x\0\1\2");

        [$code, $json] = $this->check();

        self::assertSame(1, $code);
        self::assertSame(['binary file not allowed: src/blob.bin'], $json['violations']);
    }

    public function testUntrackedFileWithInvalidUtf8Fails(): void
    {
        file_put_contents($this->repo . '/src/latin.txt', "caf\xE9\n");

        [$code, $json] = $this->check();

        self::assertSame(1, $code);
        self::assertSame(['binary file not allowed: src/latin.txt'], $json['violations']);
    }

    public function testUntrackedUtf8TextPasses(): void
    {
        file_put_contents($this->repo . '/src/note.md', "café — ok\n");

        [$code] = $this->check();

        self::assertSame(0, $code);
    }

    public function testCopiedCommentAndTargetDiffFail(): void
    {
        $pull = new GhPull(
            'acme/drachenfunke-svc',
            6,
            'https://github.com/acme/drachenfunke-svc/pull/6',
            'T',
            '',
            'closed',
            true,
            'h',
            'main',
            'sha',
            '2026-01-01T00:00:00Z',
            [],
            'bot',
        );
        $comment = new GhComment(
            'line',
            77,
            'alice',
            false,
            'https://c/77',
            'the retry loop should give up after the third timeout and report the original error',
            'src/X.php',
            3,
            "@@ -1,3 +1,3 @@\n context\n+\$result = \$this->retryWithBackoffUntilTheUpstreamFinallyAnswers();",
        );
        $diff = "diff --git a/x b/x\n--- a/x\n+++ b/x\n@@ -1 +1,2 @@\n x\n"
            . "+\$cfg = loadTheOnePrivateConfigurationThatOnlyThisTargetHasEverHad(\$path);\n";
        $this->bundle = FeedbackBundle::write($this->root . '/bundles', $pull, [$comment], $diff, null, ['drachenfunke']);

        file_put_contents(
            $this->repo . '/src/A.php',
            "<?php\n// The retry loop should give up after the third timeout and report it.\n"
            . "\$r = \$this->retryWithBackoffUntilTheUpstreamFinallyAnswers();\n",
        );
        file_put_contents(
            $this->repo . '/src/B.php',
            "<?php\n\$cfg = loadTheOnePrivateConfigurationThatOnlyThisTargetHasEverHad(\$x);\n",
        );

        [$code, $json] = $this->check();

        self::assertSame(1, $code);
        self::assertSame(
            ['verbatim text from comment 77 in src/A.php', 'verbatim text from target diff in src/B.php'],
            $json['violations'],
        );
    }

    public function testEditingQualityGateConfigFlagsOnly(): void
    {
        file_put_contents($this->repo . '/phpstan.neon.dist', "parameters:\n    level: 5\n");

        [$code, $json] = $this->check();

        self::assertSame(0, $code);
        self::assertTrue($json['touchesCiConfig']);
        self::assertFalse($json['touchesStepLogic']);
    }

    public function testUntrackedEnvFileFails(): void
    {
        file_put_contents($this->repo . '/.env.local', "X=1\n");

        [$code, $json] = $this->check();

        self::assertSame(1, $code);
        self::assertSame(['path not allowed: .env.local'], $json['violations']);
    }

    public function testUntrackedNewStepFileFails(): void
    {
        file_put_contents($this->repo . '/src/Step/New.php', "<?php\n");

        [$code, $json] = $this->check();

        self::assertSame(1, $code);
        self::assertSame(['new step file not allowed: src/Step/New.php'], $json['violations']);
        self::assertTrue($json['touchesStepLogic']);
    }

    public function testDeletingWorkflowFails(): void
    {
        unlink($this->repo . '/.github/w.yml');

        [$code, $json] = $this->check();

        self::assertSame(1, $code);
        self::assertSame(['path not allowed: .github/w.yml'], $json['violations']);
    }

    public function testEditingExistingStepFlagsOnly(): void
    {
        file_put_contents($this->repo . '/src/Step/Old.php', "<?php\n// tweak\n");

        [$code, $json] = $this->check();

        self::assertSame(0, $code);
        self::assertTrue($json['touchesStepLogic']);
    }

    public function testUntrackedVarFilesAreIgnored(): void
    {
        mkdir($this->repo . '/var/feedback', 0o777, true);
        file_put_contents($this->repo . '/var/feedback/drachenfunke.log', 'drachenfunke');

        [$code] = $this->check();

        self::assertSame(0, $code);
    }

    private function head(): string
    {
        return trim((string) shell_exec('git -C ' . escapeshellarg($this->repo) . ' rev-parse HEAD'));
    }

    public function testNoDiffAttributeCannotHideAddedTerm(): void
    {
        file_put_contents($this->repo . '/.gitattributes', "*.php -diff\n");
        file_put_contents($this->repo . '/src/A.php', "<?php\n// drachenfunke\n");

        [$code, $json] = $this->check();

        self::assertSame(1, $code);
        self::assertContains('forbidden term "drachenfunke" in src/A.php', $json['violations']);
    }

    public function testNulByteInTrackedFileCannotHideAddedTerm(): void
    {
        file_put_contents($this->repo . '/src/A.php', "<?php\n// drachenfunke\n\0\n");

        [$code, $json] = $this->check();

        self::assertSame(1, $code);
        self::assertContains('forbidden term "drachenfunke" in src/A.php', $json['violations']);
    }

    public function testMnemonicPrefixConfigCannotHideProtectedPath(): void
    {
        $this->git('config diff.mnemonicPrefix true');
        file_put_contents($this->repo . '/composer.json', "{\"a\":1}\n");

        [$code, $json] = $this->check();

        self::assertSame(1, $code);
        self::assertSame(['path not allowed: composer.json'], $json['violations']);
    }

    public function testCommittedChangeIsCaughtWithBase(): void
    {
        $base = $this->head();
        file_put_contents($this->repo . '/src/A.php', "<?php\n// drachenfunke\n");
        $this->git('add -A');
        $this->git('-c user.name=t -c user.email=t@example.com commit -q -m sneaky');

        [$code, $json] = $this->check($base);

        self::assertSame(1, $code);
        self::assertContains('HEAD moved during session', $json['violations']);
        self::assertContains('forbidden term "drachenfunke" in src/A.php', $json['violations']);
    }

    public function testBaseEqualToHeadPasses(): void
    {
        file_put_contents($this->repo . '/src/A.php', "<?php\n\$x = 1;\n");

        [$code] = $this->check($this->head());

        self::assertSame(0, $code);
    }

    public function testTermInNewFilePathFails(): void
    {
        mkdir($this->repo . '/docs');
        file_put_contents($this->repo . '/docs/drachenfunke-service.md', "notes\n");

        [$code, $json] = $this->check();

        self::assertSame(1, $code);
        self::assertSame(['forbidden term "drachenfunke" in path docs/drachenfunke-service.md'], $json['violations']);
    }

    public function testUntrackedSymlinkFails(): void
    {
        if (!@symlink($this->repo . '/src/A.php', $this->repo . '/link.php')) {
            self::markTestSkipped('symlinks unavailable');
        }

        [$code, $json] = $this->check();

        self::assertSame(1, $code);
        self::assertContains('symlink not allowed: link.php', $json['violations']);
    }

    private function stageEmbeddedRepo(): void
    {
        $sub = $this->repo . '/vsub';
        mkdir($sub);
        file_put_contents($sub . '/f.txt', "x\n");
        $cmd = 'git -C ' . escapeshellarg($sub);
        exec($cmd . ' init -q 2>&1');
        exec($cmd . ' add -A 2>&1');
        exec($cmd . ' -c user.name=t -c user.email=t@example.com commit -q -m i 2>&1');
        $this->git('add vsub');
    }

    public function testStagedSubmoduleHiddenByIgnoreSubmodulesConfigFails(): void
    {
        $this->git('config diff.ignoreSubmodules all');
        $this->stageEmbeddedRepo();

        [$code, $json] = $this->check();

        self::assertSame(1, $code);
        self::assertContains('submodule not allowed: vsub', $json['violations']);
    }

    public function testStagedSubmoduleHiddenBySubmoduleLogConfigFails(): void
    {
        $this->git('config diff.submodule log');
        $this->stageEmbeddedRepo();

        [$code, $json] = $this->check();

        self::assertSame(1, $code);
        self::assertContains('submodule not allowed: vsub', $json['violations']);
    }

    public function testCacheinfoGitlinkWithoutWorkingDirectoryFails(): void
    {
        $this->git('update-index --add --cacheinfo 160000,' . $this->head() . ',ghost');

        [$code, $json] = $this->check();

        self::assertSame(1, $code);
        self::assertContains('submodule not allowed: ghost', $json['violations']);
    }

    public function testExcludesFileCannotHideUntrackedContent(): void
    {
        file_put_contents($this->root . '/ignore', "*.php\n");
        $this->git('config core.excludesFile ' . escapeshellarg($this->root . '/ignore'));
        file_put_contents($this->repo . '/src/B.php', "<?php\n// drachenfunke\n");

        [$code, $json] = $this->check();

        self::assertSame(1, $code);
        self::assertContains('forbidden term "drachenfunke" in src/B.php', $json['violations']);
    }
}
