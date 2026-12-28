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

use Milpa\Agent\SessionStore;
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

    private function stall(): void
    {
        $this->events->append(new Event(SessionStore::PREFIX . 's', SessionToolGate::PROGRESS_STALLED, [], $this->events->nextSeq()));
    }
}
