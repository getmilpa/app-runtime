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

use Milpa\Agent\EffectObservation;
use Milpa\Agent\Evidence;
use Milpa\Agent\EvidenceKind;
use Milpa\Agent\PendingQuestion;
use Milpa\Agent\SessionStore;
use Milpa\Agent\Todo;
use Milpa\AiGateway\RunEnd;
use Milpa\AppRuntime\Agent\FileEffectObserver;
use Milpa\AppRuntime\Agent\RecoverySourcePageTargets;
use Milpa\AppRuntime\Agent\SessionProgressProbe;
use Milpa\AppRuntime\Agent\SessionProgressRecovery;
use Milpa\AppRuntime\Agent\SessionToolGate;
use Milpa\AppRuntime\Agent\SubAgentSpawner;
use Milpa\AppRuntime\Operations\DryRunOperation;
use Milpa\AppRuntime\Operations\SessionArgumentOperation;
use Milpa\AppRuntime\Operations\SessionResultOperation;
use Milpa\Command\Effect\Authority;
use Milpa\Command\Effect\EffectProfile;
use Milpa\Command\Effect\Externality;
use Milpa\Command\Effect\Mutation;
use Milpa\Command\Effect\ProfileComposition;
use Milpa\Command\Effect\Reversibility;
use Milpa\Command\Effect\Subject;
use Milpa\Command\Operation;
use Milpa\EventStore\Event;
use Milpa\EventStore\EventStoreInterface;
use Milpa\EventStore\InMemoryEventStore;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Recovery reads the current session progress and allows only the applicable history readers during a stall.
 */
final class SessionProgressRecoveryTest extends TestCase
{
    private InMemoryEventStore $events;
    private SessionStore $store;
    private SessionProgressRecovery $recovery;
    private int $callSeq;

    protected function setUp(): void
    {
        $this->events = new InMemoryEventStore();
        $this->store = new SessionStore($this->events);
        $this->store->start('s', 'Build Blog.');
        $this->callSeq = $this->store->recordToolCall('s', 'read', ['file' => 'a'], 'content');
        $session = $this->store->load('s');
        self::assertNotNull($session);
        $this->recovery = new SessionProgressRecovery($this->store, $session);
    }

    public function testTheSameRecoverySeesAStallAndTheLaterMutationThatClearsIt(): void
    {
        $read = new Operation('read', 'Read.', null, effects: EffectProfile::readOnly());
        $write = new Operation('write', 'Write.', null, mutating: true);
        $journal = new Operation('log', 'Append.', null);
        $tools = ['read' => $read, 'log' => $journal, 'write' => $write];
        $resolve = static fn (string $name): ?Operation => $tools[$name] ?? null;
        $isJournal = static fn (Operation $op): bool => $op === $journal;
        $offered = ['read', 'write', 'log', 'unknown'];

        self::assertSame([], $this->recovery->hiddenTools($offered, $resolve, $isJournal));
        self::assertNull($this->recovery->refusal($read, [], null));
        $this->stall();
        self::assertSame(['read'], $this->recovery->hiddenTools($offered, $resolve, $isJournal));
        self::assertStringStartsWith('Progress recovery:', (string) $this->recovery->refusal($read, [], null));
        self::assertNotNull($this->recovery->refusal($write, [], new ProfileComposition(EffectProfile::readOnly(), [])));

        $this->store->recordToolCall('s', 'write', [], 'failed', false, true);
        $this->store->recordToolCall('s', 'write', [], 'pending', true, true, awaitingConfirmation: true);
        self::assertTrue($this->recovery->context($offered, $resolve)['active']);
        $this->store->recordToolCall('s', 'write', [], 'done', true, true);
        self::assertFalse($this->recovery->context($offered, $resolve)['active']);
        self::assertSame([], $this->recovery->hiddenTools($offered, $resolve, $isJournal));
        self::assertNull($this->recovery->refusal($read, [], null));
    }

    public function testOnlyTypedReadersOfAnActualCallOfThisSessionCanRecoverItsBytes(): void
    {
        $this->stall();
        $args = new SessionArgumentOperation('archive:input', 'Arguments.', null, effects: EffectProfile::readOnly());
        $result = new SessionResultOperation('archive:output', 'Result.', null, effects: EffectProfile::readOnly());
        $ordinary = new Operation('agent:result', 'Generic read.', null, effects: EffectProfile::readOnly());
        $tools = ['input' => $args, 'output' => $result, 'agent_result' => $ordinary];
        $resolve = static fn (string $name): ?Operation => $tools[$name] ?? null;
        self::assertSame([
            'active' => true,
            'result_readers' => ['output'],
            'argument_readers' => ['input'],
        ], $this->recovery->context(array_keys($tools), $resolve));
        self::assertSame(['agent_result'], $this->recovery->hiddenTools(array_keys($tools), $resolve, static fn (): bool => false));
        $own = ['session' => 's', 'seq' => $this->callSeq];
        self::assertNotNull($this->recovery->refusal($ordinary, $own, null));
        foreach ([$result, $args] as $reader) {
            self::assertNull($this->recovery->refusal($reader, $own, null));
            self::assertNotNull($this->recovery->refusal($reader, ['session' => 'other', 'seq' => $this->callSeq], null));
            self::assertNotNull($this->recovery->refusal($reader, ['session' => 's', 'seq' => $this->callSeq + 1], null));
            self::assertNotNull($this->recovery->refusal($reader, ['session' => 's', 'seq' => (string) $this->callSeq], null));
        }
    }

    public function testAReaderCannotClaimAnUnverifiableCallWhenTheLedgerBecomesUnavailable(): void
    {
        $this->stall();
        $session = $this->store->load('s');
        self::assertNotNull($session);
        $events = $this->createMock(EventStoreInterface::class);
        $events->expects(self::exactly(3))->method('replay')->willReturnOnConsecutiveCalls(
            $this->store->stream('s'),
            self::throwException(new \RuntimeException('Cannot verify the requested sequence.')),
            self::throwException(new \RuntimeException('Cannot check for a stall.')),
        );
        $recovery = new SessionProgressRecovery(new SessionStore($events), $session);
        $reader = new SessionResultOperation('history', 'Read a result.', null, effects: EffectProfile::readOnly());
        $blocked = $recovery->refusal($reader, ['session' => 's', 'seq' => $this->callSeq], null);
        self::assertStringStartsWith('Progress recovery:', (string) $blocked);
        self::assertNull($recovery->context([], static fn (): ?Operation => null)['active']);
    }

