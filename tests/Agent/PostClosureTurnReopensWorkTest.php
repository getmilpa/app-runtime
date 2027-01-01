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
use Milpa\Agent\Evidence;
use Milpa\Agent\Principal;
use Milpa\Agent\SessionStore;
use Milpa\Agent\Todo;
use Milpa\Agent\TodoStatus;
use Milpa\AppRuntime\Agent\ClosureVerdict;
use Milpa\AppRuntime\Agent\HouseGoesOn;
use Milpa\AppRuntime\Agent\LegClosure;
use Milpa\AppRuntime\Agent\SessionProgressProbe;
use Milpa\AppRuntime\Agent\StandingAsk;
use Milpa\EventStore\Event;
use Milpa\EventStore\InMemoryEventStore;
use PHPUnit\Framework\TestCase;

/**
 * A user turn arriving after a prior verified closure or opened epilogue reopens the work phase
 * without dropping the session's route and subject context (getmilpa/framework#295).
 */
final class PostClosureTurnReopensWorkTest extends TestCase
{
    private InMemoryEventStore $events;

    private SessionStore $store;

    protected function setUp(): void
    {
        $this->events = new InMemoryEventStore();
        $this->store = new SessionStore($this->events);
        $this->store->start('s', 'Build the Blog plugin serving GET /blog', AutonomyMode::Auto);
    }

    public function testUserTurnAfterVerifiedClosureReopensTodoBasedWorkAndPreservesSubjectContext(): void
    {
        $this->store->setTodo('s', new Todo('t1', 'Build Blog', TodoStatus::Pending));
        $this->store->completeTodo('s', 't1', Evidence::testPassed('e1', 'BlogTest', 't1'));

        $first = $this->verdict();
        self::assertTrue($first['verified'], implode('; ', $first['reasons']));
        ClosureVerdict::record($this->events, 's', $first);

        $this->store->recordTurn('s', 'user', 'Now add a comments section for each post.');

        $stream = $this->store->stream('s');
        $ask = StandingAsk::in($stream);
        self::assertFalse($ask->hasPlan(['t1']), 'pre-closure todo completions cannot auto-close the new turn');
        self::assertTrue($ask->namesSubject('/blog'), 'the original goal route context stays intact');
        self::assertTrue($ask->namesIdentifier('comments'), 'the new user turn is part of the standing ask');

        $reopened = $this->verdict();
        self::assertFalse($reopened['verified']);
        self::assertContains('no positive verification evidence recorded', $reopened['reasons']);

        $session = $this->store->load('s');
        self::assertNotNull($session);
        self::assertFalse(LegClosure::betweenSteps($session, $stream)['verified'] ?? true);

        $probe = new SessionProgressProbe($this->events, 's');
        self::assertArrayNotHasKey('epilogue', $this->step($probe, 0) ?? []);
        self::assertSame([], $this->facts(SessionProgressProbe::EPILOGUE_OPENED));

        // Completing new work after the post-closure turn closes the reopened work phase cleanly.
        $this->store->setTodo('s', new Todo('t2', 'Add comments section', TodoStatus::Pending));
        $this->store->completeTodo('s', 't2', Evidence::testPassed('e2', 'CommentsTest', 't2'));

        $closedAgain = $this->verdict();
        self::assertTrue($closedAgain['verified'], implode('; ', $closedAgain['reasons']));
        self::assertSame(SessionProgressProbe::EPILOGUE_CALLS, $this->step($probe, 1)['epilogue'] ?? null);
    }

    public function testUserTurnAfterOpenedEpilogueReopensTheActiveProbe(): void
    {
        $this->store->setTodo('s', new Todo('t1', 'Build Blog', TodoStatus::Pending));
        $this->store->completeTodo('s', 't1', Evidence::testPassed('e1', 'BlogTest', 't1'));

        $probe = new SessionProgressProbe($this->events, 's');
        self::assertSame(SessionProgressProbe::EPILOGUE_CALLS, $this->step($probe, 0)['epilogue'] ?? null);
        self::assertCount(1, $this->facts(SessionProgressProbe::EPILOGUE_OPENED));

        $this->store->recordTurn('s', 'user', 'Add pagination to the post listing.');

        self::assertArrayNotHasKey('epilogue', $this->step($probe, 1) ?? []);
        self::assertCount(1, $this->facts(SessionProgressProbe::EPILOGUE_REOPENED));
        self::assertFalse($this->verdict()['verified']);
    }

