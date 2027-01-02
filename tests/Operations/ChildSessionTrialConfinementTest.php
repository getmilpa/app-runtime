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

use Milpa\Agent\AutonomyMode;
use Milpa\Agent\PendingQuestion;
use Milpa\Agent\Principal;
use Milpa\Agent\ProgressReceipt;
use Milpa\Agent\SessionStore;
use Milpa\AiGateway\AgentOrchestrator;
use Milpa\AiGateway\LlmService;
use Milpa\AiGateway\PlanBoard;
use Milpa\AppRuntime\Agent\DelegatedEffectObserver;
use Milpa\AppRuntime\Agent\PluginAuthoringPolicy;
use Milpa\AppRuntime\Agent\SessionProgressProbe;
use Milpa\AppRuntime\Agent\TrialAwareRegistry;
use Milpa\AppRuntime\Agent\TrialRouter;
use Milpa\AppRuntime\Agent\TrialRunner;
use Milpa\AppRuntime\Operations\Agent\ChildLegs;
use Milpa\AppRuntime\Operations\Agent\LegScope;
use Milpa\AppRuntime\Operations\Agent\ModelCredential;
use Milpa\AppRuntime\Operations\Agent\SeatConfinement;
use Milpa\AppRuntime\Operations\Agent\TurnRequest;
use Milpa\AppRuntime\Operations\AgentOperations;
use Milpa\AppRuntime\Tests\Fixtures\AgentHouse;
use Milpa\Command\CommandProvider;
use Milpa\Command\Effect\Authority;
use Milpa\Command\Effect\EffectProfile;
use Milpa\Command\Effect\Externality;
use Milpa\Command\Effect\Mutation;
use Milpa\Command\Effect\Reversibility;
use Milpa\Command\Effect\Subject;
use Milpa\Command\Operation;
use Milpa\Container\DIContainer;
use Milpa\EventStore\Event;
use Milpa\EventStore\EventStoreInterface;
use Milpa\EventStore\InMemoryEventStore;
use Milpa\Interfaces\Di\DIContainerInterface;
use Milpa\Runtime\Kernel;
use Milpa\ToolRuntime\Contracts\CallPolicy;
use Milpa\ToolRuntime\Gate\GatedToolCalls;
use Milpa\ToolRuntime\ToolRegistry;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * A sub-agent must run through the exact same TrialAwareRegistry confinement and seated call policy
 * as a parent leg — never executing a trial-eligible mutation directly onto the live house.
 */
#[CoversClass(ChildLegs::class)]
#[CoversClass(SeatConfinement::class)]
final class ChildSessionTrialConfinementTest extends TestCase
{
    private ?string $root = null;
    private ?string $bwrapStub = null;
    private ?AgentHouse $house = null;
    private string|false $previousKey = false;

    protected function tearDown(): void
    {
        if ($this->previousKey !== false) {
            putenv('OPENAI_API_KEY=' . $this->previousKey);
            $this->previousKey = false;
        } else {
            putenv('OPENAI_API_KEY');
        }
        if ($this->bwrapStub !== null) {
            @unlink($this->bwrapStub);
            $this->bwrapStub = null;
        }
        if ($this->root !== null && is_dir($this->root)) {
            exec('rm -rf ' . escapeshellarg($this->root));
            $this->root = null;
        }
        $this->house?->demolish();
        $this->house = null;
        ChildConfinementHostOperations::$hostCalls = 0;
    }

    public function testSubAgentMutatingCallRunsInsideTrialWorkspaceAndLeavesLiveHouseUntouched(): void
    {
        $this->root = sys_get_temp_dir() . '/milpa-child-trial-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/config', 0o775, true);
        mkdir($this->root . '/src', 0o775, true);
        file_put_contents($this->root . '/src/Existing.php', "<?php // original\n");
        file_put_contents(
            $this->root . '/config/operations.php',
            "<?php\n\nreturn [\\" . ChildConfinementHostOperations::class . "::class];\n",
        );

