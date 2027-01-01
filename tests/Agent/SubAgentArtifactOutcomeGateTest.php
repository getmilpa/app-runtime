<?php

/**
 * This file is part of milpa/app-runtime — the agent runtime a Milpa app installs, not copies.
 *
 * (c) Rodrigo Vicente - TeamX Agency — https://teamx.agency <hola@teamx.agency>
 *
 * @license Apache-2.0
 *
 * @link    https://github.com/getmilpa/app-runtime
 */

declare(strict_types=1);

namespace Milpa\AppRuntime\Tests\Agent;

use Milpa\Agent\AutonomyMode;
use Milpa\Agent\PendingQuestion;
use Milpa\Agent\SessionStore;
use Milpa\AiGateway\AgentOrchestrator;
use Milpa\AiGateway\RunEnd;
use Milpa\AppRuntime\Agent\SubAgentSpawner;
use Milpa\AppRuntime\Agent\TreeBudget;
use Milpa\EventStore\InMemoryEventStore;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Artifact validation and retry only run on model-authored answers while tree budget remains.
 * Runtime outcomes (exhaustion, stall, context pause, blocked, failed) must never trigger a
 * discrepancy retry or falsely report artifact delivery.
 */
#[CoversClass(SubAgentSpawner::class)]
final class SubAgentArtifactOutcomeGateTest extends TestCase
{
    private SessionStore $store;

    protected function setUp(): void
    {
        $this->store = new SessionStore(new InMemoryEventStore());
        $this->store->start('parent', 'the big task', AutonomyMode::Auto);
    }

    /** @return iterable<string, array{RunEnd, string, bool}> */
    public static function runtimeTerminations(): iterable
    {
        yield 'steps_exhausted' => [RunEnd::StepsExhausted, AgentOrchestrator::STEPS_EXHAUSTED, true];
        yield 'progress_stalled' => [RunEnd::ProgressStalled, AgentOrchestrator::PROGRESS_STALLED, false];
        yield 'context_budget_exhausted' => [RunEnd::ContextBudgetExhausted, AgentOrchestrator::CONTEXT_BUDGET_EXHAUSTED, false];
        yield 'blocked' => [RunEnd::Blocked, 'the child session could not be opened', false];
        yield 'failed' => [RunEnd::Failed, 'provider failed', false];
    }

    #[DataProvider('runtimeTerminations')]
    public function testRuntimeTerminationWithArtifactContractSkipsRetryAndFailsHonestly(
        RunEnd $end,
        string $answer,
        bool $expectExhausted,
    ): void {
        $calls = 0;
        $spawner = new SubAgentSpawner(
            $this->store,
            'parent',
            function (string $brief, string $childId) use (&$calls, $end, $answer): array {
                ++$calls;
                $this->store->recordToolCall($childId, 'plugins_list', [], 'ok', true, false);

                return ['answer' => $answer, 'steps' => 4, 'termination' => $end->value];
            },
            new TreeBudget(20),
        );

        $report = $spawner->spawn(['brief' => 'inspect the codebase', 'produces' => 'findings']);

        self::assertSame(1, $calls, 'a runtime outcome must never trigger an artifact retry');
        self::assertFalse($report['ok']);
        self::assertSame('findings', $report['artifact_failed']);
        self::assertArrayNotHasKey('artifact', $report);
        self::assertArrayNotHasKey('artifact_retried', $report);
        self::assertIsString($report['error']);
        self::assertStringContainsString('findings', $report['error']);
        self::assertStringNotContainsString('even after being told what was missing', $report['error']);

        if ($expectExhausted) {
            self::assertTrue($report['exhausted'] ?? false);
            self::assertSame('El sub-agente se quedó sin pasos antes de terminar.', $report['report']);
        } else {
            self::assertArrayNotHasKey('exhausted', $report);
            self::assertSame($answer, $report['report']);
        }

        $child = $this->store->load((string) $report['sub_session']);
        self::assertNotNull($child);
        self::assertSame(['user', 'tool'], array_column($child->turns, 'role'), 'no assistant turn and no discrepancy retry turn');
    }