    public function testUserTurnAfterHouseObservedClosureRequiresFreshObservation(): void
    {
        $this->store->recordToolCall('s', 'make', ['name' => 'Blog'], '{"ok":true}', mutating: true);
        $this->store->recordToolCall('s', 'validate', ['target' => 'Blog'], '{"ok":true,"checks":{"behavior":true}}');
        $this->observeBlog();

        $first = $this->verdict();
        self::assertTrue($first['verified'], implode('; ', $first['reasons']));
        self::assertSame('house_observation', $first['scope']);
        ClosureVerdict::record($this->events, 's', $first);

        $this->store->recordTurn('s', 'user', 'Now add author bio cards to the page.');

        $afterTurn = $this->verdict();
        self::assertFalse($afterTurn['verified']);
        self::assertContains('no positive verification evidence recorded', $afterTurn['reasons']);
        self::assertStringContainsString('the user asked for new work at seq', implode("\n", $afterTurn['reasons']));

        $this->observeBlog();
        $closedAgain = $this->verdict();
        self::assertTrue($closedAgain['verified'], implode('; ', $closedAgain['reasons']));
        self::assertSame('house_observation', $closedAgain['scope']);
    }

    public function testUserTurnAfterArtifactVerifiedClosureRequiresFreshPositiveEvidence(): void
    {
        $nonLasting = static fn (): bool => false;
        $this->store->recordToolCall('s', 'make', ['name' => 'Counter'], '{"ok":true}', mutating: true);
        $this->store->recordToolCall('s', 'validate', ['target' => 'Counter'], '{"ok":true,"checks":{"behavior":true}}');

        $first = $this->verdict(lasting: $nonLasting);
        self::assertTrue($first['verified'], implode('; ', $first['reasons']));
        ClosureVerdict::record($this->events, 's', $first);

        $this->store->recordTurn('s', 'user', 'Now add Search.');

        $afterTurn = $this->verdict(lasting: $nonLasting);
        self::assertFalse($afterTurn['verified']);
        self::assertSame(['no positive verification evidence recorded'], $afterTurn['reasons']);

        $this->store->recordToolCall('s', 'make', ['name' => 'Search'], '{"ok":true}', mutating: true);
        $this->store->recordToolCall('s', 'validate', ['target' => 'Search'], '{"ok":true,"checks":{"behavior":true}}');

        self::assertTrue($this->verdict(lasting: $nonLasting)['verified']);
    }

    public function testUserTurnAfterHouseExecutionClosureRequiresFreshExecutedWork(): void
    {
        $admitted = static fn (string $operation, ?string $principal): ?bool => $operation === 'herramientas.prestar' || $operation === 'herramientas_prestar'
            ? $principal === 'key:SEAT1'
            : null;
        $principal = new Principal('key:SEAT1', verified: true);

        $this->store->recordToolCall('s', 'herramientas_prestar', ['nombre' => 'Taladro'], '{"ok":true}', true, true);
        $this->store->recordExecution('s', 'herramientas.prestar', $principal, 'signed_cli', null, 'sha256:1', [
            'environment' => 'house',
            'confined' => true,
            'changed' => true,
            'pre_image' => 'k1',
            'state' => [['path' => 'var/herramientas.json', 'before' => null, 'after' => 'sha256:a']],
        ]);

        $first = $this->verdict(admitted: $admitted);
        self::assertTrue($first['verified'], implode('; ', $first['reasons']));
        self::assertSame('house_execution', $first['scope']);
        ClosureVerdict::record($this->events, 's', $first);

        $this->store->recordTurn('s', 'user', 'Now lend the hammer too.');

        $afterTurn = $this->verdict(admitted: $admitted);
        self::assertFalse($afterTurn['verified']);
        self::assertSame(['no positive verification evidence recorded'], $afterTurn['reasons']);
        self::assertSame('recorded_work', $afterTurn['scope']);

        $this->store->recordToolCall('s', 'herramientas_prestar', ['nombre' => 'Martillo'], '{"ok":true}', true, true);
        $this->store->recordExecution('s', 'herramientas.prestar', $principal, 'signed_cli', null, 'sha256:2', [
            'environment' => 'house',
            'confined' => true,
            'changed' => true,
            'pre_image' => 'k2',
            'state' => [['path' => 'var/herramientas.json', 'before' => 'sha256:a', 'after' => 'sha256:b']],
        ]);

        $closedAgain = $this->verdict(admitted: $admitted);
        self::assertTrue($closedAgain['verified'], implode('; ', $closedAgain['reasons']));
        self::assertSame('house_execution', $closedAgain['scope']);
    }