    public function testStalledSessionAllowsExecutableDelegationWhileKeepingReadsAndUnclassifiedClosed(): void
    {
        $this->stall();
        $spawner = new SubAgentSpawner(
            $this->store,
            's',
            static fn (): array => throw new \LogicException('contract lookup must not execute a child'),
        );
        $spawn = $spawner->operation();
        $resume = $spawner->resumeOperation();
        $message = $spawner->messageOperation();
        $roles = $spawner->rolesOperation();
        $unclassified = new Operation('unclassified', 'No declared effect profile.', null);
        $rehearsedExec = new Operation(
            'rehearsed_exec',
            'Mutating executable operation.',
            null,
            mutating: true,
            effects: new EffectProfile(
                Mutation::Persistent,
                Externality::None,
                Reversibility::Irreversible,
                Authority::WriteAsUser,
                subject: Subject::Executable,
            ),
        );
        $ephemeralExec = new Operation(
            'ephemeral_exec',
            'Non-mutating ephemeral executable operation.',
            null,
            mutating: false,
            effects: new EffectProfile(
                Mutation::Ephemeral,
                Externality::None,
                Reversibility::ManualRecovery,
                Authority::WriteAsUser,
                subject: Subject::Executable,
            ),
        );
        $dryRunExec = new DryRunOperation(
            'dry_run_exec',
            'Non-mutating executable operation supporting dry-run rehearsal.',
            null,
            mutating: false,
            effects: new EffectProfile(
                Mutation::Persistent,
                Externality::None,
                Reversibility::Irreversible,
                Authority::WriteAsUser,
                subject: Subject::Executable,
            ),
        );
        $unknownMutationExec = new Operation(
            'unknown_mut_exec',
            'Unknown mutation on executable subject.',
            null,
            mutating: false,
            effects: new EffectProfile(
                Mutation::Unknown,
                Externality::None,
                Reversibility::Irreversible,
                Authority::WriteAsUser,
                subject: Subject::Executable,
            ),
        );
        $unknownSubjectMut = new Operation(
            'unknown_subj_mut',
            'Persistent mutation on unknown subject.',
            null,
            mutating: false,
            effects: new EffectProfile(
                Mutation::Persistent,
                Externality::None,
                Reversibility::Irreversible,
                Authority::WriteAsUser,
                subject: Subject::Unknown,
            ),
        );
        $configSubjectMut = new Operation(
            'config_subj_mut',
            'Persistent mutation on configuration subject.',
            null,
            mutating: false,
            effects: new EffectProfile(
                Mutation::Persistent,
                Externality::None,
                Reversibility::Irreversible,
                Authority::WriteAsUser,
                subject: Subject::Configuration,
            ),
        );

        $tools = [
            'agent_spawn' => $spawn,
            'agent_resume' => $resume,
            'agent_message' => $message,
            'agent_roles' => $roles,
            'unclassified' => $unclassified,
            'rehearsed_exec' => $rehearsedExec,
            'ephemeral_exec' => $ephemeralExec,
            'dry_run_exec' => $dryRunExec,
            'unknown_mut_exec' => $unknownMutationExec,
            'unknown_subj_mut' => $unknownSubjectMut,
            'config_subj_mut' => $configSubjectMut,
        ];
        $resolve = static fn (string $name): ?Operation => $tools[$name] ?? null;
        $neverOwnLog = static fn (): bool => false;

        // Positive controls: declared non-mutating executable contracts stay visible and are not refused as reads.
        self::assertSame(
            ['agent_message', 'agent_roles', 'unclassified', 'unknown_mut_exec', 'unknown_subj_mut', 'config_subj_mut'],
            $this->recovery->hiddenTools(array_keys($tools), $resolve, $neverOwnLog),
        );
        self::assertNull($this->recovery->refusal($spawn, ['brief' => 'implement domain'], null));
        self::assertNull($this->recovery->refusal($resume, ['sub_session' => 's.sub-123456'], null));
        self::assertNull($this->recovery->refusal($ephemeralExec, [], null));
        self::assertNull($this->recovery->refusal($dryRunExec, ['dry_run' => false], null));

        // Negative controls: dry-run rehearsal on non-mutating executable op, partial classifications,
        // data channels, reads, unclassified ops, rehearsed reads, and uncomposed writes all stay blocked.
        self::assertStringStartsWith('Progress recovery:', (string) $this->recovery->refusal($dryRunExec, ['dry_run' => true], null));
        self::assertStringStartsWith('Progress recovery:', (string) $this->recovery->refusal($unknownMutationExec, [], null));
        self::assertStringStartsWith('Progress recovery:', (string) $this->recovery->refusal($unknownSubjectMut, [], null));
        self::assertStringStartsWith('Progress recovery:', (string) $this->recovery->refusal($configSubjectMut, [], null));
        self::assertStringStartsWith('Progress recovery:', (string) $this->recovery->refusal($message, ['to' => 's.sub-123456', 'message' => 'hi'], null));
        self::assertStringStartsWith('Progress recovery:', (string) $this->recovery->refusal($roles, [], null));
        self::assertStringStartsWith('Progress recovery:', (string) $this->recovery->refusal($unclassified, [], null));
        self::assertStringStartsWith('Progress recovery:', (string) $this->recovery->refusal($rehearsedExec, ['dry_run' => true], new ProfileComposition(EffectProfile::readOnly(), [])));
        self::assertStringStartsWith('Progress recovery:', (string) $this->recovery->refusal($rehearsedExec, [], null));
    }

    /** @return iterable<string, array{string, \Closure(self): void, \Closure(self): void, bool}> what the refusal says, what the session did before the stall and after it, and whether that lifts it */
    public static function whatTheRefusalSaysOfEachMove(): iterable
    {
        $file = [];
        $landed = ['src/Post.php' => hash('sha256', 'post')];
        $nothing = static function (self $test): void {
        };
        $proposed = static fn (self $test) => $test->acts('implement', FileEffectObserver::compare($file, $landed, 'proposal'));
        $green = ['ok' => true, 'ran' => true, 'tests' => 1, 'assertions' => 1, 'errors' => 0, 'failures' => 0];
        $red = ['ok' => false, 'failures' => 1] + $green;
        $passes = static fn (self $test) => $test->acts('test', FileEffectObserver::compare($landed, $landed, 'proposal', FileEffectObserver::testEvidence('test', ['plugin' => 'Blog'], $landed, $green)));
        $fails = static fn (self $test) => $test->acts('test', FileEffectObserver::compare($landed, $landed, 'proposal', [], FileEffectObserver::testDiagnostics('test', ['plugin' => 'Blog'], $landed, $red)), false);

        yield 'an artifact' => ['materialize an artifact (create or edit it)', $nothing, $proposed, true];
        yield 'a promotion' => ['promote a trial', $proposed, static fn (self $test) => $test->acts('sandbox_promote', FileEffectObserver::compare($file, $landed, 'applied')), true];
        yield 'a test that passes' => ['a test that yields a new result or diagnostic', $nothing, $passes, true];
        yield 'a test that fails' => ['a test that yields a new result or diagnostic', $passes, $fails, true];
        yield 'the same pass again' => ['running it again over unchanged files records nothing new', $passes, $passes, false];
        yield 'the same failure again' => ['running it again over unchanged files records nothing new', $fails, $fails, false];
        yield 'a todo' => ['close a todo with its evidence', static fn (self $test) => $test->store->setTodo('s', new Todo('t1', 'Verify it')), static fn (self $test) => $test->store->completeTodo('s', 't1', new Evidence('e1', EvidenceKind::TestPassed, 'PostTest', 't1')), true];
        yield 'recorded bytes' => ['none of these records progress: recover recorded bytes', $nothing, static fn (self $test) => $test->store->recordToolCall('s', 'agent_result', ['session' => 's', 'seq' => $test->callSeq], 'bytes'), false];
        yield 'a question' => ['ask the human a decision', $nothing, static fn (self $test) => $test->store->ask('s', new PendingQuestion('q1', 'Which one?', ['a', 'b'])), false];
        yield 'debt' => ['declare framework debt', $nothing, static fn (self $test) => $test->events->append(new Event(SessionStore::PREFIX . 's', 'session.debt_signaled', ['kind' => 'framework'], $test->events->nextSeq())), false];
    }