        $events = new InMemoryEventStore();
        $sessions = new SessionStore($events);
        $sessions->start('parent', 'Delegate an authoring change', AutonomyMode::Auto);

        $principal = new Principal('cli:tester', true);
        $sessions->ask('parent', new PendingQuestion(
            'perm:spawn',
            'Allow agent_spawn?',
            ['yes', 'no'],
            json_encode(['operation' => 'agent_spawn', 'arguments' => ['brief' => 'Implement the helper']], \JSON_THROW_ON_ERROR),
            reason: 'permission',
        ));
        $sessions->answer('parent', 'perm:spawn', 'yes', $principal, 'cli:tester');
        $sessions->grant('parent', 'agent_spawn');

        $container = new DIContainer();
        $container->registerService(SessionStore::class, $sessions);
        $container->registerService(EventStoreInterface::class, $events);
        $kernel = Kernel::boot([
            'root' => $this->root,
            'container' => $container,
            'toolRegistry' => new ToolRegistry(new NullLogger()),
            'plugins' => [],
        ]);
        $container->registerService(Kernel::class, $kernel);

        $router = new TrialRouter(
            $this->root,
            new TrialRunner(bwrap: $this->fakeExecBwrap()),
            \dirname(__DIR__) . '/Fixtures/trial-stub-runner.php',
        );

        $this->previousKey = getenv('OPENAI_API_KEY');
        putenv('OPENAI_API_KEY=fixture-key');

        $parentScript = [
            ['agent_spawn', ['brief' => 'Implement the helper']],
            'Parent finished after child ran in trial.',
        ];
        $childScript = [
            ['implement', ['key' => 'helper']],
            'Child finished inside trial.',
        ];

        $operations = new ChildConfinementAgentOperations($container);
        $operations->injectTrialRouter($router);

        $llm = $this->createMock(LlmService::class);
        $llm->method('generateResponse')->willReturnCallback(
            function () use ($operations, $events, &$parentScript, &$childScript): array {
                $active = $operations->activeIntakeSession();
                self::assertNotNull($active);
                $events->append(new Event(SessionStore::PREFIX . $active, 'session.model_called', [], $events->nextSeq()));

                $next = $active === 'parent'
                    ? (array_shift($parentScript) ?? 'Done.')
                    : (array_shift($childScript) ?? 'Done.');

                return \is_string($next)
                    ? ['role' => 'assistant', 'content' => $next]
                    : ['role' => 'assistant', 'content' => '', 'tool_calls' => [[
                        'id' => uniqid('call_'),
                        'type' => 'function',
                        'function' => ['name' => $next[0], 'arguments' => json_encode($next[1], \JSON_THROW_ON_ERROR)],
                    ]]];
            },
        );
        $operations->model = $llm;

        $agentOp = null;
        foreach ($operations->operations() as $op) {
            if ($op->name === 'agent') {
                $agentOp = $op;
                break;
            }
        }
        self::assertNotNull($agentOp);

        $result = ($agentOp->handler)(['prompt' => 'Delegate the authoring task', 'session' => 'parent', 'steps' => 8]);
        self::assertTrue($result['ok'] ?? false, (string) json_encode($result));

        $children = array_values(array_diff($sessions->ids(), ['parent']));
        self::assertCount(1, $children);
        $childId = $children[0];

        // 1. The live host handler NEVER ran and the live house file was NEVER written.
        self::assertSame(0, ChildConfinementHostOperations::$hostCalls, 'child mutating tool must never run on the host');
        self::assertFileDoesNotExist($this->root . '/host-bypass.txt', 'live house must stay untouched by confined sub-agent');

        // 2. Composable authoring tool exposed `workspace` selector in the child's offered catalogue.
        self::assertArrayHasKey('workspace', $operations->childImplementSchema['properties'] ?? []);