    public function testNonContractStepsExhaustedPreservesExistingReportShape(): void
    {
        $calls = 0;
        $spawner = new SubAgentSpawner(
            $this->store,
            'parent',
            static function () use (&$calls): array {
                ++$calls;

                return [
                    'answer' => AgentOrchestrator::STEPS_EXHAUSTED,
                    'steps' => 6,
                    'termination' => RunEnd::StepsExhausted->value,
                ];
            },
            new TreeBudget(20),
        );

        $report = $spawner->spawn(['brief' => 'look around']);

        self::assertSame(1, $calls);
        self::assertTrue($report['ok']);
        self::assertTrue($report['exhausted'] ?? false);
        self::assertSame('El sub-agente se quedó sin pasos antes de terminar.', $report['report']);
        self::assertArrayNotHasKey('artifact_failed', $report);
        self::assertArrayNotHasKey('artifact_retried', $report);
    }

    public function testModelAuthoredDiscrepancySkipsRetryWhenTreeBudgetHasZeroStepsRemaining(): void
    {
        $calls = 0;
        $budget = new TreeBudget(total: 3, minimoPorHijo: 3);
        $spawner = new SubAgentSpawner(
            $this->store,
            'parent',
            function (string $brief, string $childId) use (&$calls): array {
                ++$calls;
                $this->store->recordToolCall($childId, 'plugins_list', [], 'ok', true, false);

                return [
                    'answer' => 'I checked the files and wrote prose instead of JSON.',
                    'steps' => 3,
                    'termination' => RunEnd::FinalAnswer->value,
                ];
            },
            $budget,
        );

        $report = $spawner->spawn(['brief' => 'make a plan', 'produces' => 'plan']);

        self::assertSame(0, $budget->restante());
        self::assertSame(1, $calls, 'must not launch a zero-step retry when tree budget is exhausted');
        self::assertFalse($report['ok']);
        self::assertSame('plan', $report['artifact_failed']);
        self::assertArrayNotHasKey('artifact', $report);
        self::assertArrayNotHasKey('artifact_retried', $report);
        self::assertStringNotContainsString('even after being told what was missing', (string) $report['error']);
        self::assertSame('I checked the files and wrote prose instead of JSON.', $report['report']);

        $child = $this->store->load((string) $report['sub_session']);
        self::assertNotNull($child);
        self::assertSame(['user', 'tool', 'assistant'], array_column($child->turns, 'role'), 'no discrepancy turn appended when retry skipped');
    }

    public function testModelAuthoredDiscrepancyStillRetriesWhileTreeBudgetRemains(): void
    {
        $calls = 0;
        $budget = new TreeBudget(total: 4, minimoPorHijo: 3);
        $spawner = new SubAgentSpawner(
            $this->store,
            'parent',
            function (string $brief, string $childId) use (&$calls): array {
                ++$calls;
                $this->store->recordToolCall($childId, 'plugins_list', [], 'ok', true, false);

                return $calls === 1
                    ? ['answer' => 'prose first', 'steps' => 3, 'termination' => RunEnd::FinalAnswer->value]
                    : ['answer' => '{"goal":"done","steps":[{"what":"verify"}]}', 'steps' => 1, 'termination' => RunEnd::FinalAnswer->value];
            },
            $budget,
        );

        $report = $spawner->spawn(['brief' => 'make a plan', 'produces' => 'plan']);

        self::assertSame(2, $calls);
        self::assertTrue($report['ok']);
        self::assertTrue($report['artifact_retried']);
        self::assertSame('done', $report['artifact']['payload']['goal']);
        self::assertSame(4, $report['steps']);
        self::assertSame(0, $budget->restante());
    }