    /**
     * THE REFUSAL SAYS WHAT LIFTS IT, AND WHAT IT NAMES DOES. It used to list asking and declaring debt beside writing,
     * and close with «recorded progress clears this»: a resident that did one of those was refused again with the same
     * words. Each move is made for real here, and judged by the receipt that judges the session.
     *
     * @param \Closure(self): void $before
     * @param \Closure(self): void $after
     */
    #[DataProvider('whatTheRefusalSaysOfEachMove')]
    public function testTheRefusalSaysWhatLiftsItAndWhatDoesNot(string $said, \Closure $before, \Closure $after, bool $lifts): void
    {
        $before($this);
        $this->stall();
        $refusal = (string) $this->recovery->refusal(new Operation('read', 'Read.', null, effects: EffectProfile::readOnly()), [], null);

        self::assertStringContainsString($said, $refusal);
        [$records, $others] = explode('Also open, though', $refusal, 2);
        self::assertStringContainsString($lifts || str_contains($said, 'again') ? $said : 'What records it:', $records);
        self::assertStringContainsString($lifts || str_contains($said, 'again') ? 'none of these records progress' : $said, $others);
        self::assertStringContainsString('read-only calls and probes stay refused until new progress is recorded', $refusal);

        $after($this);
        $this->assertRecovering(!$lifts, $said);
    }

    /** One call as the runtime leaves it: what was observed of it, then the call that did it. */
    private function acts(string $tool, EffectObservation $observed, bool $ok = true): void
    {
        self::assertTrue($observed->known);
        $seq = $this->store->recordEffectObservation('s', $tool, [], $observed);
        $this->store->recordToolCall('s', $tool, [], (string) json_encode(['ok' => $ok]), $ok, true, effectObservationSeq: $seq);
    }

    /** @return iterable<string, array{array<string, mixed>, bool}> how a turn ended, and whether its recovery goes on */
    public static function terminations(): iterable
    {
        foreach (RunEnd::cases() as $end) {
            yield $end->value => [['reason' => $end->value], $end === RunEnd::ContextBudgetExhausted];
        }
        yield 'a leg that never reached its loop' => [['reason' => 'unknown'], false];
        yield 'a record without a reason' => [[], false];
        yield 'a reason that only resembles the pause' => [['reason' => 'CONTEXT_BUDGET_EXHAUSTED'], false];
    }

    /**
     * A recovery belongs to the turn that stalled (getmilpa/framework#269): only the pause for the window, which the
     * same work goes on from, carries it into the next one.
     *
     * @param array<string, mixed> $payload
     */
    #[DataProvider('terminations')]
    public function testOnlyAContextPauseCarriesTheRecoveryIntoTheNextTurn(array $payload, bool $carried): void
    {
        $this->stall();
        $this->assertRecovering(true, 'the turn that stalled');

        $this->ends($payload);
        $this->assertRecovering($carried, 'the turn that follows');

        $this->stall();
        $this->assertRecovering(true, 'a stall of its own, however the one before ended');
        $this->store->recordToolCall('s', 'write', [], 'done', true, true);
        $this->assertRecovering(false, 'and progress still closes it');
    }

    /** What counts is the last end that was no pause, not the last end nor the first. */
    public function testARecoveryIsReadFromTheLastEndThatWasNoPause(): void
    {
        $pause = ['reason' => 'context_budget_exhausted'];
        $this->stall();
        $this->ends($pause);
        $this->ends($pause);
        $this->assertRecovering(true, 'two pauses in a row are still the same turn');

        $this->ends(['reason' => 'tool_refused']);
        $this->assertRecovering(false, 'the turn ended');
        $this->ends($pause);
        $this->assertRecovering(false, 'a later pause does not bring back a stall that ended before it');

        $this->stall();
        $this->ends(['reason' => 'final_answer']);
        $this->assertRecovering(false, 'and the second end closes the second stall');
    }

    /**
     * The probe that measures and the gate that refuses read one session: a turn starts recovering for both or for
     * neither. The probe says what it inherited in the checkpoint it leaves.
     *
     * @param array<string, mixed> $payload
     */
    #[DataProvider('terminations')]
    public function testTheProbeAndTheGateStartTheNextTurnInTheSameState(array $payload, bool $carried): void
    {
        $probe = new SessionProgressProbe($this->events, 's');
        for ($step = 0; $step < SessionProgressProbe::STALL_AFTER_CALLS; ++$step) {
            $this->events->append(new Event(SessionStore::PREFIX . 's', 'session.model_called', [], $this->events->nextSeq()));
            $measured = $probe->afterStep($step);
        }
        self::assertSame('pending', $measured['recovery'] ?? null);
        $probe->recordContextPause();
        $this->ends($payload);

        (new SessionProgressProbe($this->events, 's'))->recordContextPause();
        $stream = $this->store->stream('s');

        self::assertSame($carried, end($stream)->payload['recovering'] ?? null, 'the probe');
        $this->assertRecovering($carried, 'the gate');
    }

    public function testRouteObserveRemainsAllowedDuringProgressRecoveryWhileOtherReadsStayBlocked(): void
    {
        $this->stall();
        $routeObserve = new Operation('route:observe', 'Observe a live or trial route.', null, effects: EffectProfile::readOnly());
        $routesList = new Operation('routes:list', 'List declared routes.', null, effects: EffectProfile::readOnly());
        $tools = ['route_observe' => $routeObserve, 'routes_list' => $routesList];
        $resolve = static fn (string $name): ?Operation => $tools[$name] ?? null;

        self::assertSame(['routes_list'], $this->recovery->hiddenTools(['route_observe', 'routes_list'], $resolve, static fn (): bool => false));
        self::assertNull($this->recovery->refusal($routeObserve, ['path' => '/blog'], null));
        self::assertNull($this->recovery->refusal($routeObserve, ['path' => '/blog', 'workspace' => 'w1'], null));
        self::assertNull($this->recovery->refusal($routeObserve, ['path' => '/blog'], new ProfileComposition(EffectProfile::readOnly(), [])));
        self::assertStringStartsWith('Progress recovery:', (string) $this->recovery->refusal($routesList, [], null));
    }