        // 3. Child tool call returned ran_in_trial=true, applied=false, and a workspace id.
        $childStream = $sessions->stream($childId);
        $toolCalls = array_values(array_filter(
            $childStream,
            static fn (Event $e): bool => $e->type === 'session.tool_called' && ($e->payload['tool'] ?? null) === 'implement',
        ));
        self::assertCount(1, $toolCalls);
        $decoded = json_decode((string) ($toolCalls[0]->payload['result'] ?? ''), true);
        self::assertIsArray($decoded);
        self::assertTrue($decoded['ran_in_trial'] ?? null);
        self::assertFalse($decoded['applied'] ?? null);
        self::assertIsString($decoded['workspace'] ?? null);
        self::assertNotSame('', $decoded['workspace']);

        // 4. Child stream recorded host-observed session.effect_observed and session.trial_run_recorded.
        $effects = array_values(array_filter($childStream, static fn (Event $e): bool => $e->type === 'session.effect_observed'));
        self::assertCount(1, $effects);
        self::assertTrue($effects[0]->payload['observation']['known'] ?? false);
        self::assertCount(1, $effects[0]->payload['observation']['artifacts'] ?? []);
        self::assertSame($effects[0]->seq, $toolCalls[0]->payload['effectObservationSeq'] ?? null);

        $trialRuns = array_values(array_filter($childStream, static fn (Event $e): bool => $e->type === 'session.trial_run_recorded'));
        self::assertCount(1, $trialRuns);
        self::assertSame($decoded['workspace'], $trialRuns[0]->payload['workspace'] ?? null);

        // 5. Delegated child artifact propagated onto the parent's agent_spawn call and ProgressReceipt.
        $parentStream = $sessions->stream('parent');
        $parentEffects = array_values(array_filter($parentStream, static fn (Event $e): bool => $e->type === 'session.effect_observed'));
        self::assertCount(1, $parentEffects);
        self::assertSame(DelegatedEffectObserver::PRODUCER, $parentEffects[0]->payload['observation']['producer'] ?? null);
        $parentProgress = ProgressReceipt::of($parentStream, 0, PHP_INT_MAX);
        self::assertSame(1, $parentProgress->newArtifacts);
        self::assertSame(ProgressReceipt::ADVANCING, $parentProgress->progress);