    public function testRetryEndingInStepsExhaustedReportsHonestFailure(): void
    {
        $calls = 0;
        $spawner = new SubAgentSpawner(
            $this->store,
            'parent',
            function (string $brief, string $childId) use (&$calls): array {
                ++$calls;
                $this->store->recordToolCall($childId, 'plugins_list', [], 'ok', true, false);

                return $calls === 1
                    ? ['answer' => 'prose on first try', 'steps' => 2, 'termination' => RunEnd::FinalAnswer->value]
                    : ['answer' => AgentOrchestrator::STEPS_EXHAUSTED, 'steps' => 2, 'termination' => RunEnd::StepsExhausted->value];
            },
            new TreeBudget(10),
        );

        $report = $spawner->spawn(['brief' => 'make a plan', 'produces' => 'plan']);

        self::assertSame(2, $calls);
        self::assertFalse($report['ok']);
        self::assertTrue($report['artifact_retried']);
        self::assertTrue($report['exhausted'] ?? false);
        self::assertSame('plan', $report['artifact_failed']);
        self::assertArrayNotHasKey('artifact', $report);
        self::assertSame('El sub-agente se quedó sin pasos antes de terminar.', $report['report']);
        self::assertSame(4, $report['steps']);
    }

    public function testHollowScoutRetryEndingInRuntimeTerminationIsNeverMarkedOk(): void
    {
        $calls = 0;
        $spawner = new SubAgentSpawner(
            $this->store,
            'parent',
            static function () use (&$calls): array {
                ++$calls;

                return $calls === 1
                    ? ['answer' => '{"findings":[]}', 'steps' => 1, 'termination' => RunEnd::FinalAnswer->value]
                    : ['answer' => '{"findings":[]}', 'steps' => 2, 'termination' => RunEnd::StepsExhausted->value];
            },
            new TreeBudget(10),
        );

        $report = $spawner->spawn(['brief' => 'audit files', 'produces' => 'findings']);

        self::assertSame(2, $calls);
        self::assertFalse($report['ok']);
        self::assertTrue($report['artifact_retried']);
        self::assertTrue($report['exhausted'] ?? false);
        self::assertSame('findings', $report['artifact_failed']);
        self::assertArrayNotHasKey('artifact', $report);
        self::assertArrayNotHasKey('hollow', $report);
    }

    public function testChildPausedWithConfirmationRequiredTerminationStillReportsWaiting(): void
    {
        $calls = 0;
        $spawner = new SubAgentSpawner(
            $this->store,
            'parent',
            function (string $brief, string $childId) use (&$calls): array {
                ++$calls;
                $this->store->ask($childId, new PendingQuestion('perm:make', 'Allow make?', ['yes', 'no'], '{}'));

                return [
                    'answer' => 'Allow make?',
                    'steps' => 1,
                    'termination' => RunEnd::ConfirmationRequired->value,
                ];
            },
            new TreeBudget(10),
        );

        $report = $spawner->spawn(['brief' => 'audit files', 'produces' => 'findings']);

        self::assertSame(1, $calls);
        self::assertFalse($report['ok']);
        self::assertTrue($report['paused']);
        self::assertSame('Allow make?', $report['question']);
        self::assertArrayNotHasKey('artifact_failed', $report);
        self::assertArrayNotHasKey('artifact_retried', $report);
    }

    /** @return iterable<string, array{array{answer: string, steps: int, termination?: string|null}}> */
    public static function sentinelWithoutTermination(): iterable
    {
        yield 'omitted termination' => [['answer' => AgentOrchestrator::STEPS_EXHAUSTED, 'steps' => 5]];
        yield 'null termination' => [['answer' => AgentOrchestrator::STEPS_EXHAUSTED, 'steps' => 5, 'termination' => null]];
    }

