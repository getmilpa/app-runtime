<?php

/**
 * This file is part of milpa/app-runtime — the runtime an app composes to expose its operations.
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
use Milpa\AppRuntime\Agent\SessionProgressProbe;
use Milpa\AppRuntime\Agent\SessionToolGate;
use Milpa\AppRuntime\Agent\SterileLoopGuard;
use Milpa\AppRuntime\Agent\SubAgentSpawner;
use Milpa\Command\Effect\Authority;
use Milpa\Command\Effect\EffectProfile;
use Milpa\Command\Effect\Externality;
use Milpa\Command\Effect\Mutation;
use Milpa\Command\Effect\Reversibility;
use Milpa\Command\Effect\Subject;
use Milpa\Command\Operation;
use Milpa\EventStore\Event;
use Milpa\EventStore\InMemoryEventStore;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * D-03 (greenhouse decisions/0187): the house PRESCRIBES after a stall, it does not only diagnose.
 *
 * The ProgressReceipt (0452) detected a stall and worded the forced choice, but a tool call still
 * passed as «acting» — including one more read. These cases pin the second half: while a stall stands
 * unanswered by an action, the gate refuses a non-mutating (explore/inspect) call and lets the
 * recovery moves through; recorded semantic progress clears it.
 */
final class SessionToolGateRecoveryTest extends TestCase
{
    private InMemoryEventStore $events;

    public function testWithoutAStallAReadPasses(): void
    {
        $gate = $this->gate();
        self::assertNull($gate->refuse('inspect', []), 'no stall, no restriction — a read passes as before');
    }

    /** THE LEVER: a stall standing unanswered refuses the next read and names the moves that remain. */
    public function testAStallRefusesTheNextRead(): void
    {
        $gate = $this->gate();
        $this->recordStall();

        $refusal = $gate->refuse('inspect', []);

        self::assertNotNull($refusal);
        self::assertStringContainsString('recovery', strtolower($refusal));
        self::assertStringContainsString('materialize', $refusal);
    }

    /** A mutating call IS the recovery and passes untouched even while the stall stands. */
    public function testAStallDoesNotRefuseAMutatingAction(): void
    {
        $gate = $this->gate();
        $this->recordStall();

        $refusal = $gate->refuse('materialize', []);

        // In auto mode a mutating call passes; whatever the gate returns, it is NOT the recovery refusal.
        if ($refusal !== null) {
            self::assertStringNotContainsString('more reading is not on the table', $refusal);
        } else {
            self::assertNull($refusal);
        }
    }

    /** A real mutating action recorded after the stall clears recovery — the next read passes again. */
    public function testAMutatingActionAfterTheStallClearsRecovery(): void
    {
        $gate = $this->gate();
        $this->recordStall();
        $this->store->recordToolCall('s-1', 'materialize', [], '{"ok":true}', true, true);

        self::assertNull($gate->refuse('inspect', []), 'acting cleared the stall; reading is allowed again');
    }

    public function testUnknownOrEmptyObservationsDoNotClearRecoveryButProofDoes(): void
    {
        $gate = $this->gate();
        $this->recordStall();
        foreach ([false, true] as $known) {
            $seq = $this->store->recordEffectObservation('s-1', 'materialize', [], new \Milpa\Agent\EffectObservation('files', $known));
            $this->store->recordToolCall('s-1', 'materialize', [], '{}', mutating: true, effectObservationSeq: $seq);
            self::assertNotNull($gate->refuse('inspect', []));
        }
        $seq = $this->store->recordEffectObservation('s-1', 'test', [], new \Milpa\Agent\EffectObservation('tests', true, [], [hash('sha256', 'proof')]));
        $this->store->recordToolCall('s-1', 'test', [], '{}', effectObservationSeq: $seq);
        self::assertNull($gate->refuse('inspect', []));
    }

