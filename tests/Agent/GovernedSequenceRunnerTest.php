<?php

/**
 * This file is part of the Milpa framework.
 *
 * (c) Rodrigo Vicente - TeamX Agency — https://teamx.agency <hola@teamx.agency>
 *
 * @license Apache-2.0
 *
 * @link    https://github.com/getmilpa/app-runtime
 */

declare(strict_types=1);

namespace Milpa\AppRuntime\Tests\Agent;

use Milpa\AppRuntime\Agent\{GovernedSequenceRunner, GovernedExecutor, SequenceStep, StepStatus};
use PHPUnit\Framework\TestCase;

final class GovernedSequenceRunnerTest extends TestCase
{
    public function testItRunsEveryStepInOrderThroughTheExecutor(): void
    {
        $seen = [];
        $executor = new class ($seen) implements GovernedExecutor {
            /** @param list<string> $seen */
            public function __construct(public array &$seen)
            {
            }
            public function callTool(string $operation, array $arguments): mixed
            {
                $this->seen[] = $operation;
                return ['ok' => true, 'op' => $operation];
            }
        };

        $result = (new GovernedSequenceRunner())->run([
            new SequenceStep('a', []),
            new SequenceStep('b', ['x' => 1]),
            new SequenceStep('c', []),
        ], $executor);

        self::assertSame(['a', 'b', 'c'], $executor->seen, 'steps run in declared order');
        self::assertTrue($result->completed());
        self::assertSame(3, $result->executedCount());
        self::assertSame(StepStatus::Executed, $result->outcomes[1]->status);
        self::assertSame(['ok' => true, 'op' => 'b'], $result->outcomes[1]->result);
    }

    public function testItStopsFailClosedAtARefusedStep(): void
    {
        $seen = [];
        $executor = new class ($seen) implements \Milpa\AppRuntime\Agent\GovernedExecutor {
            /** @param list<string> $seen */
            public function __construct(public array &$seen)
            {
            }
            public function callTool(string $operation, array $arguments): mixed
            {
                $this->seen[] = $operation;
                if ($operation === 'b') {
                    throw new \Milpa\ToolRuntime\Gate\ToolCallRefused('needs your authorization');
                }
                return ['ok' => true];
            }
        };

        $result = (new \Milpa\AppRuntime\Agent\GovernedSequenceRunner())->run([
            new \Milpa\AppRuntime\Agent\SequenceStep('a', []),
            new \Milpa\AppRuntime\Agent\SequenceStep('b', []),
            new \Milpa\AppRuntime\Agent\SequenceStep('c', []),
        ], $executor);

        self::assertSame(['a', 'b'], $executor->seen, 'c must never be attempted after b is refused');
        self::assertFalse($result->completed());
        self::assertSame(1, $result->executedCount());
        self::assertSame(\Milpa\AppRuntime\Agent\StepStatus::Executed, $result->outcomes[0]->status);
        self::assertSame(\Milpa\AppRuntime\Agent\StepStatus::Paused, $result->outcomes[1]->status);
        self::assertSame('needs your authorization', $result->outcomes[1]->reason);
        self::assertSame(\Milpa\AppRuntime\Agent\StepStatus::NotStarted, $result->outcomes[2]->status);
    }

    public function testItStopsAtAReturnedConsentFrontierWithoutThrowing(): void
    {
        // ConsentBridge signals a consent frontier TWO ways: a thrown ToolCallRefused
        // (the session gate, covered above) and a non-throwing RETURN of a
        // requires_confirmation/confirm_token sentinel (the tool-runtime token gate, reachable in
        // AutonomyMode Auto/Acknowledge, a confirming channel, or a non-Operation tool). This must
        // be treated exactly like the thrown frontier: Paused, stop, nothing after it starts.
        $seen = [];
        $executor = new class ($seen) implements GovernedExecutor {
            /** @param list<string> $seen */
            public function __construct(public array &$seen)
            {
            }
            public function callTool(string $operation, array $arguments): mixed
            {
                $this->seen[] = $operation;
                if ($operation === 'b') {
                    return ['requires_confirmation' => true, 'confirm_token' => 'tok'];
                }
                return ['ok' => true];
            }
        };

        $result = (new GovernedSequenceRunner())->run([
            new SequenceStep('a', []),
            new SequenceStep('b', []),
            new SequenceStep('c', []),
        ], $executor);

        self::assertSame(['a', 'b'], $executor->seen, 'c must never be attempted after b returns the token-gate frontier');
        self::assertFalse($result->completed());
        self::assertSame(1, $result->executedCount());
        self::assertSame(StepStatus::Executed, $result->outcomes[0]->status);
        self::assertSame(StepStatus::Paused, $result->outcomes[1]->status, 'a non-throwing requires_confirmation return is a frontier too');
        self::assertSame('requires confirmation', $result->outcomes[1]->reason);
        self::assertSame(StepStatus::NotStarted, $result->outcomes[2]->status);
    }

    public function testItUsesTheSentinelsMessageAsTheReasonWhenPresent(): void
    {
        $executor = new class () implements GovernedExecutor {
            public function callTool(string $operation, array $arguments): mixed
            {
                return ['requires_confirmation' => true, 'confirm_token' => 'tok', 'message' => 'confirm the telegram send'];
            }
        };

        $result = (new GovernedSequenceRunner())->run([
            new SequenceStep('a', []),
        ], $executor);

        self::assertSame(StepStatus::Paused, $result->outcomes[0]->status);
        self::assertSame('confirm the telegram send', $result->outcomes[0]->reason);
    }

