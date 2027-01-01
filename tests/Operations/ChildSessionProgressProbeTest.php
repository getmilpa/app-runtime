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
use Milpa\Agent\SessionStore;
use Milpa\AiGateway\AgentOrchestrator;
use Milpa\AiGateway\LlmService;
use Milpa\AiGateway\PlanBoard;
use Milpa\AppRuntime\Agent\SessionProgressProbe;
use Milpa\AppRuntime\Agent\SessionToolGate;
use Milpa\AppRuntime\Operations\Agent\LegScope;
use Milpa\AppRuntime\Operations\Agent\SeatDoor;
use Milpa\AppRuntime\Operations\AgentOperations;
use Milpa\AppRuntime\Tests\Fixtures\AgentHouse;
use Milpa\Command\CommandProvider;
use Milpa\Command\Consent\ConsentGrant;
use Milpa\Command\Consent\OperationId;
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
use Milpa\ToolRuntime\Gate\GatedToolCalls;
use Milpa\ToolRuntime\ToolRegistry;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * A sub-agent's progress probe must watch the child's own stream (`intakeSession`) rather than
 * the parent's frozen stream (`session`), while inherited consent grants continue to derive from
 * the parent session.
 */
#[CoversClass(SeatDoor::class)]
final class ChildSessionProgressProbeTest extends TestCase
{
    private ?string $root = null;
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
        if ($this->root !== null && is_dir($this->root)) {
            exec('rm -rf ' . escapeshellarg($this->root));
            $this->root = null;
        }
        $this->house?->demolish();
        $this->house = null;
    }

    public function testSeatDoorProbeBindsToIntakeSessionAndFallsBackToParentSession(): void
    {
        $this->house = new AgentHouse();
        $this->house->sessions->start('parent', 'parent task', AutonomyMode::Auto);
        $this->house->sessions->start('parent.sub-1', 'child task', AutonomyMode::Auto, parentId: 'parent');

        // Child speaking inside parent's consent scope.
        $this->house->scope = (new LegScope())
            ->governedBy('parent', [], [])
            ->speakingFor('parent.sub-1', [], $this->house->sessions->load('parent.sub-1'));

        $probe = $this->house->parts()->door()->probe(null);
        self::assertInstanceOf(SessionProgressProbe::class, $probe);

        for ($i = 1; $i <= SessionProgressProbe::STALL_AFTER_CALLS; ++$i) {
            $this->house->events->append(new Event(SessionStore::PREFIX . 'parent.sub-1', 'session.model_called', [], $this->house->events->nextSeq()));
            $this->house->sessions->recordToolCall('parent.sub-1', 'shelf_read', ['page' => $i], 'ok', true, false);
        }

        $signal = $probe->afterStep(SessionProgressProbe::STALL_AFTER_CALLS);

        self::assertNotNull($signal);
        self::assertTrue($signal['stalled']);
        self::assertCount(1, $this->stalls('parent.sub-1', $this->house->events));
        self::assertCount(0, $this->stalls('parent', $this->house->events));

        // Empty or null intakeSession falls back to scope->session and watches parent's stream directly.
        $expectedParentStalls = 0;
        foreach ([null, ''] as $emptyIntake) {
            $this->house->scope = (new LegScope())
                ->governedBy('parent', [], [])
                ->speakingFor($emptyIntake, null, null);
            $fallbackProbe = $this->house->parts()->door()->probe(null);
            self::assertInstanceOf(SessionProgressProbe::class, $fallbackProbe);

            for ($i = 1; $i <= SessionProgressProbe::STALL_AFTER_CALLS; ++$i) {
                $this->house->events->append(new Event(SessionStore::PREFIX . 'parent', 'session.model_called', [], $this->house->events->nextSeq()));
                $this->house->sessions->recordToolCall('parent', 'shelf_read', ['page' => $i], 'ok', true, false);
            }

            $parentSignal = $fallbackProbe->afterStep(SessionProgressProbe::STALL_AFTER_CALLS);
            self::assertNotNull($parentSignal);
            self::assertTrue($parentSignal['stalled']);
            self::assertCount(++$expectedParentStalls, $this->stalls('parent', $this->house->events));
            self::assertCount(1, $this->stalls('parent.sub-1', $this->house->events), 'child stream stays untouched by parent fallback probe');
        }

        // Neither session set -> null probe.
        $this->house->scope = (new LegScope())->governedBy(null, [], [])->speakingFor('', null, null);
        self::assertNull($this->house->parts()->door()->probe(null));

        $this->house->scope = (new LegScope())->governedBy('', [], [])->speakingFor('', null, null);
        self::assertNull($this->house->parts()->door()->probe(null));
    }

    public function testSubAgentStallFiresOnChildStreamWhileParentConsentGrantsStayInherited(): void
    {
        $this->root = sys_get_temp_dir() . '/milpa-child-probe-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/config', 0o775, true);
        file_put_contents(
            $this->root . '/config/operations.php',
            "<?php\n\nreturn [\\" . ChildProbeShelfOperations::class . "::class];\n",
        );

        $events = new InMemoryEventStore();
        $sessions = new SessionStore($events);
        $sessions->start('parent', 'Delegate a read-only scout', AutonomyMode::Auto);

        // Seed parent consent decisions for agent_spawn and shelf:write so we can verify
        // parent consent inheritance remains intact while the child runs.
        $principal = new Principal('cli:tester', true);
        $sessions->ask('parent', new PendingQuestion(
            'perm:spawn',
            'Allow agent_spawn?',
            ['yes', 'no'],
            json_encode(['operation' => 'agent_spawn', 'arguments' => ['brief' => 'Read the shelf']], \JSON_THROW_ON_ERROR),
            reason: 'permission',
        ));
        $sessions->answer('parent', 'perm:spawn', 'yes', $principal, 'cli:tester');
        $sessions->grant('parent', 'agent_spawn');

        $sessions->ask('parent', new PendingQuestion(
            'perm:shelf-write',
            'Allow shelf:write?',
            ['yes', 'no'],
            json_encode(['operation' => 'shelf:write', 'arguments' => ['on' => 'top']], \JSON_THROW_ON_ERROR),
            reason: 'permission',
        ));
        $sessions->answer('parent', 'perm:shelf-write', 'yes', $principal, 'cli:tester');

        $container = new DIContainer();
        $container->registerService(SessionStore::class, $sessions);
        $container->registerService(EventStoreInterface::class, $events);
        $container->registerService(Kernel::class, Kernel::boot([
            'root' => $this->root,
            'container' => $container,
            'toolRegistry' => new ToolRegistry(new NullLogger()),
            'plugins' => [],
        ]));

        $this->previousKey = getenv('OPENAI_API_KEY');
        putenv('OPENAI_API_KEY=fixture-key');

        $parentScript = [
            ['agent_spawn', ['brief' => 'Read the shelf']],
            'Parent finished after child stalled.',
        ];
        $childScript = [
            ...array_map(static fn (int $page): array => ['shelf_read', ['page' => $page]], range(1, SessionProgressProbe::STALL_AFTER_CALLS)),
            'I am still thinking without acting.',
        ];

        $operations = new ChildProbeAgentOperations($container);
        $llm = $this->createMock(LlmService::class);
        $llm->method('generateResponse')->willReturnCallback(
            function () use ($operations, $events, &$parentScript, &$childScript): array {
                $active = $operations->activeIntakeSession();
                self::assertNotNull($active);
                $events->append(new Event(SessionStore::PREFIX . $active, 'session.model_called', [], $events->nextSeq()));

                if ($active === 'parent') {
                    $next = array_shift($parentScript) ?? 'Done.';
                } else {
                    $next = array_shift($childScript) ?? 'Done.';
                }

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

        $result = ($agentOp->handler)(['prompt' => 'Delegate the shelf inspection', 'session' => 'parent', 'steps' => 12]);

        self::assertTrue($result['ok'] ?? false, (string) json_encode($result));

        $children = array_values(array_diff($sessions->ids(), ['parent']));
        self::assertCount(1, $children, 'one child session should have been spawned');
        $childId = $children[0];

        // 1. Progress stall fired on the CHILD stream, never on the parent stream.
        self::assertCount(1, $this->stalls($childId, $events), 'child read-only stall must record session.progress_stalled on child stream');
        self::assertCount(0, $this->stalls('parent', $events), 'parent stream must not receive child stall events');

        // 2. Child run terminated specifically as progress_stalled.
        $childTerminations = array_values(array_filter(
            $events->replay(SessionStore::PREFIX . $childId),
            static fn (Event $event): bool => $event->type === 'session.run_terminated',
        ));
        self::assertCount(1, $childTerminations);
        self::assertSame('progress_stalled', $childTerminations[0]->payload['reason'] ?? null);

        // 3. Parent consent grants remained inherited from the parent session during the child leg.
        self::assertNotEmpty($operations->grantsDuringChild);
        $grantTargets = array_map(
            static fn (ConsentGrant $grant): array => [(string) $grant->operation, $grant->session],
            $operations->grantsDuringChild,
        );
        self::assertContains([(string) new OperationId('shelf:write'), 'parent'], $grantTargets);
    }

    /** @return list<Event> */
    private function stalls(string $sessionId, InMemoryEventStore $events): array
    {
        return array_values(array_filter(
            $events->replay(SessionStore::PREFIX . $sessionId),
            static fn (Event $event): bool => $event->type === SessionToolGate::PROGRESS_STALLED,
        ));
    }
}

