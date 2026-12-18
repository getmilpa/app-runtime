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

use Milpa\Agent\Evidence;
use Milpa\Agent\SessionStore;
use Milpa\Agent\Todo;
use Milpa\Agent\TodoStatus;
use Milpa\AppRuntime\Agent\ClosureVerdict;
use Milpa\AppRuntime\Agent\HouseGoesOn;
use Milpa\AppRuntime\Agent\LegClosure;
use Milpa\AppRuntime\Agent\SessionProgressProbe;
use Milpa\EventStore\Event;
use Milpa\EventStore\InMemoryEventStore;
use PHPUnit\Framework\TestCase;

/**
 * The house derives closure (greenhouse decisions/0487).
 *
 * Measured (evidence/1017): 20–21 of 24 resident sessions never open a todo, so the house never verified
 * their closure — even when it had itself observed the promoted screen served in the house. For a session
 * with no todos the house now derives the closure from its own receipts: an observation of the house
 * serving, at or after the last change that landed there, still fresh. The epilogue (0477) opens on it.
 *
 * @guards the derived verdict, its scope and what it cites; the epilogue opening on it; reopening on a change
 *
 * @refuses a rehearsal's own receipt, a change after the observation, a stale observation, and any session
 *          with todos (its own record stays the authority)
 *
 * @subject-in milpa/app-runtime
 */
final class TheHouseDerivesClosureTest extends TestCase
{
    private InMemoryEventStore $events;

    private SessionStore $store;

    protected function setUp(): void
    {
        $this->events = new InMemoryEventStore();
        $this->store = new SessionStore($this->events);
        $this->store->start('s', 'Build the blog page a reader reads');
    }

    public function testAPromotedRehearsalObservedInTheHouseIsAClosureTheHouseDerives(): void
    {
        $this->rehearse();
        $this->promote();
        $observed = $this->observe();

        $closure = $this->verdict();

        self::assertTrue($closure['verified'], implode('; ', $closure['reasons']));
        self::assertSame('house_observation', $closure['scope']);
        self::assertSame(['subject' => 'blog', 'seq' => $observed], $closure['derivedFrom']['observation'] ?? null);
    }

    public function testTheRehearsalServingItselfIsNotTheHouse(): void
    {
        $this->rehearse();

        $closure = $this->verdict();

        self::assertFalse($closure['verified']);
        self::assertSame(['no positive verification evidence recorded'], $closure['reasons']);
    }

    public function testAPromotionNobodyObservedIsNamed(): void
    {
        $this->rehearse();
        $this->promote();

        $closure = $this->verdict();

        self::assertFalse($closure['verified']);
        self::assertContains('nothing observed served in the house', $closure['reasons']);
    }

    public function testAChangeAfterTheObservationUnverifiesIt(): void
    {
        $this->rehearse();
        $this->promote();
        $observed = $this->observe();
        $changed = $this->promote();

        $closure = $this->verdict();

        self::assertFalse($closure['verified']);
        self::assertContains("the house changed at seq {$changed} after its last observation (seq {$observed})", $closure['reasons']);
    }

    public function testANewRehearsalAfterTheObservationLeavesTheHouseAsObserved(): void
    {
        $this->rehearse();
        $this->promote();
        $this->observe();
        $this->rehearse();

        self::assertTrue($this->verdict()['verified']);
    }

    public function testAForgottenScreenIsAStaleObservation(): void
    {
        $this->rehearse();
        $this->promote();
        $this->observe();
        $this->store->recordToolCall('s', 'screen_observe', ['name' => 'blog'], (string) json_encode(['ok' => true,
            'evidence' => ['predicate' => 'served', 'subject' => 'blog', 'invalidates' => true, 'environment' => ['kind' => 'house']]]));

        self::assertFalse($this->verdict()['verified']);
    }

    public function testASessionWithTodosKeepsItsOwnRecordAsTheAuthority(): void
    {
        $this->store->setTodo('s', new Todo('t1', 'Declare the page', TodoStatus::Pending));
        $this->rehearse();
        $this->promote();
        $this->observe();

        $closure = $this->verdict();

        self::assertFalse($closure['verified']);
        self::assertContains('1 todo open', $closure['reasons']);
        // The house's observation now stands BESIDE the record (greenhouse decisions/0509): the scope names both,
        // and the open todo still keeps the session open — the house never closes a todo for it.
        self::assertSame('recorded_work_and_house_observation', $closure['scope']);
    }