    public function testSandboxListRemainsAllowedAndVisibleDuringProgressRecovery(): void
    {
        $this->stall();
        $sandboxList = new Operation('sandbox:list', 'List open trial workspaces.', null, effects: EffectProfile::readOnly());
        $sourceRead = new Operation('source:read', 'Read source file.', null, effects: EffectProfile::readOnly());
        $tools = ['sandbox_list' => $sandboxList, 'source_read' => $sourceRead];
        $resolve = static fn (string $name): ?Operation => $tools[$name] ?? null;

        self::assertSame(['source_read'], $this->recovery->hiddenTools(['sandbox_list', 'source_read'], $resolve, static fn (): bool => false));
        self::assertNull($this->recovery->refusal($sandboxList, [], null));
        self::assertNull($this->recovery->refusal($sandboxList, [], new ProfileComposition(EffectProfile::readOnly(), [])));
        self::assertStringStartsWith('Progress recovery:', (string) $this->recovery->refusal($sourceRead, [], null));

        // Recording sandbox:list does NOT clear recovery (progress checkpoint stays intact).
        $this->store->recordToolCall('s', 'sandbox_list', [], '{"ok":true,"trials":[]}', true, false);
        $this->assertRecovering(true, 'sandbox:list does not clear stall recovery');
    }

    public function testSourcePageContinuationAllowedOnlyForInPlayPathsWithPositiveOffset(): void
    {
        $sourcePage = new Operation('source:page', 'Read source pages.', null, effects: EffectProfile::readOnly());
        $otherRead = new Operation('source:read', 'Read source.', null, effects: EffectProfile::readOnly());
        $tools = ['source_page' => $sourcePage, 'source_read' => $otherRead];
        $resolve = static fn (string $name): ?Operation => $tools[$name] ?? null;

        // Baseline: with no incomplete page or failed edit, source:page stays hidden and refused.
        $this->stall();
        self::assertSame(['source_page', 'source_read'], $this->recovery->hiddenTools(['source_page', 'source_read'], $resolve, static fn (): bool => false));
        self::assertStringStartsWith('Progress recovery:', (string) $this->recovery->refusal($sourcePage, ['path' => 'src/Plugins/Panel/Panel.php', 'offset' => 7304], null));

        // Complete source:page read (next_offset === total_bytes, next_cursor === null) keeps source:page hidden and refused.
        $this->store->recordToolCall(
            's',
            'source_page',
            ['path' => 'src/Plugins/Done/Done.php', 'offset' => 0],
            (string) json_encode(['ok' => true, 'path' => 'src/Plugins/Done/Done.php', 'offset' => 0, 'next_offset' => 200, 'total_bytes' => 200, 'next_cursor' => null]),
            true,
            false,
        );
        self::assertSame(['source_page', 'source_read'], $this->recovery->hiddenTools(['source_page', 'source_read'], $resolve, static fn (): bool => false));
        self::assertStringStartsWith('Progress recovery:', (string) $this->recovery->refusal($sourcePage, ['path' => 'src/Plugins/Done/Done.php', 'offset' => 200], null));

        // Positive control A: incomplete source:page (offset: 0 -> next_offset: 7304) unblocks continuation on that path.
        $this->store->recordToolCall(
            's',
            'source_page',
            ['path' => 'src/Plugins/Panel/Panel.php', 'offset' => 0],
            (string) json_encode(['ok' => true, 'path' => 'src/Plugins/Panel/Panel.php', 'offset' => 0, 'next_offset' => 7304, 'total_bytes' => 14000, 'next_cursor' => 'tok']),
            true,
            false,
        );
        self::assertSame(['source_read'], $this->recovery->hiddenTools(['source_page', 'source_read'], $resolve, static fn (): bool => false));
        self::assertNull($this->recovery->refusal($sourcePage, ['path' => 'src/Plugins/Panel/Panel.php', 'offset' => 7304], null));

        // Single-fault negative controls while Panel.php is in play:
        // 1. offset === 0 stays refused.
        self::assertStringStartsWith('Progress recovery:', (string) $this->recovery->refusal($sourcePage, ['path' => 'src/Plugins/Panel/Panel.php', 'offset' => 0], null));
        // 2. omitted, negative, or non-int offset stays refused.
        self::assertStringStartsWith('Progress recovery:', (string) $this->recovery->refusal($sourcePage, ['path' => 'src/Plugins/Panel/Panel.php'], null));
        self::assertStringStartsWith('Progress recovery:', (string) $this->recovery->refusal($sourcePage, ['path' => 'src/Plugins/Panel/Panel.php', 'offset' => -1], null));
        self::assertStringStartsWith('Progress recovery:', (string) $this->recovery->refusal($sourcePage, ['path' => 'src/Plugins/Panel/Panel.php', 'offset' => '7304'], null));
        // 3. Untouched path with positive offset stays refused.
        self::assertStringStartsWith('Progress recovery:', (string) $this->recovery->refusal($sourcePage, ['path' => 'src/Plugins/Other/Other.php', 'offset' => 100], null));

        // Reading the final page clears incomplete status so source:page becomes hidden again!
        $this->store->recordToolCall(
            's',
            'source_page',
            ['path' => 'src/Plugins/Panel/Panel.php', 'offset' => 7304],
            (string) json_encode(['ok' => true, 'path' => 'src/Plugins/Panel/Panel.php', 'offset' => 7304, 'next_offset' => 14000, 'total_bytes' => 14000, 'next_cursor' => null]),
            true,
            false,
        );
        self::assertSame(['source_page', 'source_read'], $this->recovery->hiddenTools(['source_page', 'source_read'], $resolve, static fn (): bool => false));
        self::assertStringStartsWith('Progress recovery:', (string) $this->recovery->refusal($sourcePage, ['path' => 'src/Plugins/Panel/Panel.php', 'offset' => 7304], null));
        $this->assertRecovering(true, 'continuing source:page does not clear recovery');

        // Positive control B: failed edit on plugin/class unblocks continuation on that class's path only.
        $this->store->recordToolCall(
            's',
            'edit',
            ['plugin' => 'Panel', 'class' => 'Panel', 'edits' => [['find' => 'a', 'replace' => 'b']]],
            '{"ok":false,"error":"find not found"}',
            false,
            true,
        );
        self::assertSame(['source_read'], $this->recovery->hiddenTools(['source_page', 'source_read'], $resolve, static fn (): bool => false));
        self::assertNull($this->recovery->refusal($sourcePage, ['path' => 'src/Plugins/Panel/Panel.php', 'offset' => 7304], null));
        self::assertStringStartsWith('Progress recovery:', (string) $this->recovery->refusal($sourcePage, ['path' => 'src/Plugins/Panel/Panel.php', 'offset' => 0], null));
        self::assertStringStartsWith('Progress recovery:', (string) $this->recovery->refusal($sourcePage, ['path' => 'src/Plugins/Other/Other.php', 'offset' => 100], null));
        self::assertStringStartsWith('Progress recovery:', (string) $this->recovery->refusal($sourcePage, ['path' => 'src/Plugins/Panel/Other.php', 'offset' => 100], null));
    }