/** Read-only and confirmed write operations for the child progress probe test. */
final class ChildProbeShelfOperations implements CommandProvider
{
    public function __construct(DIContainerInterface $container)
    {
    }

    /** @return list<Operation> */
    public function operations(): array
    {
        return [
            new Operation(
                'shelf:read',
                'Read one page of the shelf',
                static fn (array $input): array => ['ok' => true, 'says' => 'page ' . ($input['page'] ?? 0)],
                inputSchema: ['type' => 'object', 'properties' => ['page' => ['type' => 'integer']]],
                effects: EffectProfile::readOnly(),
            ),
            new Operation(
                'shelf:write',
                'Write to the shelf',
                static fn (array $input): array => ['ok' => true, 'on' => $input['on'] ?? ''],
                inputSchema: ['type' => 'object', 'properties' => ['on' => ['type' => 'string']]],
                mutating: true,
                requiresConfirmation: true,
                effects: new EffectProfile(Mutation::Persistent, Externality::None, Reversibility::Compensatable, Authority::WriteAsUser, subject: Subject::Data),
            ),
        ];
    }
}

/** Uses the real AgentOperations wiring (ChildLegs, SeatDoor, SessionProgressProbe) with a scripted LlmService. */
final class ChildProbeAgentOperations extends AgentOperations
{
    public ?LlmService $model = null;

    /** @var list<ConsentGrant> */
    public array $grantsDuringChild = [];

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
            $scope = (new \ReflectionMethod(AgentOperations::class, 'scope'))->invoke($this);
            \assert($scope instanceof LegScope);
            $this->grantsDuringChild = $scope->grants();
        }

        return new AgentOrchestrator($this->model, $cliente, $pasos, progressProbe: $sonda);
    }
}