    public function testWithoutTheStreamTheVerdictJudgesTheRecordedWorkAlone(): void
    {
        $this->rehearse();
        $this->promote();
        $this->observe();

        $session = $this->store->load('s');
        self::assertNotNull($session);
        self::assertFalse(ClosureVerdict::derive($session, $this->store->facts('s'))['verified']);
    }

    public function testTheEpilogueOpensOnTheDerivedClosureAndAChangeReopensIt(): void
    {
        $probe = new SessionProgressProbe($this->events, 's');
        $this->rehearse();
        self::assertArrayNotHasKey('epilogue', $this->step($probe, 0) ?? []);
        $this->promote();
        self::assertArrayNotHasKey('epilogue', $this->step($probe, 1) ?? []);
        $observed = $this->observe();

        $opened = $this->step($probe, 2);
        self::assertSame(SessionProgressProbe::EPILOGUE_CALLS, $opened['epilogue'] ?? null);
        self::assertStringContainsString('the house observed «blog» served in the house', $opened['notice']);
        self::assertSame(['subject' => 'blog', 'seq' => $observed], $this->facts(SessionProgressProbe::EPILOGUE_OPENED)[0]['derivedFrom']['observation'] ?? null);

        $this->promote();
        self::assertArrayNotHasKey('epilogue', $this->step($probe, 3) ?? []);
        self::assertSame([['atStep' => 3]], $this->facts(SessionProgressProbe::EPILOGUE_REOPENED));
    }

    public function testNewWorkReopensTheEpilogueUntilTheHouseObservesItAgain(): void
    {
        $probe = new SessionProgressProbe($this->events, 's');
        $this->rehearse();
        $this->promote();
        $first = $this->observe();
        self::assertSame(2, $this->step($probe, 0)['epilogue']);

        $this->store->recordTurn('s', 'user', 'Continue with the missing validation and tests.');
        self::assertArrayNotHasKey('epilogue', $this->step($probe, 1) ?? []);
        self::assertCount(1, $this->facts(SessionProgressProbe::EPILOGUE_REOPENED));
        $this->store->recordTurn('s', 'user', 'continue');
        $next = new SessionProgressProbe($this->events, 's');
        self::assertArrayNotHasKey('epilogue', $this->step($next, 0) ?? []);
        self::assertCount(1, $this->facts(SessionProgressProbe::EPILOGUE_OPENED));
        $session = $this->store->load('s');
        self::assertNotNull($session);
        $verdict = LegClosure::atTheEnd($session, $this->store->stream('s'), static fn (): array => []);
        self::assertFalse($verdict['verified']);
        self::assertStringContainsString("observation at seq {$first}", implode(' ', $verdict['reasons']));

        $second = $this->observe();
        self::assertSame(2, $this->step($next, 1)['epilogue']);
        self::assertSame($second, $this->verdict()['derivedFrom']['observation']['seq']);
    }

    public function testAFirstTurnCanUsePreloadedWorkButTheNextRequestNeedsFreshEvidence(): void
    {
        $this->rehearse();
        $this->promote();
        $this->observe();
        $this->store->recordTurn('s', 'user', 'Build the requested page.');
        self::assertTrue($this->verdict()['verified']);
        $this->store->recordTurn('s', 'user', 'Add a search box.');
        self::assertFalse($this->verdict()['verified']);
    }

    public function testAnEarlierUserTurnMakesTheFirstRequestAfterTheObservationNew(): void
    {
        $this->store->recordTurn('s', 'user', 'Build the blog.');
        $this->rehearse();
        $this->promote();
        $this->observe();
        $this->store->recordTurn('s', 'user', 'Now add a search box.');
        self::assertFalse($this->verdict()['verified']);
    }