    public function testSourcePageContinuationEnforcesExactWorkspaceScopeTuple(): void
    {
        $sourcePage = new Operation('source:page', 'Read source pages.', null, effects: EffectProfile::readOnly());
        $this->stall();

        // 1. Trial-scoped pagination: SourcePageHandler returns `var/trials/A/copy/src/Plugins/Club/Services/Rules.php`.
        $this->store->recordToolCall(
            's',
            'source_page',
            ['workspace' => 'A', 'path' => 'src/Plugins/Club/Services/Rules.php', 'offset' => 0],
            (string) json_encode([
                'ok' => true,
                'path' => 'var/trials/A/copy/src/Plugins/Club/Services/Rules.php',
                'offset' => 0,
                'next_offset' => 91,
                'total_bytes' => 400,
                'next_cursor' => 'tok-a',
            ]),
            true,
            false,
        );

        // Positive controls: repeating exact `(workspace: A, relativePath)` or direct `var/trials/A/copy/...` is ALLOWED.
        self::assertNull($this->recovery->refusal($sourcePage, ['workspace' => 'A', 'path' => 'src/Plugins/Club/Services/Rules.php', 'offset' => 91], null));
        self::assertNull($this->recovery->refusal($sourcePage, ['path' => 'var/trials/A/copy/src/Plugins/Club/Services/Rules.php', 'offset' => 91], null));

        // Negative controls: house scope, sibling workspace B, or conflicting workspace vs path prefix are DENIED.
        self::assertStringStartsWith('Progress recovery:', (string) $this->recovery->refusal($sourcePage, ['path' => 'src/Plugins/Club/Services/Rules.php', 'offset' => 91], null));
        self::assertStringStartsWith('Progress recovery:', (string) $this->recovery->refusal($sourcePage, ['workspace' => 'B', 'path' => 'src/Plugins/Club/Services/Rules.php', 'offset' => 91], null));
        self::assertStringStartsWith('Progress recovery:', (string) $this->recovery->refusal($sourcePage, ['workspace' => 'B', 'path' => 'var/trials/A/copy/src/Plugins/Club/Services/Rules.php', 'offset' => 91], null));

        // 2. House-level pagination must NOT open trial copies.
        $this->store->recordToolCall(
            's',
            'source_page',
            ['path' => 'src/Plugins/Club/Services/Ledger.php', 'offset' => 0],
            (string) json_encode([
                'ok' => true,
                'path' => 'src/Plugins/Club/Services/Ledger.php',
                'offset' => 0,
                'next_offset' => 91,
                'total_bytes' => 400,
                'next_cursor' => 'tok-h',
            ]),
            true,
            false,
        );
        self::assertNull($this->recovery->refusal($sourcePage, ['path' => 'src/Plugins/Club/Services/Ledger.php', 'offset' => 91], null));
        self::assertStringStartsWith('Progress recovery:', (string) $this->recovery->refusal($sourcePage, ['workspace' => 'A', 'path' => 'src/Plugins/Club/Services/Ledger.php', 'offset' => 91], null));
        self::assertStringStartsWith('Progress recovery:', (string) $this->recovery->refusal($sourcePage, ['path' => 'var/trials/A/copy/src/Plugins/Club/Services/Ledger.php', 'offset' => 91], null));
    }

    public function testFailedAuthoringUsesExactSummarySubjectWithoutWildcardAndRefusesAmbiguousClass(): void
    {
        $sourcePage = new Operation('source:page', 'Read source pages.', null, effects: EffectProfile::readOnly());
        $tools = ['source_page' => $sourcePage];
        $resolve = static fn (string $name): ?Operation => $tools[$name] ?? null;
        $this->stall();

        // 1. Ambiguous-class refusal from EditHandler MUST open ZERO files (source_page stays hidden and all paths denied).
        $this->store->recordToolCall(
            's',
            'edit',
            ['plugin' => 'Club', 'class' => 'Rules', 'edits' => [['find' => 'a', 'replace' => 'b']]],
            (string) json_encode([
                'ok' => false,
                'error' => 'class «Rules» is ambiguous in plugin «Club» — pass a qualified name to pick one: Entities\\Rules, Services\\Rules',
            ]),
            false,
            true,
        );
        self::assertSame(['source_page'], $this->recovery->hiddenTools(['source_page'], $resolve, static fn (): bool => false));
        self::assertStringStartsWith('Progress recovery:', (string) $this->recovery->refusal($sourcePage, ['path' => 'src/Plugins/Club/Services/Rules.php', 'offset' => 50], null));
        self::assertStringStartsWith('Progress recovery:', (string) $this->recovery->refusal($sourcePage, ['path' => 'src/Plugins/Club/Entities/Rules.php', 'offset' => 50], null));

        // 2. When summary.subject is present on a trial-scoped failure, ONLY that exact (scope, subject) opens —
        // sibling Entities/Rules.php, tests/Plugins/Club/Services/Rules.php, house copy, and workspace B all stay DENIED.
        $this->store->recordToolCall(
            's',
            'implement',
            ['plugin' => 'Club', 'class' => 'Rules', 'workspace' => 'A'],
            (string) json_encode([
                'ok' => false,
                'ran_in_trial' => true,
                'workspace' => 'A',
                'summary' => ['subject' => 'src/Plugins/Club/Services/Rules.php'],
            ]),
            false,
            true,
        );
        self::assertSame([], $this->recovery->hiddenTools(['source_page'], $resolve, static fn (): bool => false));
        self::assertNull($this->recovery->refusal($sourcePage, ['workspace' => 'A', 'path' => 'src/Plugins/Club/Services/Rules.php', 'offset' => 50], null));
        self::assertNull($this->recovery->refusal($sourcePage, ['path' => 'var/trials/A/copy/src/Plugins/Club/Services/Rules.php', 'offset' => 50], null));
        self::assertStringStartsWith('Progress recovery:', (string) $this->recovery->refusal($sourcePage, ['workspace' => 'A', 'path' => 'src/Plugins/Club/Entities/Rules.php', 'offset' => 50], null));
        self::assertStringStartsWith('Progress recovery:', (string) $this->recovery->refusal($sourcePage, ['workspace' => 'A', 'path' => 'tests/Plugins/Club/Services/Rules.php', 'offset' => 50], null));
        self::assertStringStartsWith('Progress recovery:', (string) $this->recovery->refusal($sourcePage, ['path' => 'src/Plugins/Club/Services/Rules.php', 'offset' => 50], null));
        self::assertStringStartsWith('Progress recovery:', (string) $this->recovery->refusal($sourcePage, ['workspace' => 'B', 'path' => 'src/Plugins/Club/Services/Rules.php', 'offset' => 50], null));
    }