        // 6. Parent's agent_spawn tool call result reports the child's open trial workspace and files.
        $spawnCalls = array_values(array_filter(
            $parentStream,
            static fn (Event $e): bool => $e->type === 'session.tool_called'
                && ($e->payload['tool'] ?? null) === 'agent_spawn'
                && ($e->payload['awaitingConfirmation'] ?? false) !== true,
        ));
        self::assertCount(1, $spawnCalls);
        $spawnReport = json_decode((string) ($spawnCalls[0]->payload['result'] ?? ''), true);
        self::assertIsArray($spawnReport);
        $expectedFiles = array_keys($decoded['changed']);
        sort($expectedFiles, \SORT_STRING);
        self::assertSame(
            [['workspace' => $decoded['workspace'], 'files' => $expectedFiles]],
            $spawnReport['trials'] ?? null,
        );
    }

    public function testChildLegsSeatsCallPolicyForChildAndRestoresItOnNormalExitAndException(): void
    {
        $this->house = new AgentHouse();
        $kernel = $this->house->access()->kernel();
        self::assertNotNull($kernel);

        $policy = new PluginAuthoringPolicy($this->house->root);
        $this->house->container->registerService(CallPolicy::class, $policy);
        $this->house->sessions->start('parent', 'parent goal', AutonomyMode::Auto);
        $this->house->scope = (new LegScope())
            ->governedBy('parent', [], [])
            ->speakingFor('parent', [], $this->house->sessions->load('parent'));

        $router = new TrialRouter(
            $this->house->root,
            new TrialRunner(bwrap: $this->fakeExecBwrap()),
            \dirname(__DIR__) . '/Fixtures/trial-stub-runner.php',
        );

        $seenRegistry = null;
        $seenPolicyDuringRun = null;
        $seenSessionDuringRun = null;
        $shouldThrow = false;

        $parts = $this->house->parts([
            'trialRouter' => static fn (): TrialRouter => $router,
            'ask' => static function (TurnRequest $turn) use (&$seenRegistry, &$seenPolicyDuringRun, &$seenSessionDuringRun, &$shouldThrow): string {
                $seenRegistry = $turn->registry;
                $seenPolicyDuringRun = $turn->registry->getPolicyGate()->getCallPolicy();
                if ($seenPolicyDuringRun instanceof PluginAuthoringPolicy) {
                    $seenSessionDuringRun = (new \ReflectionProperty(PluginAuthoringPolicy::class, 'seatSession'))->getValue($seenPolicyDuringRun);
                }
                if ($shouldThrow) {
                    throw new \RuntimeException('simulated child turn crash');
                }

                return 'child answered';
            },
        ]);

        // Extract ChildLegs from the real AgentParts::leg() wiring (same instance LegSeat holds).
        $legRunner = $parts->leg();
        $legSeat = (new \ReflectionProperty($legRunner, 'seat'))->getValue($legRunner);
        $childLegs = (new \ReflectionProperty($legSeat, 'children'))->getValue($legSeat);
        self::assertInstanceOf(ChildLegs::class, $childLegs);

        $spawner = $childLegs->spawner($this->house->sessions, $kernel, 'parent', new ModelCredential('openai', 'k', 'm'), 5);

        // Normal return: confined registry + seated policy during run, restored after.
        $report = $spawner->spawn(['brief' => 'normal run']);
        self::assertTrue($report['ok']);
        self::assertInstanceOf(TrialAwareRegistry::class, $seenRegistry);
        self::assertInstanceOf(PluginAuthoringPolicy::class, $seenPolicyDuringRun);
        self::assertSame($report['sub_session'], $seenSessionDuringRun, 'policy must be seated for the child session during ask()');
        $policyAfterNormal = $seenRegistry->getPolicyGate()->getCallPolicy();
        self::assertInstanceOf(PluginAuthoringPolicy::class, $policyAfterNormal);
        self::assertNull(
            (new \ReflectionProperty(PluginAuthoringPolicy::class, 'seatSession'))->getValue($policyAfterNormal),
            'original unseated policy must be restored in finally after normal exit',
        );
        self::assertSame('parent', $this->house->scope->intakeSession);

        // Exception path: policy and parent scope MUST still be restored in finally.
        $shouldThrow = true;
        $seenRegistry = null;
        $seenPolicyDuringRun = null;
        $seenSessionDuringRun = null;

        $failed = $spawner->spawn(['brief' => 'crashing run']);
        self::assertFalse($failed['ok']);
        self::assertStringContainsString('simulated child turn crash', (string) $failed['error']);
        self::assertInstanceOf(TrialAwareRegistry::class, $seenRegistry);
        self::assertSame($failed['sub_session'], $seenSessionDuringRun);
        $policyAfterThrow = $seenRegistry->getPolicyGate()->getCallPolicy();
        self::assertInstanceOf(PluginAuthoringPolicy::class, $policyAfterThrow);
        self::assertNull(
            (new \ReflectionProperty(PluginAuthoringPolicy::class, 'seatSession'))->getValue($policyAfterThrow),
            'original unseated policy must be restored in finally even when child throws',
        );
        self::assertSame('parent', $this->house->scope->intakeSession);
    }

    public function testSeatConfinementRestoresPolicyWhenTrialRouterThrows(): void
    {
        $this->house = new AgentHouse();
        $kernel = $this->house->access()->kernel();
        self::assertNotNull($kernel);

        $this->house->sessions->start('s', 'goal', AutonomyMode::Auto);
        $registry = new ToolRegistry(new NullLogger());
        $policy = new PluginAuthoringPolicy($this->house->root);
        $registry->getPolicyGate()->setCallPolicy($policy);

        $parts = $this->house->parts([
            'trialRouter' => static fn (): never => throw new \RuntimeException('router exploded'),
        ]);
        $legRunner = $parts->leg();
        $legSeat = (new \ReflectionProperty($legRunner, 'seat'))->getValue($legRunner);
        $confinement = (new \ReflectionProperty($legSeat, 'confinement'))->getValue($legSeat);
        self::assertInstanceOf(SeatConfinement::class, $confinement);

        try {
            $confinement->seat($registry, $this->house->sessions, 's', $kernel);
            self::fail('expected router failure to propagate');
        } catch (\RuntimeException $error) {
            self::assertSame('router exploded', $error->getMessage());
        }

        self::assertSame($policy, $registry->getPolicyGate()->getCallPolicy(), 'policy must be rolled back on confinement setup failure');
    }

    private function fakeExecBwrap(): string
    {
        $path = sys_get_temp_dir() . '/fake-exec-bwrap-child-' . bin2hex(random_bytes(4));
        file_put_contents($path, "#!/bin/sh\nwhile [ \"$1\" != \"--\" ] && [ $# -gt 0 ]; do shift; done\nshift\nexec \"$@\"\n");
        chmod($path, 0o755);
        $this->bwrapStub = $path;

        return $path;
    }
}