    /** A confirmation-only call did not act, so it does not clear recovery. */
    public function testAConfirmationOnlyCallDoesNotClearRecovery(): void
    {
        $gate = $this->gate();
        $this->recordStall();
        $this->store->recordToolCall('s-1', 'materialize', [], '{"ok":true}', true, true, null, true);

        self::assertNotNull($gate->refuse('inspect', []), 'asking is not acting; the stall still stands');
    }

    /** @return iterable<string, array{bool, string}> */
    public static function failedMutations(): iterable
    {
        yield 'dispatch failed' => [false, '{"ok":true}'];
        yield 'operation refused' => [true, '{"ok":false}'];
    }

    #[DataProvider('failedMutations')]
    public function testAFailedMutationDoesNotClearRecovery(bool $ok, string $result): void
    {
        $gate = $this->gate();
        $this->recordStall();
        $this->store->recordToolCall('s-1', 'materialize', [], $result, $ok, true);

        self::assertNotNull($gate->refuse('inspect', []), 'a failed write is not progress');
    }

    /** @return iterable<string, array{string, array<string, mixed>}> */
    public static function semanticProgress(): iterable
    {
        yield 'evidence recorded' => ['session.evidence_recorded', ['predicate' => 'verified', 'subject' => 'artifact']];
        yield 'todo completed' => ['session.todo_changed', ['id' => 'unit', 'status' => 'done']];
    }

    /** @param array<string, mixed> $payload */
    #[DataProvider('semanticProgress')]
    public function testRecordedSemanticProgressClearsRecovery(string $type, array $payload): void
    {
        $gate = $this->gate();
        $this->recordStall();
        $this->events->append(new Event(SessionStore::PREFIX . 's-1', $type, $payload, $this->events->nextSeq()));

        self::assertNull($gate->refuse('inspect', []));
    }

    public function testProgressBeforeTheLatestStallDoesNotClearIt(): void
    {
        $gate = $this->gate();
        $this->recordStall();
        $this->store->recordToolCall('s-1', 'materialize', [], '{"ok":true}', true, true);
        $this->recordStall();

        self::assertNotNull($gate->refuse('inspect', []));
    }

    public function testSuccessfulReadingDoesNotClearRecovery(): void
    {
        $gate = $this->gate();
        $this->recordStall();
        $this->store->recordToolCall('s-1', 'inspect', [], '{"ok":true}', true, false);

        self::assertNotNull($gate->refuse('inspect', []));
    }

    public function testDebtAloneDoesNotClearRecovery(): void
    {
        $gate = $this->gate();
        $this->recordStall();
        $this->events->append(new Event(SessionStore::PREFIX . 's-1', 'session.debt_signaled', ['digest' => 'gap'], $this->events->nextSeq()));

        self::assertNotNull($gate->refuse('inspect', []));
    }

