<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Support\ShellRunner;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class ShellRunnerTest extends TestCase
{
    private string $tmpDir = '';

    protected function tearDown(): void
    {
        if ($this->tmpDir !== '' && is_dir($this->tmpDir)) {
            // Recursive cleanup — the repo has nested dirs and a .git directory.
            exec(sprintf('rm -rf %s', escapeshellarg($this->tmpDir)));
        }
        parent::tearDown();
    }

    private function git(string $dir, string $args): void
    {
        exec(sprintf('cd %s && git %s 2>&1', escapeshellarg($dir), $args));
    }

    private function initRepo(): string
    {
        // Create the temp repo under the project dir (var/) rather than the system temp.
        $base = str_replace('\\', '/', dirname(__DIR__, 2)) . '/var/test-tmp';
        @mkdir($base, 0777, true);
        $dir = $base . '/srt-' . bin2hex(random_bytes(6));
        mkdir($dir, 0777, true);
        $this->git($dir, 'init -q');
        $this->git($dir, 'config user.name test');
        $this->git($dir, 'config user.email test@test.test');
        $this->git($dir, 'config commit.gpgsign false');
        return $dir;
    }

    /**
     * Regression: when workDir is a subdirectory of the repo, getChangedFiles must return
     * paths relative to workDir (so a later `git add` from workDir matches), not relative to
     * the repo root. This is the monorepo-library case.
     */
    public function testChangedFilesAreRelativeToSubdirWorkDir(): void
    {
        $repo = $this->initRepo();
        $this->tmpDir = $repo;

        mkdir($repo . '/libs/foo', 0777, true);
        file_put_contents($repo . '/libs/foo/composer.json', "{\"v\":1}\n");
        $this->git($repo, 'add -A');
        $this->git($repo, 'commit -q -m init');

        // Modify the tracked file and add an untracked one, both inside the subdir.
        file_put_contents($repo . '/libs/foo/composer.json', "{\"v\":2}\n");
        file_put_contents($repo . '/libs/foo/extra.txt', "new\n");

        $changed = (new ShellRunner(new NullLogger()))->getChangedFiles($repo . '/libs/foo');

        sort($changed);
        self::assertSame(['composer.json', 'extra.txt'], $changed);
    }

    public function testChangedFilesAtRepoRootAreUnaffected(): void
    {
        $repo = $this->initRepo();
        $this->tmpDir = $repo;

        file_put_contents($repo . '/composer.json', "{\"v\":1}\n");
        $this->git($repo, 'add -A');
        $this->git($repo, 'commit -q -m init');

        file_put_contents($repo . '/composer.json', "{\"v\":2}\n");

        $changed = (new ShellRunner(new NullLogger()))->getChangedFiles($repo);

        self::assertSame(['composer.json'], $changed);
    }
}