    /** @param array{answer: string, steps: int, termination?: string|null} $run */
    #[DataProvider('sentinelWithoutTermination')]
    public function testStepsExhaustedSentinelWithoutTerminationSkipsRetryAndAssistantTurn(array $run): void
    {
        $calls = 0;
        $spawner = new SubAgentSpawner(
            $this->store,
            'parent',
            function (string $brief, string $childId) use (&$calls, $run): array {
                ++$calls;
                $this->store->recordToolCall($childId, 'plugins_list', [], 'ok', true, false);

                return $run;
            },
            new TreeBudget(20),
        );

        $report = $spawner->spawn(['brief' => 'audit files', 'produces' => 'findings']);

        self::assertSame(1, $calls, 'STEPS_EXHAUSTED sentinel without termination must never trigger retry');
        self::assertFalse($report['ok']);
        self::assertTrue($report['exhausted'] ?? false);
        self::assertSame('findings', $report['artifact_failed']);
        self::assertSame('El sub-agente se quedó sin pasos antes de terminar.', $report['report']);
        self::assertArrayNotHasKey('artifact_retried', $report);
        self::assertStringContainsString('steps_exhausted', (string) $report['error']);

        $child = $this->store->load((string) $report['sub_session']);
        self::assertNotNull($child);
        self::assertSame(['user', 'tool'], array_column($child->turns, 'role'), 'sentinel must not enter assistant turns');
    }

    public function testStepsExhaustedSentinelWithoutTerminationWithZeroRemainingBudgetReportsStepsExhausted(): void
    {
        $calls = 0;
        $budget = new TreeBudget(total: 3, minimoPorHijo: 3);
        $spawner = new SubAgentSpawner(
            $this->store,
            'parent',
            function (string $brief, string $childId) use (&$calls): array {
                ++$calls;
                $this->store->recordToolCall($childId, 'plugins_list', [], 'ok', true, false);

                return ['answer' => AgentOrchestrator::STEPS_EXHAUSTED, 'steps' => 3];
            },
            $budget,
        );

        $report = $spawner->spawn(['brief' => 'audit files', 'produces' => 'findings']);

        self::assertSame(0, $budget->restante());
        self::assertSame(1, $calls);
        self::assertFalse($report['ok']);
        self::assertTrue($report['exhausted'] ?? false);
        self::assertSame('findings', $report['artifact_failed']);
        self::assertArrayNotHasKey('artifact_retried', $report);
        self::assertStringContainsString('steps_exhausted', (string) $report['error']);
        self::assertStringNotContainsString('no tree budget remained', (string) $report['error']);
    }

    /** @param array{answer: string, steps: int, termination?: string|null} $retryRun */
    #[DataProvider('sentinelWithoutTermination')]
    public function testRetryReturningStepsExhaustedSentinelWithoutTerminationFailsHonestly(array $retryRun): void
    {
        $calls = 0;
        $spawner = new SubAgentSpawner(
            $this->store,
            'parent',
            function (string $brief, string $childId) use (&$calls, $retryRun): array {
                ++$calls;
                $this->store->recordToolCall($childId, 'plugins_list', [], 'ok', true, false);

                return $calls === 1
                    ? ['answer' => 'prose on first try', 'steps' => 2, 'termination' => RunEnd::FinalAnswer->value]
                    : $retryRun;
            },
            new TreeBudget(20),
        );

        $report = $spawner->spawn(['brief' => 'make a plan', 'produces' => 'plan']);

        self::assertSame(2, $calls);
        self::assertFalse($report['ok']);
        self::assertTrue($report['artifact_retried']);
        self::assertTrue($report['exhausted'] ?? false);
        self::assertSame('plan', $report['artifact_failed']);
        self::assertSame('El sub-agente se quedó sin pasos antes de terminar.', $report['report']);
        self::assertStringContainsString('steps_exhausted', (string) $report['error']);

        $child = $this->store->load((string) $report['sub_session']);
        self::assertNotNull($child);
        $assistantTurns = array_values(array_filter(
            $child->turns,
            static fn (array $turn): bool => $turn['role'] === 'assistant',
        ));
        self::assertSame(['prose on first try'], array_column($assistantTurns, 'content'), 'sentinel on retry must not enter assistant turns');
    }