    public function testStallDoesNotBlockDelegationAsAReadAndKeepsConfirmationAndLoopGuardIntact(): void
    {
        $this->events = new InMemoryEventStore();
        $this->store = new SessionStore($this->events);
        $this->store->start('s-1', 'Build the domain', AutonomyMode::Auto);
        $spawner = new SubAgentSpawner(
            $this->store,
            's-1',
            static fn (): array => throw new \LogicException('gate checks contracts without running children'),
        );
        $this->store->start('s-1.sub-abc123', 'Child task', AutonomyMode::Auto, parentId: 's-1');
        $this->recordStall();

        // Without prior grant, agent_spawn and agent_resume reach confirmation (not progress recovery).
        $sessionBeforeGrant = $this->store->load('s-1');
        self::assertNotNull($sessionBeforeGrant);
        $gateBeforeGrant = new SessionToolGate(
            $this->store,
            $sessionBeforeGrant,
            [$this->readOp(), $this->mutatingOp()],
            contractProducers: [$spawner],
        );
        $ask = $gateBeforeGrant->refuse('agent_spawn', ['brief' => 'Build plugin']);
        self::assertNotNull($ask);
        self::assertStringNotContainsString('Progress recovery:', $ask);
        self::assertStringNotContainsString('more reading is not on the table', $ask);
        self::assertFalse($gateBeforeGrant->recoveryRefusalWasHidden('agent_spawn'));
        self::assertSame('perm:agent_spawn', $this->store->load('s-1')?->question?->id);
        $this->store->answer('s-1', 'perm:agent_spawn', 'sí');
        $this->store->grant('s-1', 'agent_spawn');

        $sessionBeforeResumeGrant = $this->store->load('s-1');
        self::assertNotNull($sessionBeforeResumeGrant);
        $gateBeforeResumeGrant = new SessionToolGate(
            $this->store,
            $sessionBeforeResumeGrant,
            [$this->readOp(), $this->mutatingOp()],
            contractProducers: [$spawner],
        );
        $askResume = $gateBeforeResumeGrant->refuse('agent_resume', ['sub_session' => 's-1.sub-abc123']);
        self::assertNotNull($askResume);
        self::assertStringNotContainsString('Progress recovery:', $askResume);
        self::assertStringNotContainsString('more reading is not on the table', $askResume);
        self::assertFalse($gateBeforeResumeGrant->recoveryRefusalWasHidden('agent_resume'));
        self::assertSame('perm:agent_resume', $this->store->load('s-1')?->question?->id);
        $this->store->answer('s-1', 'perm:agent_resume', 'sí');
        $this->store->grant('s-1', 'agent_resume');
        $sessionAfterGrant = $this->store->load('s-1');
        self::assertNotNull($sessionAfterGrant);
        $loopGuard = new SterileLoopGuard();
        $gateAfterGrant = new SessionToolGate(
            $this->store,
            $sessionAfterGrant,
            [$this->readOp(), $this->mutatingOp()],
            vigiaDeBucle: $loopGuard,
            contractProducers: [$spawner],
        );

        self::assertSame(
            ['inspect', 'agent_message', 'agent_roles'],
            $gateAfterGrant->recoveryHiddenTools(['inspect', 'materialize', 'agent_spawn', 'agent_resume', 'agent_message', 'agent_roles']),
        );
        self::assertNull($gateAfterGrant->refuse('agent_spawn', ['brief' => 'Build plugin']));
        self::assertNull($gateAfterGrant->refuse('agent_resume', ['sub_session' => 's-1.sub-abc123']));
        self::assertStringStartsWith('Progress recovery:', (string) $gateAfterGrant->refuse('inspect', []));
        self::assertStringStartsWith('Progress recovery:', (string) $gateAfterGrant->refuse('agent_message', ['to' => 's-1.sub-abc123', 'message' => 'note']));
        self::assertStringStartsWith('Progress recovery:', (string) $gateAfterGrant->refuse('agent_roles', []));

        // Negative control: recording a successful agent_spawn (mutating: false) does not clear the stall on its own.
        $gateAfterGrant->recorded('agent_spawn', ['brief' => 'Build plugin'], '{"ok":true,"report":"done","sub_session":"s-1.sub-abc123","steps":1}', true);
        self::assertStringStartsWith('Progress recovery:', (string) $gateAfterGrant->refuse('inspect', []));

        // Negative control: SterileLoopGuard still stops repeated identical failed agent_spawn calls during a stall.
        // The arguments fail for a reason only the delegation knows: an undeclared role is refused before the guard is asked
        // (greenhouse decisions/0571), and would answer here in its place.
        $badArgs = ['brief' => 'Build plugin', 'first' => ['capabilities_enable']];
        $failed = '{"ok":false,"error":"a sub-agent cannot run «capabilities_enable» first"}';
        $gateAfterGrant->recorded('agent_spawn', $badArgs, $failed, false);
        self::assertNull($gateAfterGrant->refuse('agent_spawn', $badArgs), 'one failure is not a loop');
        $gateAfterGrant->recorded('agent_spawn', $badArgs, $failed, false);
        $loopRefusal = $gateAfterGrant->refuse('agent_spawn', $badArgs);
        self::assertNotNull($loopRefusal);
        self::assertStringContainsString('cannot run «capabilities_enable» first', $loopRefusal);
        self::assertFalse($gateAfterGrant->refusalWasForeknown('agent_spawn'));
        self::assertTrue($gateAfterGrant->refusalWasSterileLoop('agent_spawn'));
    }

