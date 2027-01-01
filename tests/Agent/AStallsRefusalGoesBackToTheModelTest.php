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
use Milpa\Agent\SessionStore;
use Milpa\AiGateway\AgentOrchestrator;
use Milpa\AiGateway\LlmService;
use Milpa\AiGateway\RunEnd;
use Milpa\AppRuntime\Agent\ConsentBridge;
use Milpa\AppRuntime\Agent\PrerequisiteGate;
use Milpa\AppRuntime\Agent\SessionOptionTable;
use Milpa\AppRuntime\Agent\SessionToolGate;
use Milpa\AppRuntime\Agent\SterileLoopGuard;
use Milpa\AppRuntime\Operations\DryRunOperation;
use Milpa\AppRuntime\Operations\SessionOperations;
use Milpa\Command\Effect\Authority;
use Milpa\Command\Effect\Descent;
use Milpa\Command\Effect\DescentCertificate;
use Milpa\Command\Effect\EffectProfile;
use Milpa\Command\Effect\Externality;
use Milpa\Command\Effect\Mutation;
use Milpa\Command\Effect\Reversibility;
use Milpa\Command\Effect\Subject;
use Milpa\Command\Operation;
use Milpa\Container\DIContainer;
use Milpa\EventStore\Event;
use Milpa\EventStore\InMemoryEventStore;
use Milpa\ToolRuntime\Contracts\ToolContext;
use Milpa\ToolRuntime\Gate\ToolCallRefused;
use Milpa\ToolRuntime\ToolRegistry;
use Milpa\ValueObjects\Tooling\ToolOptions;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * Every refusal of a stalled session is told «not now», and goes back to the model (getmilpa/framework#269).
 *
 * The gate reported the cause only for the reads the recovery hides from its catalogue. A recorded-history reader and a
 * mutation called as a rehearsal are not among them — whether they are admitted depends on their arguments — so a
 * mistyped `seq` ended the whole leg as `tool_refused`: eight legs of one campaign, with their budget unspent.
 *
 * @guards the refusal of a recorded reader aimed at anything but a call of this session, and of a rehearsal, going back
 *         to the model, kept once and not held against the call by the loop guard
 *
 * @refuses calling «recoverable» what another cause refused: an order, an unjudgeable contract, a scope, a withdrawal,
 *          a person's decision, a call that keeps failing on its own
 *
 * @subject-in milpa/app-runtime
 */
final class AStallsRefusalGoesBackToTheModelTest extends TestCase
{
    private InMemoryEventStore $events;
    private SessionStore $sessions;
    private ToolRegistry $registry;
    private SessionOptionTable $table;

    /** @var list<Operation> */
    private array $operations;

    /** The one recorded call of this session. */
    private int $callSeq;

    /** @var list<string> the tools whose handler ran */
    private array $ran = [];

    protected function setUp(): void
    {
        $this->events = new InMemoryEventStore();
        $this->sessions = new SessionStore($this->events);
        $this->sessions->start('own', 'Build the application', AutonomyMode::Auto);
        $this->callSeq = $this->sessions->recordToolCall('own', 'implement', ['content' => 'retained'], '{"ok":false}', false, true);
        $this->table = new SessionOptionTable($this->sessions, 'own');
        $this->stall();

        // The readers are the ones the package ships: their contract, not their name, is what the recovery reads.
        $native = array_filter(
            (new SessionOperations(new DIContainer()))->operations(),
            static fn (Operation $operation): bool => \in_array($operation->name, ['agent:result', 'agent:argument'], true),
        );
        $this->operations = [...array_values($native), $this->certifiedRehearsal(), $this->executableRehearsal()];
        $this->registry = new ToolRegistry(new NullLogger());
        foreach ($this->operations as $operation) {
            $tool = str_replace(':', '_', $operation->name);
            $this->registry->register($tool, $operation->description, ['type' => 'object'], function () use ($tool): array {
                $this->ran[] = $tool;

                return ['ok' => true];
            }, new ToolOptions(mutating: $operation->mutating, scopes: ['work:write']));
        }
    }

    /** @return iterable<string, array{string, array<string, mixed>}> */
    public static function callsTheStallRefuses(): iterable
    {
        foreach (['agent_result', 'agent_argument'] as $reader) {
            yield "{$reader}: another session" => [$reader, ['session' => 'other', 'seq' => 2]];
            yield "{$reader}: a sequence that is not there" => [$reader, ['session' => 'own', 'seq' => 999]];
            yield "{$reader}: an event that is no call" => [$reader, ['session' => 'own', 'seq' => 1]];
            yield "{$reader}: a sequence that is no integer" => [$reader, ['session' => 'own', 'seq' => '2']];
            yield "{$reader}: no target at all" => [$reader, []];
        }
        yield 'a mutation certified to change nothing when rehearsed' => ['materialize', ['dry_run' => true]];
        yield 'an executable launch called as a rehearsal' => ['deploy', ['dry_run' => true]];
    }

    /** @param array<string, mixed> $arguments */
    #[DataProvider('callsTheStallRefuses')]
    public function testItsRefusalGoesBackToTheModelAndIsKeptOnce(string $tool, array $arguments): void
    {
        $gate = $this->gate();
        self::assertNotContains($tool, $gate->recoveryHiddenTools([$tool]), 'the recovery does not hide it: its arguments decide');

        $refused = $this->refusal($this->door($gate), $tool, $arguments);

        self::assertInstanceOf(ToolCallRefused::class, $refused);
        self::assertStringStartsWith('Progress recovery:', $refused->getMessage());
        self::assertTrue($refused->optionRemoved, 'the leg goes on: nobody has to decide anything');
        self::assertTrue($gate->recoveryRefusalWasHidden($tool));
        self::assertSame([], $this->ran, 'nothing ran');
        $kept = $this->callsOf($tool);
        self::assertCount(1, $kept, 'the session keeps the refusal, and keeps it once');
        self::assertSame($arguments, $kept[0]['arguments']);
        self::assertSame($refused->getMessage(), $kept[0]['result']);
        self::assertFalse($kept[0]['ok']);
        self::assertFalse($kept[0]['mutating'], 'a call that was turned away changed nothing');
        self::assertTrue($gate->recoveryContext([])['active'], 'and being refused is no progress');
    }

    /**
     * «Not now» is not a failure of the call: once the session progresses, the loop guard has nothing against it.
     *
     * @param array<string, mixed> $arguments
     */
    #[DataProvider('callsTheStallRefuses')]
    public function testTheLoopGuardDoesNotCountIt(string $tool, array $arguments): void
    {
        $gate = $this->gate(guard: new SterileLoopGuard());
        for ($i = 0; $i < 3; ++$i) {
            self::assertStringStartsWith('Progress recovery:', (string) $gate->refuse($tool, $arguments));
        }
        self::assertCount(3, $this->callsOf($tool), 'the gate keeps each one, also with no bridge around it');

        $this->progress();

        self::assertNull($gate->refuse($tool, $arguments), 'the session progressed: the call is judged on its own');
        self::assertFalse($gate->recoveryRefusalWasHidden($tool));
    }

    /** The control: the same operations, called for what the recovery admits, run. */
    public function testWhatTheRecoveryAdmitsStillRuns(): void
    {
        $door = $this->door($this->gate());
        $door->callTool('agent_result', ['session' => 'own', 'seq' => $this->callSeq]);
        $door->callTool('agent_argument', ['session' => 'own', 'seq' => $this->callSeq, 'argument' => 'content']);
        $door->callTool('materialize', []);

        self::assertSame(['agent_result', 'agent_argument', 'materialize'], $this->ran);
    }

    /** What the campaign lost: a model that mistypes its target reads why, corrects it and ends with an answer. */
    public function testALegThatMistypesItsTargetGoesOnToItsAnswer(): void
    {
        $script = [
            ['agent_result', ['session' => 'own-', 'seq' => $this->callSeq]],
            ['agent_argument', ['session' => 'own', 'seq' => 999]],
            ['materialize', ['dry_run' => true]],
            ['agent_result', ['session' => 'own', 'seq' => $this->callSeq]],
        ];
        $heard = [];
        $llm = $this->createMock(LlmService::class);
        $llm->expects(self::exactly(5))->method('generateResponse')->willReturnCallback(
            static function (string $prompt, array $tools, array $messages) use (&$script, &$heard): array {
                $heard[] = $messages[array_key_last($messages)]['content'];
                $next = array_shift($script);

                return $next === null
                    ? ['role' => 'assistant', 'content' => 'Recovered the recorded result.']
                    : ['role' => 'assistant', 'content' => '', 'tool_calls' => [['id' => uniqid('call'), 'type' => 'function',
                        'function' => ['name' => $next[0], 'arguments' => json_encode($next[1])]]]];
            },
        );
        $loop = new AgentOrchestrator($llm, $this->door($this->gate()), maxSteps: 6);

        self::assertStringEndsWith('Recovered the recorded result.', $loop->run('Continue'));
        self::assertSame(RunEnd::FinalAnswer, $loop->termination()?->reason);
        foreach ([1, 2, 3] as $after) {
            self::assertStringContainsString('Progress recovery:', $heard[$after], 'the model reads why, and calls again');
        }
        self::assertStringNotContainsString('Progress recovery:', $heard[4]);
        self::assertSame(['agent_result'], $this->ran);
    }

    /** @return iterable<string, array{string, array<string, mixed>, string}> */
    public static function whatAnotherCauseRefuses(): iterable
    {
        yield 'an order not yet met' => ['order', ['session' => 'other', 'seq' => 2], 'required_first'];
        yield 'a contract nobody declares' => ['contract', [], SessionToolGate::UNJUDGEABLE];
        yield 'a scope this caller lacks' => ['scope', ['session' => 'other', 'seq' => 2], 'Missing required scope'];
        yield 'a tool taken off the table' => ['withdrawal', ['session' => 'other', 'seq' => 2], 'withdrawn from this session'];
        yield 'a decision that is a person\'s' => ['person', [], 'materialize'];
        yield 'a call that keeps failing on its own' => ['loop', ['session' => 'other', 'seq' => 2], 'No such record'];
    }

    /**
     * The stall stands, and the answer is another's: its classification is what it was.
     *
     * @param array<string, mixed> $arguments
     */
    #[DataProvider('whatAnotherCauseRefuses')]
    public function testAnEarlierCauseKeepsItsOwnClassification(string $cause, array $arguments, string $says): void
    {
        $tool = ['contract' => 'nobody_declares', 'person' => 'materialize'][$cause] ?? 'agent_result';
        $guard = new SterileLoopGuard();
        $gate = $this->gate($cause === 'person' ? AutonomyMode::Ask : AutonomyMode::Auto, $guard, $cause === 'order' ? new PrerequisiteGate(['required_first']) : null);
        $door = $this->door($gate, $cause === 'scope' ? [] : ['work:write']);
        if ($cause !== 'order') {
            // A refusal of the recovery right before it: its cause must not be what classifies the next one.
            self::assertStringStartsWith('Progress recovery:', (string) $gate->refuse($tool === 'nobody_declares' ? 'agent_result' : $tool, $tool === 'materialize' ? ['dry_run' => true] : ['seq' => 7]));
        }
        if ($cause === 'withdrawal') {
            $this->table->remove($tool, 'caller withdrew the operation');
        }
        if ($cause === 'loop') {
            $guard->anota($tool, $arguments, 'No such record', false);
            $guard->anota($tool, $arguments, 'No such record', false);
        }

        $refused = $this->refusal($door, $tool, $arguments);

        self::assertStringContainsString($says, $refused->getMessage());
        self::assertStringNotContainsString('Progress recovery:', $refused->getMessage());
        self::assertSame($cause !== 'scope', $refused instanceof ToolCallRefused);
        if ($refused instanceof ToolCallRefused) {
            self::assertSame(
                \in_array($cause, ['withdrawal', 'loop'], true),
                $refused->optionRemoved,
                'withdrawals and sterile-loop refusals return to the model without ending the leg',
            );
        }
        if (!\in_array($cause, ['scope', 'withdrawal'], true)) {
            // Those two are turned away before the gate is asked, so it still holds what it last judged.
            self::assertFalse($gate->recoveryRefusalWasHidden($tool));
            self::assertSame($cause === 'loop', $gate->refusalWasSterileLoop($tool));
        }
        self::assertSame([], $this->ran);
    }

    private function gate(AutonomyMode $mode = AutonomyMode::Auto, ?SterileLoopGuard $guard = null, ?PrerequisiteGate $order = null): SessionToolGate
    {
        $this->sessions->setMode('own', $mode);
        $session = $this->sessions->load('own');
        self::assertNotNull($session);

        return new SessionToolGate($this->sessions, $session, $this->operations, vigiaDeBucle: $guard, compuertaPrevia: $order);
    }

    /** @param list<string> $scopes */
    private function door(SessionToolGate $gate, array $scopes = ['work:write']): ConsentBridge
    {
        return new ConsentBridge($this->registry, gate: $gate, recorder: $gate, table: $this->table, authority: new ToolContext(principal: 'fixture', scopes: $scopes));
    }

    /** @param array<string, mixed> $arguments */
    private function refusal(ConsentBridge $door, string $tool, array $arguments): \Exception
    {
        try {
            $door->callTool($tool, $arguments);
        } catch (\Exception $refused) {
            return $refused;
        }
        self::fail("«{$tool}» was admitted");
    }

    /** @return list<array<string, mixed>> what the session keeps of the calls to one tool */
    private function callsOf(string $tool): array
    {
        return array_values(array_map(
            static fn (Event $event): array => $event->payload,
            array_filter($this->sessions->stream('own'), static fn (Event $event): bool => $event->type === 'session.tool_called' && $event->payload['tool'] === $tool),
        ));
    }

    private function stall(): void
    {
        $this->events->append(new Event(SessionStore::PREFIX . 'own', SessionToolGate::PROGRESS_STALLED, [], $this->events->nextSeq()));
    }

    private function progress(): void
    {
        $this->events->append(new Event(SessionStore::PREFIX . 'own', 'session.evidence_recorded', ['predicate' => 'verified', 'subject' => 'artifact'], $this->events->nextSeq()));
    }

    /** A declared mutation whose rehearsal a signed certificate lowers to a read, for this very handler. */
    private function certifiedRehearsal(): Operation
    {
        $pair = sodium_crypto_sign_keypair();
        $handler = static fn (array $input): array => ['ok' => true];
        $to = EffectProfile::readOnly();
        $certificate = (new DescentCertificate(
            verifier: 'fixture',
            operation: 'materialize',
            predicate: ['dry_run' => true],
            covers: ['mutation', 'reversibility', 'authority', 'subject'],
            to: $to,
            handlerSha256: (string) (new Operation('materialize', 'To read its digest', $handler))->handlerDigest(),
            verifierPublicKey: base64_encode(sodium_crypto_sign_publickey($pair)),
        ))->signedWith(sodium_crypto_sign_secretkey($pair));

        return new Operation('materialize', 'Write an artifact', $handler, mutating: true, effects: new EffectProfile(
            Mutation::Persistent,
            Externality::None,
            Reversibility::Compensatable,
            Authority::Read,
            subject: Subject::Data,
            rollbackContract: 'Remove the artifact',
            descents: [new Descent('dry_run', true, $to, 'The rehearsal prints and returns', $certificate)],
        ));
    }

    /** A launch that is no declared mutation, and is a read when it is only rehearsed. */
    private function executableRehearsal(): Operation
    {
        return new DryRunOperation('deploy', 'Launch governed work', static fn (): array => ['ok' => true], effects: new EffectProfile(
            Mutation::Persistent,
            Externality::None,
            Reversibility::ManualRecovery,
            Authority::Read,
            subject: Subject::Executable,
        ));
    }
}
