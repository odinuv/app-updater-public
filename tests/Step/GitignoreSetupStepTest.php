<?php

declare(strict_types=1);

namespace App\Tests\Step;

use App\Step\GitignoreSetupStep;
use App\Step\StepContext;
use App\Step\StepStatus;
use App\Support\ShellRunner;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class GitignoreSetupStepTest extends TestCase
{
    private string $tmpDir = '';

    protected function tearDown(): void
    {
        if ($this->tmpDir !== '' && is_dir($this->tmpDir)) {
            foreach ((array) glob($this->tmpDir . '/*') as $f) {
                if (is_string($f)) {
                    @unlink($f);
                }
            }
            @rmdir($this->tmpDir);
        }
        parent::tearDown();
    }

    private function step(): GitignoreSetupStep
    {
        return new GitignoreSetupStep(new ShellRunner(new NullLogger()), new NullLogger());
    }

    public function testAddsBlockToEmptyGitignore(): void
    {
        $result = $this->step()->buildGitignore('');
        self::assertStringContainsString('config/reference.php', $result);
        self::assertStringContainsString('# generated artifacts', $result);
    }

    public function testPreservesExistingContent(): void
    {
        $result = $this->step()->buildGitignore("/var/\n/vendor/\n");
        self::assertStringContainsString('/var/', $result);
        self::assertStringContainsString('/vendor/', $result);
        self::assertStringContainsString('config/reference.php', $result);
    }

    public function testIsIdempotent(): void
    {
        $once = $this->step()->buildGitignore("/var/\n");
        $twice = $this->step()->buildGitignore($once);
        self::assertSame($once, $twice);
    }

    public function testSkipsForLibrary(): void
    {
        $this->tmpDir = sys_get_temp_dir() . '/gis-' . bin2hex(random_bytes(6));
        mkdir($this->tmpDir, 0777, true);
        file_put_contents($this->tmpDir . '/.gitignore', "/vendor/\n");

        $ctx = new StepContext($this->tmpDir, 'composer', 'composer ci', '8.4', isLibrary: true);
        $result = $this->step()->run($ctx);

        self::assertSame(StepStatus::NothingToDo, $result->status);
        // The application-only artifact must NOT be added to a library's .gitignore.
        self::assertSame("/vendor/\n", file_get_contents($this->tmpDir . '/.gitignore'));
    }
}