    public function testAPriorVerifiedClosureMakesEvenTheFirstUserRequestNew(): void
    {
        $this->rehearse();
        $this->promote();
        $this->observe();
        ClosureVerdict::record($this->events, 's', $this->verdict());
        $this->store->recordTurn('s', 'user', 'Add a search box.');
        self::assertFalse($this->verdict()['verified']);
    }

    public function testMereContinuationsAndOtherRolesKeepTheCurrentObservation(): void
    {
        $this->rehearse();
        $this->promote();
        $seq = $this->observe();
        $this->store->recordTurn('s', 'assistant', 'I will add more work.');
        foreach (['continue', 'Go on...', 'keep going', '  CONTINÚA! ', 'continua', 'Sigue…', '   '] as $turn) {
            $this->store->recordTurn('s', 'user', $turn);
            self::assertTrue($this->verdict()['verified'], $turn);
        }
        self::assertSame($seq, $this->verdict()['derivedFrom']['observation']['seq']);
    }

    public function testOnlyTheExactNoticeFollowingTheHousesContinuationIsAutomatic(): void
    {
        $this->store->recordTurn('s', 'user', 'Build the blog.');
        $this->promote();
        $this->observe();
        foreach (HouseGoesOn::AFTER as $after) {
            $this->events->append(new Event(SessionStore::PREFIX . 's', HouseGoesOn::EVENT, ['by' => 'house', 'after' => $after], $this->events->nextSeq()));
            $this->store->recordTurn('s', 'user', HouseGoesOn::notice($after));
            self::assertTrue($this->verdict()['verified']);
        }
        $this->store->recordTurn('s', 'user', HouseGoesOn::notice('steps_exhausted'));
        self::assertFalse($this->verdict()['verified'], 'The same text without its event is a user turn.');

        $this->observe();
        $this->events->append(new Event(SessionStore::PREFIX . 's', HouseGoesOn::EVENT, ['by' => 'house', 'after' => 'steps_exhausted'], $this->events->nextSeq()));
        $this->store->recordTurn('s', 'user', '[house] Add the missing validation.');
        self::assertFalse($this->verdict()['verified']);
    }

    public function testATodoSessionStillOpensOnItsOwnRecordWithTheOriginalNotice(): void
    {
        $probe = new SessionProgressProbe($this->events, 's');
        $this->store->setTodo('s', new Todo('t1', 'Declare the page', TodoStatus::Pending));
        $this->store->completeTodo('s', 't1', Evidence::testPassed('e1', 'blog-served', 't1'));

        $opened = $this->step($probe, 0);
        self::assertStringContainsString('every todo of this session is closed', $opened['notice'] ?? '');
        self::assertSame([['atStep' => 0, 'budget' => SessionProgressProbe::EPILOGUE_CALLS]], $this->facts(SessionProgressProbe::EPILOGUE_OPENED));
    }

    /** A screen declared in a rehearsal: mutating, served — in the trial. */
    private function rehearse(): int
    {
        return $this->store->recordToolCall(
            's',
            'screen_declare',
            ['name' => 'blog'],
            (string) json_encode(['ok' => true,
            'evidence' => ['predicate' => 'served', 'subject' => 'blog', 'environment' => ['kind' => 'trial', 'workspace' => 'wabc'], 'promoted' => false]]),
            mutating: true
        );
    }

    private function promote(): int
    {
        return $this->store->recordToolCall(
            's',
            'sandbox_promote',
            ['workspace' => 'wabc'],
            (string) json_encode(['ok' => true,
            'evidence' => ['predicate' => 'promoted', 'subject' => 'wabc', 'environment' => ['kind' => 'house'], 'paths' => ['config/screens.json']]]),
            mutating: true
        );
    }

    private function observe(): int
    {
        return $this->store->recordToolCall('s', 'screen_observe', ['name' => 'blog'], (string) json_encode(['ok' => true,
            'evidence' => ['predicate' => 'served', 'subject' => 'blog', 'servedAt' => '/live/page?component=blog', 'environment' => ['kind' => 'house']]]));
    }

    /** @return array<string, mixed> */
    private function verdict(): array
    {
        $session = $this->store->load('s');
        self::assertNotNull($session);

        return ClosureVerdict::derive($session, $this->store->facts('s'), $this->store->stream('s'));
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
