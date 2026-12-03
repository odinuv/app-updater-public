<?php

declare(strict_types=1);

namespace App\Tests\Step;

use App\Agent\CodeFixerAgent;
use App\Log\RunReport;
use App\Log\TokenTracker;
use App\Step\RoadrunnerStep;
use App\Step\StepResult;
use App\Step\StepStatus;
use App\Support\EphemeralBuildRetry;
use App\Support\ShellRunner;
use App\Support\StaleBaselinePruner;
use App\Support\TargetVersions;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use ReflectionClass;
use Symfony\AI\Agent\AgentInterface;
use Symfony\AI\Agent\Execution\Execution;
use Symfony\AI\Agent\Execution\Update\Result;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Message\UserMessage;
use Symfony\AI\Platform\Result\TextResult;

/** RoadrunnerStep's guard-and-retry loop around the model's Dockerfile migration. */
final class RoadrunnerStepMigrationTest extends TestCase
{
    private ?object $model = null;

    /** @return list<string> user messages the stub model received */
    private function prompts(): array
    {
        $prompts = $this->model !== null && property_exists($this->model, 'prompts') ? $this->model->prompts : [];
        self::assertIsArray($prompts);

        return array_values(array_filter($prompts, 'is_string'));
    }

    private function fixture(string $name): string
    {
        return (string) file_get_contents(__DIR__ . '/fixtures/roadrunner-' . $name . '.Dockerfile');
    }

    /** @param list<string> $answers returned in order */
    private function migrate(array $answers, int &$attempts): string|StepResult
    {
        $model = new class ($answers) implements AgentInterface {
            /** @var list<string> user messages received */
            public array $prompts = [];

            /** @param list<string> $answers */
            public function __construct(private array $answers)
            {
            }

            public function getName(): string
            {
                return 'stub';
            }

            public function call(string|MessageBag|UserMessage $input, array $options = []): Execution
            {
                $this->prompts[] = $input instanceof MessageBag ? (string) $input->getUserMessage()?->asText() : '';
                $answer          = (string) array_shift($this->answers);

                return new Execution(static function () use ($answer) {
                    yield new Result(new TextResult($answer));
                });
            }
        };
        $this->model = $model;
        $agent       = new CodeFixerAgent($model, $model, new TokenTracker(), dirname(__DIR__, 2));

        $shell = new ShellRunner(new NullLogger());
        $retry = new EphemeralBuildRetry(
            $shell,
            new NullLogger(),
            dirname(__DIR__, 2),
            new RunReport(),
            new StaleBaselinePruner($shell),
        );
        $step  = new RoadrunnerStep($shell, new NullLogger(), $retry, $agent, new TargetVersions(dirname(__DIR__, 2)));
        $class = new ReflectionClass(RoadrunnerStep::class);

        $skeleton = 'FROM ghcr.io/roadrunner-server/roadrunner:2025.1.3 AS roadrunner';
        $result   = $class->getMethod('migrateDockerfile')->invokeArgs(
            $step,
            [$this->fixture('apache'), $skeleton, '', &$attempts],
        );
        self::assertTrue(is_string($result) || $result instanceof StepResult);

        return $result;
    }

    public function testRetriesWithTheGuardsFeedbackUntilAccepted(): void
    {
        $attempts = 0;
        $result   = $this->migrate([$this->fixture('broken'), $this->fixture('migrated')], $attempts);

        self::assertSame($this->fixture('migrated'), $result);
        self::assertSame(2, $attempts);
        self::assertStringContainsString('Apache leftovers', $this->prompts()[1] ?? '');
    }

    public function testGivesUpAfterMaxAttempts(): void
    {
        $attempts = 0;
        $result   = $this->migrate(array_fill(0, 3, $this->fixture('broken')), $attempts);

        self::assertInstanceOf(StepResult::class, $result);
        self::assertSame(StepStatus::BuildFailed, $result->status);
        self::assertStringContainsString('DOCKERFILE_MIGRATION_FAILED', $result->message);
        self::assertSame(3, $attempts);
    }
}