    public function testEditHunkAmbiguityAndAmbiguousWordInSearchTextDoNotHideSourcePage(): void
    {
        $sourcePage = new Operation('source:page', 'Read source pages.', null, effects: EffectProfile::readOnly());
        $tools = ['source_page' => $sourcePage];
        $resolve = static fn (string $name): ?Operation => $tools[$name] ?? null;
        $this->stall();

        // 1. EditPairs hunk ambiguity ("edit #1 is ambiguous") on a uniquely addressed class in explicit workspace w1.
        $this->store->recordToolCall(
            's',
            'edit',
            [
                'plugin' => 'Club',
                'class' => 'App\\Plugins\\Club\\Services\\Rules',
                'workspace' => 'w1234567890abcdef',
                'edits' => [['find' => 'return true;', 'replace' => 'return false;']],
            ],
            "edit #1 is ambiguous: `find` appears 2 times and must appear exactly once — widen it with surrounding lines",
            false,
            true,
        );
        self::assertSame([], $this->recovery->hiddenTools(['source_page'], $resolve, static fn (): bool => false));
        self::assertNull($this->recovery->refusal($sourcePage, ['workspace' => 'w1234567890abcdef', 'path' => 'src/Plugins/Club/Services/Rules.php', 'offset' => 91], null));
        self::assertStringStartsWith('Progress recovery:', (string) $this->recovery->refusal($sourcePage, ['path' => 'src/Plugins/Club/Services/Rules.php', 'offset' => 91], null));
        self::assertStringStartsWith('Progress recovery:', (string) $this->recovery->refusal($sourcePage, ['workspace' => 'wother1234567890', 'path' => 'src/Plugins/Club/Services/Rules.php', 'offset' => 91], null));

        // 2. Missing `find` whose searched text contains "not ambiguous" (or even a line resembling class ambiguity)
        // must NOT be mistaken for class-selection ambiguity.
        $this->store->recordToolCall(
            's',
            'edit',
            [
                'plugin' => 'Club',
                'class' => 'App\\Plugins\\Club\\Services\\Ledger',
                'workspace' => 'w1234567890abcdef',
                'edits' => [['find' => "not ambiguous\nclass «Ledger» is ambiguous in plugin «Club»", 'replace' => 'ok']],
            ],
            (string) json_encode([
                'ok' => false,
                'ran_in_trial' => true,
                'workspace' => 'w1234567890abcdef',
                'error' => "edit #1 matches nothing — this `find` does not appear in the file:\nnot ambiguous\nclass «Ledger» is ambiguous in plugin «Club»\n",
            ]),
            false,
            true,
        );
        self::assertNull($this->recovery->refusal($sourcePage, ['workspace' => 'w1234567890abcdef', 'path' => 'src/Plugins/Club/Services/Ledger.php', 'offset' => 64], null));
    }

    public function testHouseRootResolvesUniqueNestedBareClassWhileKeepingHomonymsClosed(): void
    {
        $root = sys_get_temp_dir() . '/milpa-recovery-tree-' . bin2hex(random_bytes(6));
        mkdir($root . '/var/trials/w1234567890abcdef/copy/src/Plugins/Club/Services', 0o700, true);
        mkdir($root . '/var/trials/w1234567890abcdef/copy/src/Plugins/Split/Entities', 0o700, true);
        mkdir($root . '/var/trials/w1234567890abcdef/copy/src/Plugins/Split/Services', 0o700, true);
        file_put_contents(
            $root . '/var/trials/w1234567890abcdef/copy/src/Plugins/Club/Services/Rules.php',
            "<?php\ndeclare(strict_types=1);\nnamespace App\\Plugins\\Club\\Services;\nfinal class Rules {}\n",
        );
        file_put_contents(
            $root . '/var/trials/w1234567890abcdef/copy/src/Plugins/Split/Entities/Item.php',
            "<?php\ndeclare(strict_types=1);\nnamespace App\\Plugins\\Split\\Entities;\nfinal class Item {}\n",
        );
        file_put_contents(
            $root . '/var/trials/w1234567890abcdef/copy/src/Plugins/Split/Services/Item.php',
            "<?php\ndeclare(strict_types=1);\nnamespace App\\Plugins\\Split\\Services;\nfinal class Item {}\n",
        );

        try {
            $sourcePage = new Operation('source:page', 'Read source pages.', null, effects: EffectProfile::readOnly());
            $tools = ['source_page' => $sourcePage];
            $resolve = static fn (string $name): ?Operation => $tools[$name] ?? null;

            $session = $this->store->load('s');
            self::assertNotNull($session);
            $recovery = new SessionProgressRecovery($this->store, $session, $root);
            $this->stall();

            // Ambiguous homonyms (Split\Entities\Item and Split\Services\Item) stay closed even on generic error text.
            $this->store->recordToolCall(
                's',
                'edit',
                ['plugin' => 'Split', 'class' => 'Item', 'workspace' => 'w1234567890abcdef'],
                'edit failed without subject',
                false,
                true,
            );
            self::assertSame(['source_page'], $recovery->hiddenTools(['source_page'], $resolve, static fn (): bool => false));
            self::assertStringStartsWith('Progress recovery:', (string) $recovery->refusal($sourcePage, ['workspace' => 'w1234567890abcdef', 'path' => 'src/Plugins/Split/Entities/Item.php', 'offset' => 50], null));
            self::assertStringStartsWith('Progress recovery:', (string) $recovery->refusal($sourcePage, ['workspace' => 'w1234567890abcdef', 'path' => 'src/Plugins/Split/Services/Item.php', 'offset' => 50], null));

            // Unique nested bare class `Rules` inside Club/Services/Rules.php resolves cleanly to that exact trial file.
            $this->store->recordToolCall(
                's',
                'edit',
                ['plugin' => 'Club', 'class' => 'Rules', 'workspace' => 'w1234567890abcdef'],
                'edit #1 matches nothing — this `find` does not appear in the file',
                false,
                true,
            );
            self::assertSame([], $recovery->hiddenTools(['source_page'], $resolve, static fn (): bool => false));
            self::assertNull($recovery->refusal($sourcePage, ['workspace' => 'w1234567890abcdef', 'path' => 'src/Plugins/Club/Services/Rules.php', 'offset' => 50], null));
            self::assertStringStartsWith('Progress recovery:', (string) $recovery->refusal($sourcePage, ['path' => 'src/Plugins/Club/Services/Rules.php', 'offset' => 50], null));
        } finally {
            exec('rm -rf ' . escapeshellarg($root));
        }
    }

