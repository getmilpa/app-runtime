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
use Milpa\AppRuntime\Operations\SessionArgumentOperation;
use Milpa\AppRuntime\Operations\SessionResultOperation;
use Milpa\Command\Effect\EffectProfile;
use Milpa\Command\Effect\ProfileComposition;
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

    private function stall(): void
    {
        $this->events->append(new Event(SessionStore::PREFIX . 's', SessionToolGate::PROGRESS_STALLED, [], $this->events->nextSeq()));
    }
}
