<?php

declare(strict_types=1);

namespace App\Tests\Agent;

use App\Agent\PrDescriptionAgent;
use App\Log\TokenTracker;
use App\Orchestration\PrSummaryInput;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use RuntimeException;
use Symfony\AI\Agent\AgentInterface;
use Symfony\AI\Agent\Execution\Execution;
use Symfony\AI\Agent\Execution\Update\Result;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Message\UserMessage;
use Symfony\AI\Platform\Result\ResultInterface;
use Symfony\AI\Platform\Result\TextResult;

final class PrDescriptionAgentTest extends TestCase
{
    public function testReturnsTrimmedContent(): void
    {
        $agent = $this->agent(new TextResult("  Bumped symfony.\n"));

        self::assertSame('Bumped symfony.', $agent->summarize($this->input()));
    }

    public function testReturnsNullWhenAgentThrows(): void
    {
        self::assertNull($this->agent(new RuntimeException('boom'))->summarize($this->input()));
    }

    public function testReturnsNullOnEmptyContent(): void
    {
        self::assertNull($this->agent(new TextResult("  \n"))->summarize($this->input()));
    }

    private function input(): PrSummaryInput
    {
        return new PrSummaryInput('x', [], [], [], null, null, null);
    }

    private function agent(ResultInterface|RuntimeException $outcome): PrDescriptionAgent
    {
        $stub = new class ($outcome) implements AgentInterface {
            public function __construct(private readonly ResultInterface|RuntimeException $outcome)
            {
            }

            public function getName(): string
            {
                return 'stub';
            }

            public function call(string|MessageBag|UserMessage $input, array $options = []): Execution
            {
                if ($this->outcome instanceof RuntimeException) {
                    throw $this->outcome;
                }

                $outcome = $this->outcome;

                return new Execution(static function () use ($outcome) {
                    yield new Result($outcome);
                });
            }
        };

        return new PrDescriptionAgent($stub, dirname(__DIR__, 2), new TokenTracker(), new NullLogger());
    }
}