    public function testStallAllowsRouteObserveWhileKeepingOtherReadsBlockedAndLoopGuarded(): void
    {
        $this->events = new InMemoryEventStore();
        $this->store = new SessionStore($this->events);
        $this->store->start('s-1', 'Serve GET /blog', AutonomyMode::Auto);
        $this->recordStall();
        $session = $this->store->load('s-1');
        self::assertNotNull($session);

        $routeObserve = new Operation('route:observe', 'Observe route', static fn (): array => ['ok' => true], effects: EffectProfile::readOnly());
        $gate = new SessionToolGate(
            $this->store,
            $session,
            [$this->readOp(), $this->mutatingOp(), $routeObserve],
            vigiaDeBucle: new SterileLoopGuard(),
        );

        self::assertSame(['inspect'], $gate->recoveryHiddenTools(['inspect', 'route_observe', 'materialize']));
        self::assertNull($gate->refuse('route_observe', ['path' => '/blog']));
        self::assertStringStartsWith('Progress recovery:', (string) $gate->refuse('inspect', []));

        // Negative control: succeeding route:observe alone does not clear recovery for ordinary reads.
        $gate->recorded('route_observe', ['path' => '/blog'], '{"ok":true,"observed":[{"route":"GET /blog","status":500}]}', true);
        self::assertStringStartsWith('Progress recovery:', (string) $gate->refuse('inspect', []));

        // Negative control: repeated identical failing route:observe calls are still caught by SterileLoopGuard.
        $badPath = ['path' => '/<path>'];
        $gate->recorded('route_observe', $badPath, '{"ok":false,"error":"form placeholder"}', true);
        $gate->recorded('route_observe', $badPath, '{"ok":false,"error":"form placeholder"}', true);
        $loop = $gate->refuse('route_observe', $badPath);
        self::assertNotNull($loop);
        self::assertStringContainsString('form placeholder', $loop);
        self::assertTrue($gate->refusalWasSterileLoop('route_observe'));
    }

    // --- helpers ---

    private SessionStore $store;

    private function gate(): SessionToolGate
    {
        $this->events = new InMemoryEventStore();
        $this->store = new SessionStore($this->events);
        $this->store->start('s-1', 'goal', AutonomyMode::Auto);
        $session = $this->store->load('s-1');
        self::assertNotNull($session);

        return new SessionToolGate($this->store, $session, [$this->readOp(), $this->mutatingOp()]);
    }

    private function recordStall(): void
    {
        $this->events->append(new Event(
            SessionStore::PREFIX . 's-1',
            SessionProgressProbe::EVENT,
            ['atStep' => 0, 'receipt' => []],
            $this->events->nextSeq(),
        ));
    }

    private function readOp(): Operation
    {
        return new Operation(
            name: 'inspect',
            description: 'reads and reports, changes nothing',
            handler: static fn (): array => ['ok' => true],
            effects: EffectProfile::readOnly(),
        );
    }

    private function mutatingOp(): Operation
    {
        return new Operation(
            name: 'materialize',
            description: 'writes an artifact',
            handler: static fn (): array => ['ok' => true],
            mutating: true,
            effects: new EffectProfile(
                mutation: Mutation::Persistent,
                externality: Externality::None,
                reversibility: Reversibility::Compensatable,
                authority: Authority::WriteAsUser,
                subject: Subject::Data,
                rollbackContract: 'delete the file',
            ),
        );
    }
}