    public function testExplicitFinalAnswerQuotingExhaustionSentinelDoesNotSetExhausted(): void
    {
        $spawner = new SubAgentSpawner(
            $this->store,
            'parent',
            static fn (): array => [
                'answer' => AgentOrchestrator::STEPS_EXHAUSTED,
                'steps' => 1,
                'termination' => RunEnd::FinalAnswer->value,
            ],
        );

        $report = $spawner->spawn(['brief' => 'quote the constant']);

        self::assertTrue($report['ok']);
        self::assertArrayNotHasKey('exhausted', $report, 'explicit final_answer must not be overridden by quoted sentinel text');
        self::assertSame(AgentOrchestrator::STEPS_EXHAUSTED, $report['report']);
    }

    public function testHouseDebtOnInitialRunKeepsAssistantEvidenceAndSkipsArtifactRetry(): void
    {
        $calls = 0;
        $debt = 'HOUSE_DEBT: missing read-only index operation';
        $spawner = new SubAgentSpawner(
            $this->store,
            'parent',
            function (string $brief, string $childId) use (&$calls, $debt): array {
                ++$calls;
                $this->store->recordToolCall($childId, 'plugins_list', [], 'ok', true, false);

                return ['answer' => $debt, 'steps' => 3, 'termination' => RunEnd::HouseDebt->value];
            },
            new TreeBudget(20),
        );

        $report = $spawner->spawn(['brief' => 'audit files', 'produces' => 'findings']);

        self::assertSame(1, $calls, 'house_debt is a terminal declaration, not an artifact format mistake');
        self::assertFalse($report['ok']);
        self::assertSame('findings', $report['artifact_failed']);
        self::assertArrayNotHasKey('artifact', $report);
        self::assertArrayNotHasKey('artifact_retried', $report);
        self::assertSame($debt, $report['report']);
        self::assertStringContainsString('ended (house_debt)', (string) $report['error']);

        $child = $this->store->load((string) $report['sub_session']);
        self::assertNotNull($child);
        self::assertSame(['user', 'tool', 'assistant'], array_column($child->turns, 'role'), 'house_debt remains recorded in the child assistant channel');
    }

    public function testHouseDebtOnRetryKeepsAssistantEvidenceAndFailsArtifactHonestly(): void
    {
        $calls = 0;
        $debt = 'HOUSE_DEBT: cannot inspect target directory without missing tool';
        $spawner = new SubAgentSpawner(
            $this->store,
            'parent',
            static function () use (&$calls, $debt): array {
                ++$calls;

                return $calls === 1
                    ? ['answer' => '{"findings":[]}', 'steps' => 1, 'termination' => RunEnd::FinalAnswer->value]
                    : ['answer' => $debt, 'steps' => 2, 'termination' => RunEnd::HouseDebt->value];
            },
            new TreeBudget(20),
        );

        $report = $spawner->spawn(['brief' => 'audit files', 'produces' => 'findings']);

        self::assertSame(2, $calls);
        self::assertFalse($report['ok']);
        self::assertTrue($report['artifact_retried']);
        self::assertSame('findings', $report['artifact_failed']);
        self::assertArrayNotHasKey('artifact', $report);
        self::assertArrayNotHasKey('hollow', $report);
        self::assertSame($debt, $report['report']);
        self::assertStringContainsString('ended (house_debt)', (string) $report['error']);

        $child = $this->store->load((string) $report['sub_session']);
        self::assertNotNull($child);
        $assistantTurns = array_values(array_filter(
            $child->turns,
            static fn (array $turn): bool => $turn['role'] === 'assistant',
        ));
        self::assertSame(['{"findings":[]}', $debt], array_column($assistantTurns, 'content'));
    }

