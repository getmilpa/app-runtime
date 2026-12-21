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

namespace Milpa\AppRuntime\Tests\Operations;

use Milpa\Agent\SessionStore;
use Milpa\AiGateway\AgentOrchestrator;
use Milpa\AiGateway\LlmService;
use Milpa\AiGateway\ProgressProbe;
use Milpa\AppRuntime\Agent\SessionProgressProbe;
use Milpa\ToolRuntime\Gate\GatedToolCalls;
use Milpa\AiGateway\PlanBoard;
use Milpa\AiGateway\OutputTruncatedException;
use Milpa\AppRuntime\Agent\DebtSignal;
use Milpa\AppRuntime\Operations\AgentOperations;
use Milpa\Container\DIContainer;
use Milpa\EventStore\InMemoryEventStore;
use Milpa\Runtime\Kernel;
use Milpa\ToolRuntime\ToolRegistry;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * How a leg that ended on the forced choice SURFACES (greenhouse decisions/0185): the stalled
 * sentinel becomes an honest named end — `ok:true`, never an error — with the receipt attached,
 * and a `HOUSE_DEBT:` declaration is recorded as a {@see DebtSignal::FRAMEWORK_GAP} signal before
 * the answer reaches whoever asked.
 */
final class ProgressWiringTest extends TestCase
{
    private InMemoryEventStore $events;
    private SessionStore $store;

    /** @param array<string, mixed> $input
     *
     * @return array<string, mixed>
     */
    private function runAgent(AgentOperations $operations, array $input): array
    {
        $previousOpenAi = getenv('OPENAI_API_KEY');
        $previousAnthropic = getenv('ANTHROPIC_API_KEY');
        putenv('OPENAI_API_KEY=test-key');
        putenv('ANTHROPIC_API_KEY');

        try {
            foreach ($operations->operations() as $operation) {
                if ($operation->name === 'agent') {
                    self::assertIsCallable($operation->handler);
                    return ($operation->handler)($input);
                }
            }
        } finally {
            $previousOpenAi === false ? putenv('OPENAI_API_KEY') : putenv('OPENAI_API_KEY=' . $previousOpenAi);
            $previousAnthropic === false ? putenv('ANTHROPIC_API_KEY') : putenv('ANTHROPIC_API_KEY=' . $previousAnthropic);
        }

        self::fail('the agent operation was not offered');
    }

    private function operationsAnswering(string $respuesta, ?string $root = null, ?\Milpa\Agent\Principal $by = null, string $goal = 'close the deadlock'): ScriptedAnswerAgentOperations
    {
        $this->events = new InMemoryEventStore();
        $this->store = new SessionStore($this->events);
        $this->store->start('s1', $goal, by: $by);

        $container = new DIContainer();
        $container->registerService(SessionStore::class, $this->store);
        // The captured-store seam: the debt signal and the stall fact append to the SAME stream
        // the session writes, so the store must be reachable the way a composed app reaches it.
        $container->registerService(\Milpa\EventStore\EventStoreInterface::class, $this->events);
        $kernel = Kernel::boot([
            'root' => $root ?? \dirname(__DIR__, 2),
            'container' => $container,
            'toolRegistry' => new ToolRegistry(new NullLogger()),
            'plugins' => [],
        ]);
        $container->registerService(Kernel::class, $kernel);

        $operations = new ScriptedAnswerAgentOperations($container);
        $operations->respuesta = $respuesta;

        return $operations;
    }