    public function testEmptySequenceIsVacuouslyCompleteAndTouchesNoExecutor(): void
    {
        $executor = new class () implements GovernedExecutor {
            public function callTool(string $operation, array $arguments): mixed
            {
                throw new \LogicException('an empty sequence must never call the executor');
            }
        };

        $result = (new GovernedSequenceRunner())->run([], $executor);

        self::assertTrue($result->completed());
        self::assertSame(0, $result->executedCount());
        self::assertSame([], $result->outcomes);
    }

    public function testANonRefusalFailureStopsTheSequenceOrderedNotAtomic(): void
    {
        $seen = [];
        $executor = new class ($seen) implements GovernedExecutor {
            /** @param list<string> $seen */
            public function __construct(public array &$seen)
            {
            }
            public function callTool(string $operation, array $arguments): mixed
            {
                $this->seen[] = $operation;
                if ($operation === 'b') {
                    throw new \RuntimeException('boom');
                }
                return ['ok' => true];
            }
        };

        $result = (new GovernedSequenceRunner())->run([
            new SequenceStep('a', []),
            new SequenceStep('b', []),
            new SequenceStep('c', []),
        ], $executor);

        self::assertSame(['a', 'b'], $executor->seen, 'c must never be attempted after b fails');
        self::assertFalse($result->completed());
        self::assertSame(1, $result->executedCount());
        self::assertSame(StepStatus::Executed, $result->outcomes[0]->status);
        self::assertSame(StepStatus::Failed, $result->outcomes[1]->status);
        self::assertSame('boom', $result->outcomes[1]->reason);
        self::assertSame(StepStatus::NotStarted, $result->outcomes[2]->status);
    }


    /**
     * An UNJUDGEABLE refusal (greenhouse decisions/0078) is a hard deny, not a consent frontier: no
     * human can answer it, so it must never be recorded as Paused — a pause would be persisted as
     * something waiting on a human who cannot exist (greenhouse decisions/0079, H-DENY-1). The step
     * is Denied, the sequence stops, nothing after it starts, and the reason keeps its marker.
     */
    public function testAnUnjudgeableRefusalDeniesTheStepInsteadOfPausingIt(): void
    {
        $seen = [];
        $executor = new class ($seen) implements \Milpa\AppRuntime\Agent\GovernedExecutor {
            /** @param list<string> $seen */
            public function __construct(public array &$seen)
            {
            }
            public function callTool(string $operation, array $arguments): mixed
            {
                $this->seen[] = $operation;
                if ($operation === 'b') {
                    throw new \Milpa\ToolRuntime\Gate\ToolCallRefused(
                        \Milpa\AppRuntime\Agent\SessionToolGate::UNJUDGEABLE
                        . ': «b» resolves to no Operation of this app and no producer states its effect.',
                    );
                }
                return ['ok' => true];
            }
        };

        $result = (new \Milpa\AppRuntime\Agent\GovernedSequenceRunner())->run([
            new \Milpa\AppRuntime\Agent\SequenceStep('a', []),
            new \Milpa\AppRuntime\Agent\SequenceStep('b', []),
            new \Milpa\AppRuntime\Agent\SequenceStep('c', []),
        ], $executor);

        self::assertSame(['a', 'b'], $executor->seen, 'c must never be attempted after b is denied');
        self::assertFalse($result->completed());
        self::assertSame(1, $result->executedCount());
        self::assertSame(\Milpa\AppRuntime\Agent\StepStatus::Executed, $result->outcomes[0]->status);
        self::assertSame(\Milpa\AppRuntime\Agent\StepStatus::Denied, $result->outcomes[1]->status);
        self::assertStringContainsString(\Milpa\AppRuntime\Agent\SessionToolGate::UNJUDGEABLE, (string) $result->outcomes[1]->reason);
        self::assertSame(\Milpa\AppRuntime\Agent\StepStatus::NotStarted, $result->outcomes[2]->status);
        self::assertNull($result->pausedCursor([
            new \Milpa\AppRuntime\Agent\SequenceStep('a', []),
            new \Milpa\AppRuntime\Agent\SequenceStep('b', []),
            new \Milpa\AppRuntime\Agent\SequenceStep('c', []),
        ]), 'a denied sequence has nothing to resume');
    }

    /**
     * COUNTER-CONTROL: the verdict moves with the MARKER, not with the tool. The same refusal on the
     * same step without the marker is an ordinary consent frontier and stays Paused (resumable).
     */
    public function testTheSameRefusalWithoutTheMarkerIsStillAPause(): void
    {
        $executor = new class () implements \Milpa\AppRuntime\Agent\GovernedExecutor {
            public function callTool(string $operation, array $arguments): mixed
            {
                if ($operation === 'b') {
                    throw new \Milpa\ToolRuntime\Gate\ToolCallRefused(
                        '«b» resolves to no Operation of this app and no producer states its effect.',
                    );
                }
                return ['ok' => true];
            }
        };

        $steps = [
            new \Milpa\AppRuntime\Agent\SequenceStep('a', []),
            new \Milpa\AppRuntime\Agent\SequenceStep('b', []),
        ];
        $result = (new \Milpa\AppRuntime\Agent\GovernedSequenceRunner())->run($steps, $executor);

        self::assertSame(\Milpa\AppRuntime\Agent\StepStatus::Paused, $result->outcomes[1]->status);
        self::assertNotNull($result->pausedCursor($steps));
    }
}