    /** @return iterable<string, array{RunEnd, string}> */
    public static function nonAnswerRuntimeFailures(): iterable
    {
        yield 'progress_stalled' => [RunEnd::ProgressStalled, AgentOrchestrator::PROGRESS_STALLED];
        yield 'blocked' => [RunEnd::Blocked, 'the child session could not be opened'];
        yield 'context_budget_exhausted' => [RunEnd::ContextBudgetExhausted, AgentOrchestrator::CONTEXT_BUDGET_EXHAUSTED];
        yield 'failed' => [RunEnd::Failed, 'provider failed'];
        yield 'tool_refused' => [RunEnd::ToolRefused, 'tool refused by gate'];
    }

    #[DataProvider('nonAnswerRuntimeFailures')]
    public function testNonContractRuntimeFailureReportsOkFalseOnSpawnAndResume(RunEnd $end, string $answer): void
    {
        $spawner = new SubAgentSpawner(
            $this->store,
            'parent',
            static fn (): array => ['answer' => $answer, 'steps' => 3, 'termination' => $end->value],
            new TreeBudget(20),
        );

        $spawned = $spawner->spawn(['brief' => 'inspect the module']);

        self::assertFalse($spawned['ok']);
        self::assertSame($end->value, $spawned['termination'] ?? null);
        self::assertSame("the sub-agent ended ({$end->value}) before finishing", $spawned['error'] ?? null);
        self::assertSame($answer, $spawned['report']);
        self::assertArrayNotHasKey('artifact_failed', $spawned);

        $resumed = $spawner->resume(['sub_session' => (string) $spawned['sub_session']]);

        self::assertFalse($resumed['ok']);
        self::assertSame($end->value, $resumed['termination'] ?? null);
        self::assertSame("the sub-agent ended ({$end->value}) before finishing", $resumed['error'] ?? null);
        self::assertSame($answer, $resumed['report']);
        self::assertArrayNotHasKey('artifact_failed', $resumed);
    }

    /** @return iterable<string, array{?string, string}> */
    public static function modelAuthoredNonContractOutcomes(): iterable
    {
        yield 'final_answer' => [RunEnd::FinalAnswer->value, 'all checks passed'];
        yield 'house_debt' => [RunEnd::HouseDebt->value, 'HOUSE_DEBT: missing read-only index'];
        yield 'legacy_null' => [null, 'completed without termination field'];
    }

    #[DataProvider('modelAuthoredNonContractOutcomes')]
    public function testNonContractModelAuthoredOutcomesStayOkTrue(?string $termination, string $answer): void
    {
        $run = ['answer' => $answer, 'steps' => 2];
        if ($termination !== null) {
            $run['termination'] = $termination;
        }
        $spawner = new SubAgentSpawner($this->store, 'parent', static fn (): array => $run);

        $report = $spawner->spawn(['brief' => 'check status']);

        self::assertTrue($report['ok']);
        self::assertSame($answer, $report['report']);
        self::assertArrayNotHasKey('termination', $report);
        self::assertArrayNotHasKey('error', $report);
    }

    public function testNonContractPausedChildWithConfirmationRequiredStaysOkTrueAndPaused(): void
    {
        $spawner = new SubAgentSpawner(
            $this->store,
            'parent',
            function (string $brief, string $childId): array {
                $this->store->ask($childId, new PendingQuestion('perm:make', 'Allow make?', ['yes', 'no'], '{}'));

                return ['answer' => 'Allow make?', 'steps' => 1, 'termination' => RunEnd::ConfirmationRequired->value];
            },
        );

        $report = $spawner->spawn(['brief' => 'run make']);

        self::assertTrue($report['ok']);
        self::assertTrue($report['paused'] ?? false);
        self::assertSame('Allow make?', $report['question'] ?? null);
        self::assertArrayNotHasKey('termination', $report);
        self::assertArrayNotHasKey('error', $report);
    }
}