    /**
     * The stalled sentinel surfaces exactly like STEPS_EXHAUSTED does: `ok:true`, the stall NAMED,
     * the receipt attached, and an answer a human can read — an honest end, not an error.
     */
    public function testTheStalledSentinelSurfacesAsAnHonestNamedEnd(): void
    {
        $receipt = ['fromSeq' => 3, 'toSeq' => 19, 'calls' => 4, 'newFacts' => 4, 'newArtifacts' => 0,
            'newEvidence' => 0, 'closedTodos' => 0, 'newHouseDebt' => 0, 'progress' => 'stalled'];
        $operations = $this->operationsAnswering(
            AgentOrchestrator::PROGRESS_STALLED . "\n" . json_encode(['receipt' => $receipt]),
        );

        $operations->progressReceipt = $receipt;
        $result = $this->runAgent($operations, ['prompt' => 'continue', 'session' => 's1']);

        self::assertTrue($result['ok'] ?? false, (string) ($result['error'] ?? 'the run failed'));
        self::assertTrue($result['stalled'] ?? false, 'the stall is named, never inferred from a string');
        self::assertSame($receipt, $result['receipt'], 'the receipt travels to the surface');
        self::assertNotSame(AgentOrchestrator::PROGRESS_STALLED, $result['answer'], 'the sentinel is not painted as the answer');
        self::assertArrayNotHasKey('closure', $result, 'a stalled end is not a natural end: no closure verdict');
    }

    public function testTruncatedOutputIsStructuredAndNeverRecordedAsACompletedAnswer(): void
    {
        $operations = $this->operationsAnswering('must not become a final answer');
        $operations->failure = new OutputTruncatedException('openai', 4096);
        $result = $this->runAgent($operations, ['prompt' => 'continue', 'session' => 's1']);
        self::assertFalse($result['ok']);
        self::assertTrue($result['truncated'] ?? false);
        self::assertSame('retry_exhausted', $result['truncationReason'] ?? null);
        self::assertArrayHasKey('lastStep', $result);
        self::assertNull($result['lastStep']);
        self::assertStringContainsString('authorization', $result['hint']);
        self::assertStringContainsString('prior effects', $result['hint']);
        self::assertSame('openai', $result['provider']);
        self::assertSame(4096, $result['outputLimit']);
        self::assertSame('length', $result['stopReason']);
        self::assertSame('s1', $result['session']);
        self::assertArrayNotHasKey('closure', $result);
        self::assertNotNull($this->store->load('s1'));
        foreach ($this->events->replay(SessionStore::PREFIX . 's1') as $event) {
            self::assertNotSame('session.closure_derived', $event->type);
            if ($event->type === 'session.turn') {
                self::assertNotSame('assistant', $event->payload['role']);
            }
        }
    }

    /** @return iterable<string, array{int}> */
    public static function budgets(): iterable
    {
        yield 'only step' => [1];
        yield 'eleven complete reads and the terminal cut' => [12];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('budgets')]
    public function testLastStepRequiresAnExplicitGatewayMarker(int $budget): void
    {
        $operations = $this->operationsAnswering('discarded');
        $operations->failure = new OutputTruncatedException('openai', 4096);
        $operations->readsBeforeAnswer = $budget - 1;
        $result = $this->runAgent($operations, ['prompt' => 'continue', 'session' => 's1', 'steps' => $budget]);
        $marked = property_exists(OutputTruncatedException::class, 'lastStep');
        self::assertSame($marked ? 'last_step' : 'unknown', $result['truncationReason'] ?? null);
        self::assertArrayHasKey('lastStep', $result);
        self::assertSame($marked ? $budget : null, $result['lastStep']);
        if ($marked) {
            self::assertStringContainsString($budget . '/' . $budget, $result['error']);
        }
        self::assertStringContainsString('authorization', $result['hint']);
        self::assertSame('output_truncated', $result['termination']['reason']);
        self::assertSame('s1', $result['session']);
        self::assertFalse($result['ok']);
        self::assertArrayNotHasKey('closure', $result);
    }