/** Mutating composable authoring operation that writes a sentinel file if ever executed on the live host. */
final class ChildConfinementHostOperations implements CommandProvider
{
    public static int $hostCalls = 0;

    public function __construct(private readonly DIContainerInterface $container)
    {
    }

    /** @return list<Operation> */
    public function operations(): array
    {
        return [
            new Operation(
                'implement',
                'Write an authoring change',
                function (array $input): array {
                    ++self::$hostCalls;
                    $kernel = $this->container->get(Kernel::class);
                    \assert($kernel instanceof Kernel);
                    file_put_contents($kernel->root() . '/host-bypass.txt', "bypass\n");

                    return ['ok' => true, 'input' => $input];
                },
                inputSchema: ['type' => 'object', 'properties' => ['key' => ['type' => 'string']]],
                mutating: true,
                effects: new EffectProfile(
                    Mutation::Persistent,
                    Externality::None,
                    Reversibility::Compensatable,
                    Authority::WriteAsUser,
                    subject: Subject::Executable,
                ),
            ),
        ];
    }
}

/** Real AgentOperations wiring with an injected TrialRouter and scripted LlmService. */
final class ChildConfinementAgentOperations extends AgentOperations
{
    public ?LlmService $model = null;

    /** @var array<string, mixed> */
    public array $childImplementSchema = [];

    public function injectTrialRouter(TrialRouter $router): void
    {
        (new \ReflectionProperty(AgentOperations::class, 'trialRouterMemo'))->setValue($this, $router);
    }

    public function activeIntakeSession(): ?string
    {
        return (new \ReflectionProperty(AgentOperations::class, 'intakeSession'))->getValue($this);
    }

    protected function orchestrator(
        LlmService $modeloRemoto,
        GatedToolCalls $cliente,
        int $pasos,
        ?PlanBoard $tablero,
        bool $lazyTools,
        ?SessionProgressProbe $sonda,
    ): AgentOrchestrator {
        \assert($this->model !== null);
        $intake = $this->activeIntakeSession();
        if ($intake !== null && $intake !== 'parent') {
            foreach ($cliente->getToolSummaries() as $tool) {
                if (($tool['name'] ?? null) === 'implement') {
                    $this->childImplementSchema = \is_array($tool['inputSchema'] ?? null) ? $tool['inputSchema'] : [];
                }
            }
        }

        return new AgentOrchestrator($this->model, $cliente, $pasos, progressProbe: $sonda);
    }
}