    public function testWorkspaceNewPreservedVsAutoDiscardedAndContradictoryIdentities(): void
    {
        $sourcePage = new Operation('source:page', 'Read source pages.', null, effects: EffectProfile::readOnly());
        $tools = ['source_page' => $sourcePage];
        $resolve = static fn (string $name): ?Operation => $tools[$name] ?? null;

        // 1. workspace="new" surviving trial (ran_in_trial: true, workspace: w...) opens ONLY that surviving trial.
        $this->stall();
        $this->store->recordToolCall(
            's',
            'edit',
            ['plugin' => 'Club', 'class' => 'Rules', 'workspace' => 'new'],
            (string) json_encode([
                'ok' => false,
                'ran_in_trial' => true,
                'workspace' => 'w1111111111111111',
                'file' => 'src/Plugins/Club/Services/Rules.php',
                'error' => 'edit #1 matches nothing',
            ]),
            false,
            true,
        );
        self::assertSame([], $this->recovery->hiddenTools(['source_page'], $resolve, static fn (): bool => false));
        self::assertNull($this->recovery->refusal($sourcePage, ['workspace' => 'w1111111111111111', 'path' => 'src/Plugins/Club/Services/Rules.php', 'offset' => 91], null));
        self::assertStringStartsWith('Progress recovery:', (string) $this->recovery->refusal($sourcePage, ['path' => 'src/Plugins/Club/Services/Rules.php', 'offset' => 91], null), 'house must stay denied for surviving trial');
        self::assertStringStartsWith('Progress recovery:', (string) $this->recovery->refusal($sourcePage, ['workspace' => 'new', 'path' => 'src/Plugins/Club/Services/Rules.php', 'offset' => 91], null), '"new" is never a valid read target');

        // 2. Auto-discarded trial (workspace_discarded: true) must NEVER open the dead workspace id, only the live house copy.
        $this->ends(['reason' => 'final_answer']);
        $this->stall();
        $this->store->recordToolCall(
            's',
            'edit',
            ['plugin' => 'Club', 'class' => 'Rules'],
            (string) json_encode([
                'ok' => false,
                'workspace' => 'wdead1234567890ab',
                'workspace_discarded' => true,
                'file' => 'src/Plugins/Club/Services/Rules.php',
                'error' => 'edit #1 matches nothing',
            ]),
            false,
            true,
        );
        self::assertNull($this->recovery->refusal($sourcePage, ['path' => 'src/Plugins/Club/Services/Rules.php', 'offset' => 91], null));
        self::assertStringStartsWith('Progress recovery:', (string) $this->recovery->refusal($sourcePage, ['workspace' => 'wdead1234567890ab', 'path' => 'src/Plugins/Club/Services/Rules.php', 'offset' => 91], null));
        self::assertStringStartsWith('Progress recovery:', (string) $this->recovery->refusal($sourcePage, ['path' => 'var/trials/wdead1234567890ab/copy/src/Plugins/Club/Services/Rules.php', 'offset' => 91], null));

        // 3. Contradictory identities MUST fail closed and open NOTHING.
        $contradictions = [
            'mismatched explicit vs decoded workspace' => [
                ['plugin' => 'Club', 'class' => 'App\\Plugins\\Club\\Services\\Rules', 'workspace' => 'w1111111111111111'],
                ['ok' => false, 'ran_in_trial' => true, 'workspace' => 'w2222222222222222', 'file' => 'src/Plugins/Club/Services/Rules.php'],
            ],
            'both discarded and ran_in_trial' => [
                ['plugin' => 'Club', 'class' => 'App\\Plugins\\Club\\Services\\Rules'],
                ['ok' => false, 'ran_in_trial' => true, 'workspace_discarded' => true, 'workspace' => 'w1111111111111111', 'file' => 'src/Plugins/Club/Services/Rules.php'],
            ],
            'explicit workspace marked discarded' => [
                ['plugin' => 'Club', 'class' => 'App\\Plugins\\Club\\Services\\Rules', 'workspace' => 'w1111111111111111'],
                ['ok' => false, 'workspace_discarded' => true, 'workspace' => 'w1111111111111111', 'file' => 'src/Plugins/Club/Services/Rules.php'],
            ],
            'workspace new without survival or discard proof' => [
                ['plugin' => 'Club', 'class' => 'App\\Plugins\\Club\\Services\\Rules', 'workspace' => 'new'],
                ['ok' => false, 'workspace' => 'w1111111111111111', 'file' => 'src/Plugins/Club/Services/Rules.php'],
            ],
            'ran_in_trial without concrete workspace' => [
                ['plugin' => 'Club', 'class' => 'App\\Plugins\\Club\\Services\\Rules'],
                ['ok' => false, 'ran_in_trial' => true, 'file' => 'src/Plugins/Club/Services/Rules.php'],
            ],
            'subject trial prefix contradicts workspace' => [
                ['plugin' => 'Club', 'class' => 'App\\Plugins\\Club\\Services\\Rules', 'workspace' => 'w1111111111111111'],
                ['ok' => false, 'ran_in_trial' => true, 'workspace' => 'w1111111111111111', 'summary' => ['subject' => 'var/trials/w2222222222222222/copy/src/Plugins/Club/Services/Rules.php']],
            ],
            'discarded trial with var/trials subject prefix' => [
                ['plugin' => 'Club', 'class' => 'App\\Plugins\\Club\\Services\\Rules'],
                ['ok' => false, 'workspace_discarded' => true, 'workspace' => 'w1111111111111111', 'file' => 'var/trials/w1111111111111111/copy/src/Plugins/Club/Services/Rules.php'],
            ],
            'omitted workspace with unresolved trial workspace id' => [
                ['plugin' => 'Club', 'class' => 'App\\Plugins\\Club\\Services\\Rules'],
                ['ok' => false, 'workspace' => 'w1111111111111111', 'file' => 'src/Plugins/Club/Services/Rules.php'],
            ],
            'workspace new marked discarded' => [
                ['plugin' => 'Club', 'class' => 'App\\Plugins\\Club\\Services\\Rules', 'workspace' => 'new'],
                ['ok' => false, 'workspace' => 'w1111111111111111', 'workspace_discarded' => true, 'file' => 'src/Plugins/Club/Services/Rules.php'],
            ],
            'workspace NEW uppercase marked discarded' => [
                ['plugin' => 'Club', 'class' => 'App\\Plugins\\Club\\Services\\Rules', 'workspace' => ' NEW '],
                ['ok' => false, 'workspace' => 'w1111111111111111', 'workspace_discarded' => true, 'file' => 'src/Plugins/Club/Services/Rules.php'],
            ],
            'ran_in_trial false with var/trials path prefix and no workspace' => [
                ['plugin' => 'Club', 'class' => 'App\\Plugins\\Club\\Services\\Rules'],
                ['ok' => false, 'ran_in_trial' => false, 'file' => 'var/trials/w1111111111111111/copy/src/Plugins/Club/Services/Rules.php'],
            ],
        ];

        foreach ($contradictions as $label => [$args, $result]) {
            $this->ends(['reason' => 'final_answer']);
            $this->stall();
            $this->store->recordToolCall('s', 'edit', $args, (string) json_encode($result), false, true);

            self::assertSame(['source_page'], $this->recovery->hiddenTools(['source_page'], $resolve, static fn (): bool => false), "Must stay hidden for: {$label}");
            self::assertStringStartsWith('Progress recovery:', (string) $this->recovery->refusal($sourcePage, ['path' => 'src/Plugins/Club/Services/Rules.php', 'offset' => 91], null), "House must stay refused for: {$label}");
            self::assertStringStartsWith('Progress recovery:', (string) $this->recovery->refusal($sourcePage, ['workspace' => 'w1111111111111111', 'path' => 'src/Plugins/Club/Services/Rules.php', 'offset' => 91], null), "w1 must stay refused for: {$label}");
            self::assertStringStartsWith('Progress recovery:', (string) $this->recovery->refusal($sourcePage, ['workspace' => 'w2222222222222222', 'path' => 'src/Plugins/Club/Services/Rules.php', 'offset' => 91], null), "w2 must stay refused for: {$label}");
            self::assertStringStartsWith('Progress recovery:', (string) $this->recovery->refusal($sourcePage, ['path' => 'var/trials/w1111111111111111/copy/src/Plugins/Club/Services/Rules.php', 'offset' => 91], null), "Trial prefix must stay refused for: {$label}");
        }
    }