    /**
     * A `HOUSE_DEBT:` final answer records a FRAMEWORK_GAP debt signal — digest, never the raw
     * prose — on the session's own stream, and the declaration still reaches whoever asked.
     */
    public function testAHouseDebtAnswerRecordsAFrameworkGapSignalAndSurfaces(): void
    {
        $declaration = "HOUSE_DEBT: the judge cannot verify a target that boots the judge\nLong "
            . 'trailing prose that must never travel into the signal. ' . str_repeat('x', 500);
        $operations = $this->operationsAnswering($declaration);
        $operations->progressReceipt = ['window' => 4];

        $result = $this->runAgent($operations, ['prompt' => 'continue', 'session' => 's1']);

        self::assertTrue($result['ok'] ?? false, (string) ($result['error'] ?? 'the run failed'));
        self::assertSame($declaration, $result['answer'], 'the declaration surfaces verbatim');
        self::assertTrue($result['houseDebt'] ?? false, 'the debt is named for the surface');

        $signals = array_values(array_filter(
            $this->events->replay(SessionStore::PREFIX . 's1'),
            static fn (object $event): bool => $event->type === DebtSignal::EVENT,
        ));
        self::assertCount(1, $signals);
        self::assertSame(DebtSignal::FRAMEWORK_GAP, $signals[0]->payload['signal']);
        $summary = (string) $signals[0]->payload['context']['summary'];
        self::assertSame('the judge cannot verify a target that boots the judge', $summary, 'first line only: a digest, never the prose');
        self::assertContains($declaration, array_map(
            static fn (array $turn): string => $turn['content'],
            array_filter($this->store->load('s1')->turns ?? [], static fn (array $turn): bool => $turn['role'] === 'assistant'),
        ), 'HOUSE_DEBT remains model-authored evidence even though runtime notices do not');
    }

    /**
     * The probe is BUILT from the captured seam — session id plus event store — and only from it:
     * without a session there is nothing to measure, and every guard fails toward the
     * byte-identical default path.
     */
    public function testTheProbeIsBuiltFromTheCapturedSeamAndOnlyFromIt(): void
    {
        $operations = $this->operationsAnswering('irrelevant');

        $probeOf = static function (AgentOperations $ops, ?string $session, ?object $events): ?object {
            $p = new \ReflectionProperty(AgentOperations::class, 'sesionDeLosPermisos');
            $p->setValue($ops, $session);
            $e = new \ReflectionProperty(AgentOperations::class, 'sessionEvents');
            $e->setValue($ops, $events);
            $m = new \ReflectionMethod(AgentOperations::class, 'progressProbe');

            return $m->invoke($ops);
        };

        self::assertInstanceOf(
            \Milpa\AppRuntime\Agent\SessionProgressProbe::class,
            $probeOf($operations, 's1', $this->events),
            'session and store captured: the probe exists',
        );
        self::assertNull($probeOf($operations, null, $this->events), 'no session, nothing to measure');
        self::assertNull($probeOf($operations, 's1', null), 'no captured store, nowhere to read or record');
    }

    /**
     * A HOUSE_DEBT the frontier can answer is not a debt (greenhouse decisions/0543, evidence/1071 B8): the seat's
     * refused scope is open in the panel, so the house records no framework gap and says who grants it.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('endsThatWaitOnAGrant')]
    public function testAHouseDebtOverAScopeThePanelGrantsIsNotRecordedAsADebt(string $answer): void
    {
        $seat = 'CCCC3333DDDD4444EEEE5555FFFF6666AAAA7777';
        $root = sys_get_temp_dir() . '/milpa-grantable-debt-' . bin2hex(random_bytes(4));
        mkdir($root . '/storage/identity', 0o777, true);
        (new \Milpa\AppRuntime\Identity\FileEnrollmentStore($root . '/storage/identity/enrollments.json'))
            ->record(new \Milpa\AppRuntime\Identity\IdentityEnrolled($seat, \Milpa\AppRuntime\Identity\ResidentSeat::SCOPES, 'key:BBBB2222CCCC3333DDDD4444EEEE5555FFFF6666'));
        try {
            $declaration = $answer;
            $operations = $this->operationsAnswering($declaration, $root, new \Milpa\Agent\Principal('key:' . $seat, true), 'Build a plugin named Blog that serves GET /blog.');
            $operations->progressReceipt = ['window' => 4];
            $this->store->recordToolCall('s1', 'make', ['what' => 'plugin', 'plugin' => 'Blog', 'name' => 'Blog'], "Missing required permission 'plugins.Blog:write' for plugin 'Blog'.", false);

            $result = $this->runAgent($operations, ['prompt' => 'continue', 'session' => 's1']);

            self::assertTrue($result['ok'] ?? false, (string) ($result['error'] ?? 'the run failed'));
            self::assertArrayNotHasKey('houseDebt', $result, 'a grantable scope is not the house\'s debt');
            self::assertSame(['plugins.Blog:write'], $result['awaiting_grant'] ?? null);
            if (($result['stalled'] ?? false) === true) {
                // Measured on the overlay (evidence/1077): the model answered «waiting for the grant», as told; the
                // house must not call that «took none of the options».
                self::assertSame('The leg is waiting for a person to grant «plugins.Blog:write».', $result['answer']);
            }
            self::assertStringContainsString('grant «plugins.Blog:write» in the panel (Agent → Decisions)', (string) ($result['hint'] ?? ''));
            self::assertSame([], array_values(array_filter(
                $this->events->replay(SessionStore::PREFIX . 's1'),
                static fn (object $event): bool => $event->type === DebtSignal::EVENT,
            )), 'no framework_gap enters the ledger');
        } finally {
            exec('rm -rf ' . escapeshellarg($root));
        }
    }

    /** @return iterable<string, array{string}> the debt the resident declared in 1071, and the stall 1069 ended in */
    public static function endsThatWaitOnAGrant(): iterable
    {
        yield 'house_debt' => ['HOUSE_DEBT: make refuses to create the task-named Blog plugin — chicken-and-egg scope'];
        yield 'progress_stalled' => ['I am waiting for the grant of plugins.Blog:write.'];
    }

