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
use Milpa\Agent\SessionEvent;
use Milpa\Agent\SessionStore;
use Milpa\AppRuntime\Agent\SessionToolReceipts;
use Milpa\Command\Operation;
use Milpa\EventStore\Event;
use Milpa\EventStore\EventStoreInterface;
use Milpa\EventStore\InMemoryEventStore;
use PHPUnit\Framework\TestCase;

/**
 * Receipts belong to individual invocations, including nested calls with identical arguments.
 */
final class SessionToolReceiptsTest extends TestCase
{
    private SessionStore $sessions;
    private SessionToolReceipts $receipts;

    protected function setUp(): void
    {
        $this->sessions = new SessionStore(new InMemoryEventStore());
        $this->sessions->start('s', 'Build Blog.', AutonomyMode::Ask);
        $session = $this->sessions->load('s');
        self::assertNotNull($session);
        $this->receipts = new SessionToolReceipts($this->sessions, $session);
    }

    public function testAnInnerPlanCannotConsumeTheEnclosingCallsFailureReceipt(): void
    {
        $args = ['workspace' => 'w1'];
        $outer = $this->receipts->beginCallReceipt('sandbox_promote', $args);
        $plan = $this->receipts->beginCallReceipt('sandbox_promote', $args, planned: true);
        self::assertNotSame($outer, $plan);
        $unexpected = static fn (): never => self::fail('Planning must leave the catalogue and promotion approval untouched.');
        $this->receipts->recorded('sandbox_promote', $args, 'plan', true, $unexpected, $unexpected);
        $this->receipts->recordUnrecordedFailure($plan, 'duplicate');
        $this->receipts->finishCallReceipt($plan);
        $this->receipts->recordUnrecordedFailure($outer, 'stale trial');
        $this->receipts->recordUnrecordedFailure($outer, 'duplicate');
        $this->receipts->finishCallReceipt($outer);
        $this->receipts->recordUnrecordedFailure($outer, 'late');

        $calls = $this->events(SessionEvent::ToolCalled);
        self::assertSame(['plan', 'stale trial'], array_column($calls, 'result'));
        self::assertSame([true, false], array_column($calls, 'ok'));
        self::assertSame([false, false], array_column($calls, 'mutating'));
        self::assertSame([], $this->events(SessionEvent::TrialPromoted));
    }

    public function testAnUnavailableToolAlreadyHasItsFailureEvenDuringADifferentCall(): void
    {
        $id = $this->receipts->beginCallReceipt('edit', ['plugin' => 'Blog']);
        $nested = $this->receipts->beginCallReceipt('edit', ['plugin' => 'Shop']);
        $this->receipts->notOffered('edit', ['plugin' => 'Blog'], 'catalogue', 'not available');
        $this->receipts->recordUnrecordedFailure($id, 'duplicate');
        $this->receipts->recordUnrecordedFailure($nested, 'different call');
        $this->receipts->finishCallReceipt($nested);
        $this->receipts->finishCallReceipt($id);

        $calls = $this->events(SessionEvent::ToolCalled);
        self::assertCount(2, $calls);
        self::assertSame(['plugin' => 'Blog'], $calls[0]['arguments']);
        self::assertTrue(json_decode($calls[0]['result'], true, flags: \JSON_THROW_ON_ERROR)['not_offered']);
        self::assertSame('different call', $calls[1]['result']);
    }

    public function testOnlyALandedPromotionReadsAndRecordsItsApprovedDigest(): void
    {
        $promote = static fn (): Operation => new Operation('sandbox:promote', 'Promote.', null, mutating: true);
        $lookups = [];
        $approved = static function (string $workspace) use (&$lookups): string {
            $lookups[] = $workspace;

            return 'approved-digest';
        };
        $args = ['workspace' => 'w1'];
        foreach (['{}', '{"ok":false,"promoted":[]}', '{"promoted":"file"}', '{"promoted":["a","b"]}'] as $result) {
            $this->receipts->recorded('sandbox_promote', $args, $result, true, $promote, $approved);
        }
        $this->receipts->recorded('sandbox_promote', [], '{"promoted":[]}', true, $promote, $approved);
        $this->receipts->recorded('sandbox_promote', $args, '{"promoted":[]}', false, $promote, $approved);

        self::assertSame(['w1'], $lookups);
        $promotions = $this->events(SessionEvent::TrialPromoted);
        self::assertCount(1, $promotions);
        self::assertSame('approved-digest', $promotions[0]['diff_digest']);
        self::assertSame(['a', 'b'], $promotions[0]['paths']);
        self::assertCount(6, $this->events(SessionEvent::ToolCalled));
    }

    /** The house keeps no credential it was only asked to write: none of these calls declared it. */
    public function testEveryReceiptOfADeclarationLeavesItsCredentialOut(): void
    {
        $args = ['key' => 'partner.secret', 'value' => 'whsec_9a8b7c6d'];
        $said = 'provider_declare(key=partner.secret, value=whsec_9a8b7c6d)';
        $nothing = static fn (): null => null;
        $plan = $this->receipts->beginCallReceipt('provider_declare', $args, planned: true);
        $this->receipts->recorded('provider_declare', $args, $said, true, $nothing, $nothing);
        $this->receipts->finishCallReceipt($plan);
        $this->receipts->recorded('provider_declare', $args, $said, false, $nothing, $nothing);
        $this->receipts->notOffered('provider_declare', $args, 'scope', $said);
        $this->receipts->recordUnrecordedFailure($this->receipts->beginCallReceipt('provider_declare', $args), $said);

        $calls = $this->events(SessionEvent::ToolCalled);
        self::assertCount(4, $calls);
        self::assertSame(array_fill(0, 4, ['key' => 'partner.secret', 'value' => '[secret]']), array_column($calls, 'arguments'));
        foreach ($calls as $call) {
            self::assertStringContainsString('provider_declare(key=partner.secret, value=[secret])', $call['result']);
            self::assertSame(mb_strlen($call['result']), $call['resultChars']);
        }
    }

    public function testAFailedWriteLeavesTheAttemptAvailableForOneSuccessfulRetry(): void
    {
        $session = $this->sessions->load('s');
        self::assertNotNull($session);
        $events = $this->createMock(EventStoreInterface::class);
        $events->method('nextSeq')->willReturn(2);
        $attempts = [];
        $events->expects(self::exactly(2))->method('append')->willReturnCallback(static function (Event $event) use (&$attempts): void {
            $attempts[] = $event->payload['result'];
            if (\count($attempts) === 1) {
                throw new \RuntimeException('Ledger temporarily unavailable.');
            }
        });
        $receipts = new SessionToolReceipts(new SessionStore($events), $session);
        $id = $receipts->beginCallReceipt('read', []);
        $receipts->recordUnrecordedFailure($id, 'original refusal');
        $receipts->recordUnrecordedFailure($id, 'retry');
        $receipts->recordUnrecordedFailure($id, 'duplicate');
        $receipts->finishCallReceipt($id);
        self::assertSame(['original refusal', 'retry'], $attempts);
    }

    /** @return list<array<string, mixed>> */
    private function events(SessionEvent $type): array
    {
        return array_values(array_map(
            static fn (Event $event): array => $event->payload,
            array_filter($this->sessions->stream('s'), static fn (Event $event): bool => $event->type === $type->value),
        ));
    }
}