    public function testResolveUniqueScaffoldFailsClosedWhenResolverMethodMissingOrDirectoryUnreadable(): void
    {
        $root = sys_get_temp_dir() . '/milpa-recovery-compat-' . bin2hex(random_bytes(6));
        mkdir($root . '/src/Plugins/Club/Services', 0o700, true);
        mkdir($root . '/src/Plugins/Club/Locked', 0o700, true);
        file_put_contents(
            $root . '/src/Plugins/Club/Services/Rules.php',
            "<?php\ndeclare(strict_types=1);\nnamespace App\\Plugins\\Club\\Services;\nfinal class Rules {}\n",
        );

        try {
            // 1. Compatibility with devtools v0.47.0 where ImplementHandler only had scaffold() and no resolveScaffold().
            $legacyHandler = new class () {
                public static bool $scaffoldCalled = false;

                public static function scaffold(string $root, string $plugin, string $class): string
                {
                    self::$scaffoldCalled = true;

                    return $root . '/src/Plugins/' . $plugin . '/Services/' . $class . '.php';
                }
            };
            self::assertNull(RecoverySourcePageTargets::resolveUniqueScaffold($root, 'Club', 'Rules', $legacyHandler::class));
            self::assertFalse($legacyHandler::$scaffoldCalled, 'Legacy scaffold() must never be invoked as a fallback');
            self::assertNull(RecoverySourcePageTargets::resolveUniqueScaffold($root, 'Club', 'Rules', 'Milpa\\NonExistent\\MissingHandler'));

            // 2. Resolver throwing an unexpected filesystem error fails closed without crashing callers.
            $throwingHandler = new class () {
                public static function resolveScaffold(string $root, string $plugin, string $class): never
                {
                    throw new \UnexpectedValueException('Permission denied');
                }
            };
            self::assertNull(RecoverySourcePageTargets::resolveUniqueScaffold($root, 'Club', 'Rules', $throwingHandler::class));

            // 3. Real unreadable subdirectory under src/Plugins/Club/ (non-root only) leaves source_page closed
            // and sandbox:list usable instead of throwing UnexpectedValueException from hiddenTools()/refusal().
            if (\function_exists('posix_geteuid') && posix_geteuid() === 0) {
                return;
            }
            $lockedDir = $root . '/src/Plugins/Club/Locked';
            chmod($lockedDir, 0o000);
            clearstatcache(true, $lockedDir);
            if (is_readable($lockedDir)) {
                return;
            }

            $sourcePage = new Operation('source:page', 'Read source pages.', null, effects: EffectProfile::readOnly());
            $sandboxList = new Operation('sandbox:list', 'List trials.', null, effects: EffectProfile::readOnly());
            $tools = ['source_page' => $sourcePage, 'sandbox_list' => $sandboxList];
            $resolve = static fn (string $name): ?Operation => $tools[$name] ?? null;

            $session = $this->store->load('s');
            self::assertNotNull($session);
            $recovery = new SessionProgressRecovery($this->store, $session, $root);
            $this->stall();
            $this->store->recordToolCall(
                's',
                'edit',
                ['plugin' => 'Club', 'class' => 'Rules'],
                'edit #1 matches nothing',
                false,
                true,
            );

            self::assertNull(RecoverySourcePageTargets::resolveUniqueScaffold($root, 'Club', 'Rules'));
            self::assertSame(['source_page'], $recovery->hiddenTools(['source_page', 'sandbox_list'], $resolve, static fn (): bool => false));
            self::assertStringStartsWith('Progress recovery:', (string) $recovery->refusal($sourcePage, ['path' => 'src/Plugins/Club/Services/Rules.php', 'offset' => 50], null));
            self::assertNull($recovery->refusal($sandboxList, [], null));

            // Positive control: restoring readability lets the exact same call resolve cleanly.
            chmod($lockedDir, 0o700);
            clearstatcache(true, $lockedDir);
            self::assertSame('src/Plugins/Club/Services/Rules.php', RecoverySourcePageTargets::resolveUniqueScaffold($root, 'Club', 'Rules'));
            self::assertSame([], $recovery->hiddenTools(['source_page', 'sandbox_list'], $resolve, static fn (): bool => false));
            self::assertNull($recovery->refusal($sourcePage, ['path' => 'src/Plugins/Club/Services/Rules.php', 'offset' => 50], null));
        } finally {
            @chmod($root . '/src/Plugins/Club/Locked', 0o700);
            exec('rm -rf ' . escapeshellarg($root));
        }
    }

    /** The three ways the recovery is asked for, which must never tell different stories. */
    private function assertRecovering(bool $expected, string $when): void
    {
        $read = new Operation('read', 'Read.', null, effects: EffectProfile::readOnly());
        $resolve = static fn (string $name): ?Operation => $name === 'read' ? $read : null;

        self::assertSame($expected, $this->recovery->context(['read'], $resolve)['active'], $when);
        self::assertSame($expected ? ['read'] : [], $this->recovery->hiddenTools(['read'], $resolve, static fn (): bool => false), $when);
        self::assertSame($expected, $this->recovery->refusal($read, [], null) !== null, $when);
    }

    /** @param array<string, mixed> $payload */
    private function ends(array $payload): void
    {
        $this->events->append(new Event(SessionStore::PREFIX . 's', 'session.run_terminated', $payload, $this->events->nextSeq()));
    }

    private function stall(): void
    {
        $this->events->append(new Event(SessionStore::PREFIX . 's', SessionToolGate::PROGRESS_STALLED, [], $this->events->nextSeq()));
    }
}