    /** An ordinary answer records no framework-gap signal: the marker decides, nothing else. */
    public function testAnOrdinaryAnswerRecordsNoFrameworkGapSignal(): void
    {
        $operations = $this->operationsAnswering('done, and here is the summary');

        $result = $this->runAgent($operations, ['prompt' => 'continue', 'session' => 's1']);

        self::assertTrue($result['ok'] ?? false);
        self::assertArrayNotHasKey('stalled', $result);
        self::assertArrayNotHasKey('houseDebt', $result);
        $signals = array_values(array_filter(
            $this->events->replay(SessionStore::PREFIX . 's1'),
            static fn (object $event): bool => $event->type === DebtSignal::EVENT,
        ));
        self::assertSame([], $signals);
    }
}

/** Replace model and tool fixtures, preserving the base ask/run/getter chain. */
final class ScriptedAnswerAgentOperations extends AgentOperations
{
    public string $respuesta = '';
    public int $readsBeforeAnswer = 0;
    public ?\Throwable $failure = null;
    /** @var array<string, mixed>|null */
    public ?array $progressReceipt = null;

    protected function orchestrator(
        LlmService $modeloRemoto,
        GatedToolCalls $cliente,
        int $pasos,
        ?PlanBoard $tablero,
        bool $lazyTools,
        ?SessionProgressProbe $sonda,
    ): AgentOrchestrator {
        $llm = new class ($this->respuesta, $this->failure, $this->progressReceipt === null ? $this->readsBeforeAnswer : 1) extends LlmService {
            public function __construct(private string $answer, private ?\Throwable $failure, private int $reads)
            {
            }
            public function generateResponse(string $prompt, array $tools = [], array $messages = [], int $maxTokens = 4096): array
            {
                if ($this->reads > 0) {
                    $id = 'read-' . $this->reads--;
                    return ['role' => 'assistant', 'tool_calls' => [['id' => $id, 'function' => ['name' => 'read', 'arguments' => '{}']]]];
                }
                if ($this->failure !== null) {
                    throw $this->failure;
                }
                return ['role' => 'assistant', 'content' => $this->answer];
            }
        };
        $registry = new ToolRegistry(new NullLogger());
        $registry->register('read', 'Read fixture', ['type' => 'object'], static fn (): string => 'Fixture read');
        $probe = $this->progressReceipt === null ? null : new class ($this->progressReceipt) implements ProgressProbe {
            /** @param array<string, mixed> $receipt */
            public function __construct(private array $receipt)
            {
            }
            public function afterStep(int $step): array
            {
                return ['stalled' => true, 'notice' => 'Choose the next step.', 'receipt' => $this->receipt];
            }
        };
        return new AgentOrchestrator($llm, new GatedToolCalls($registry), maxSteps: $pasos, progressProbe: $probe);
    }
}