    public function testContinuationsAutomaticNoticesAssistantTurnsAndUnverifiedClosuresDoNotRetireWork(): void
    {
        $this->store->setTodo('s', new Todo('t1', 'Build Blog', TodoStatus::Pending));
        $this->store->completeTodo('s', 't1', Evidence::testPassed('e1', 'BlogTest', 't1'));

        // An unverified closure followed by a user turn must not retire existing verified todos.
        ClosureVerdict::record($this->events, 's', ['verified' => false, 'reasons' => ['1 todo open'], 'scope' => 'recorded_work']);
        $this->store->recordTurn('s', 'user', 'Finish the remaining detail.');
        self::assertTrue(StandingAsk::in($this->store->stream('s'))->hasPlan(['t1']));
        self::assertTrue($this->verdict()['verified']);

        // Once verified, pure continuations, assistant turns, and automatic house notices keep closure intact.
        ClosureVerdict::record($this->events, 's', $this->verdict());
        $this->store->recordTurn('s', 'assistant', 'Everything is verified.');
        $this->store->recordTurn('s', 'user', 'continue');
        $this->store->recordTurn('s', 'user', '   ');
        $this->events->append(new Event(SessionStore::PREFIX . 's', HouseGoesOn::EVENT, ['by' => 'house', 'after' => 'steps_exhausted'], $this->events->nextSeq()));
        $this->store->recordTurn('s', 'user', HouseGoesOn::notice('steps_exhausted'));

        self::assertTrue(StandingAsk::in($this->store->stream('s'))->hasPlan(['t1']));
        self::assertTrue($this->verdict()['verified']);
    }

    /**
     * @param (\Closure(string, array<string, mixed>): ?bool)|null $lasting
     * @param (\Closure(string, ?string): ?bool)|null              $admitted
     *
     * @return array<string, mixed>
     */
    private function verdict(?\Closure $lasting = null, ?\Closure $admitted = null): array
    {
        $session = $this->store->load('s');
        self::assertNotNull($session);

        return ClosureVerdict::derive($session, $this->store->facts('s'), $this->store->stream('s'), $lasting, $admitted);
    }

    private function observeBlog(): void
    {
        $this->store->recordToolCall('s', 'route_observe', ['path' => '/blog'], (string) json_encode([
            'ok' => true,
            'observed' => [[
                'predicate' => 'served',
                'route' => 'GET /blog',
                'subject' => '/blog',
                'status' => 200,
                'environment' => ['kind' => 'house'],
                'servedAt' => '/blog',
                'bytes' => 1280,
                'sha256' => hash('sha256', 'blog-page'),
            ]],
        ]));
    }

    /** @return array<string, mixed>|null */
    private function step(SessionProgressProbe $probe, int $step): ?array
    {
        $this->events->append(new Event(SessionStore::PREFIX . 's', 'session.model_called', [], $this->events->nextSeq()));

        return $probe->afterStep($step);
    }

    /** @return list<array<string, mixed>> */
    private function facts(string $type): array
    {
        return array_values(array_map(
            static fn (Event $e): array => $e->payload,
            array_filter($this->events->replay(SessionStore::PREFIX . 's'), static fn (Event $e): bool => $e->type === $type),
        ));
    }
}
