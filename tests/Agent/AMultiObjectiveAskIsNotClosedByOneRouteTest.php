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
use Milpa\Agent\EvidenceKind;
use Milpa\Agent\Todo;
use Milpa\Agent\TodoStatus;
use Milpa\AppRuntime\Agent\ClosedSessionDoor;
use Milpa\AppRuntime\Agent\ClosureVerdict;
use Milpa\AppRuntime\Agent\DeliveryScope;
use Milpa\AppRuntime\Agent\ObservedExecutor;
use Milpa\AppRuntime\Agent\SessionBookkeeping;
use Milpa\AppRuntime\Agent\SessionProgressProbe;
use Milpa\AppRuntime\Agent\SessionToolReceipts;
use Milpa\AppRuntime\Agent\StandingAsk;
use Milpa\AppRuntime\Tests\Fixtures\TinyHouse;
use Milpa\Command\Operation;
use Milpa\DevTools\Operations\TestHandler;
use Milpa\DevTools\Support\ProcessRunner;
use Milpa\DevTools\Support\RootResolver;

/**
 * A multi-objective ask without todos is not closed by a single observed route, and a broken capability beside a
 * written route still holds the closure (greenhouse 1316 autopsy, R4-cloud-r1).
 *
 * Measured (1316 R4-cloud-r1, J1307-J1320): a four-item vertical specification named `GET /ping` inside item 3 beside
 * migrations, a bilingual CSRF form, role authorization, an idempotent job, OpenAPI drift checks, and a declarative
 * view. With zero todos recorded, observing `GET /ping` -> 200 immediately opened the two-call epilogue («The work
 * phase is closed») and recorded `verified: true` with five deliverables still missing.
 *
 * @guards single-objective goals still close and open the epilogue; multi-objective goals close once todos cover them
 *
 * @refuses premature epilogue closure on a single route in a multi-objective ask without todos, and refuses closing on
 *          a written route beside an unwhole or previously throwing capability
 *
 * @subject-in milpa/app-runtime
 */
final class AMultiObjectiveAskIsNotClosedByOneRouteTest extends ClosureHistoryTestCase
{
    public function testASingleRouteObservationDoesNotCloseAMultiObjectiveAskWithoutTodos(): void
    {
        $this->store->start('s', self::MULTI_GOAL, AutonomyMode::Auto);
        // Mirror real sessions where the initial user turn repeats the goal verbatim.
        $this->store->recordTurn('s', 'user', self::MULTI_GOAL);
        $probe = new SessionProgressProbe($this->events, 's');

        $ping = $this->promotePingAndRentals($this->wholeOperations());

        $verdict = $this->verdict();
        self::assertFalse($verdict['verified']);
        self::assertSame('house_observation', $verdict['scope']);
        self::assertSame(['subject' => '/ping', 'seq' => $ping], $verdict['derivedFrom']['observation'] ?? null);
        self::assertStringContainsString('lists 4 objectives', $verdict['reasons'][0]);
        self::assertStringContainsString("observed only «/ping» served (seq {$ping})", $verdict['reasons'][0]);

        $between = $this->betweenSteps();
        self::assertNotNull($between);
        self::assertFalse($between['verified']);

        $step = $this->step($probe, 0);
        self::assertArrayNotHasKey('epilogue', $step ?? [], 'the work phase must not force-close on /ping alone');
        self::assertSame([], $this->facts(SessionProgressProbe::EPILOGUE_OPENED));

        ClosureVerdict::record($this->events, 's', $verdict);
        self::assertNull(ClosedSessionDoor::standingVerdict($this->store->stream('s')), 'follow-up continue legs remain open');
    }

    /** Single-fault negative control: replacing only the multi-objective goal with a single-route goal restores closure. */
    public function testSingleObjectiveControlClosesAndOpensTheEpilogue(): void
    {
        $this->store->start('s', self::SINGLE_GOAL, AutonomyMode::Auto);
        $this->store->recordTurn('s', 'user', self::SINGLE_GOAL);
        $probe = new SessionProgressProbe($this->events, 's');

        $ping = $this->promotePingAndRentals($this->wholeOperations());

        $verdict = $this->verdict();
        self::assertTrue($verdict['verified'], implode('; ', $verdict['reasons']));
        self::assertSame(['subject' => '/ping', 'seq' => $ping], $verdict['derivedFrom']['observation'] ?? null);

        $step = $this->step($probe, 0);
        self::assertSame(SessionProgressProbe::EPILOGUE_CALLS, $step['epilogue'] ?? null);
        self::assertCount(1, $this->facts(SessionProgressProbe::EPILOGUE_OPENED));
    }

    /** Positive control: tracking the multi-objective deliverables with todos keeps it open until all are evidenced. */
    public function testMultiObjectiveAskClosesOnceTodosCoverTheDeliverables(): void
    {
        $this->store->start('s', self::MULTI_GOAL, AutonomyMode::Auto);
        $probe = new SessionProgressProbe($this->events, 's');
        $this->store->setTodo('s', new Todo('t1', 'Implement migrations and booking rules', TodoStatus::Pending));
        $this->store->setTodo('s', new Todo('t2', 'Implement CSRF form, view, job, and /ping', TodoStatus::Pending));

        $this->promotePingAndRentals($this->wholeOperations());
        $this->store->completeTodo('s', 't1', Evidence::operationOk('e1', 'sandbox_promote'));

        self::assertFalse($this->verdict()['verified']);
        self::assertArrayNotHasKey('epilogue', $this->step($probe, 0) ?? []);

        $this->store->completeTodo('s', 't2', Evidence::operationOk('e2', 'sandbox_promote'));

        $verdict = $this->verdict();
        self::assertTrue($verdict['verified'], implode('; ', $verdict['reasons']));
        self::assertSame('recorded_work_and_house_observation', $verdict['scope']);
        self::assertSame(SessionProgressProbe::EPILOGUE_CALLS, $this->step($probe, 1)['epilogue'] ?? null);
    }

    /** Narrowing a multi-objective goal via session.goal_changed drops replaced opening user turns. */
    public function testGoalChangedDropsEarlierMultiObjectiveUserTurn(): void
    {
        $this->store->start('s', self::MULTI_GOAL, AutonomyMode::Auto);
        $this->store->recordTurn('s', 'user', self::MULTI_GOAL);
        $this->store->setGoal('s', self::SINGLE_GOAL);
        $this->promotePingAndRentals($this->wholeOperations());

        $ask = StandingAsk::in($this->store->stream('s'));
        self::assertSame([], $ask->objectives());
        self::assertFalse($ask->hasMultipleObjectives());
        self::assertTrue($this->verdict()['verified'], implode('; ', $this->verdict()['reasons']));
    }

    /** Multi-objective ask without an explicit route observing a single declared capability cites «declared». */
    public function testMultiObjectiveAskWithoutExplicitRouteCitesDeclaredCapability(): void
    {
        $goal = "Deliver Rentals:\n1. Build the Rentals capability operations.\n2. Build the billing reports.";
        $this->store->start('s', $goal, AutonomyMode::Auto);
        $this->trial('implement', ['plugin' => 'Rentals', 'class' => 'BookProperty'], [self::OP_FILE => 'modified']);
        $seq = $this->promote([self::OP_FILE], $this->wholeOperations(), []);

        $verdict = $this->verdict();
        self::assertFalse($verdict['verified']);
        self::assertSame('house_observation', $verdict['scope']);
        self::assertStringContainsString("lists 2 objectives, and the house observed only «Rentals» declared (seq {$seq})", $verdict['reasons'][0]);
    }


    public function testAChangedGoalNeedsItsOwnObservationEvenWhenItNamesAnOldRoute(): void
    {
        $this->store->start('s', 'Build GET /blog', AutonomyMode::Auto);
        $this->store->recordTurn('s', 'user', 'Build GET /blog');
        $this->promotePingAndRentals($this->wholeOperations());
        $this->store->setGoal('s', 'Build a ping page showing session counts');
        self::assertFalse($this->verdict()['verified']);
        self::assertFalse($this->betweenSteps()['verified']);
        $this->promotePingAndRentals($this->wholeOperations());
        self::assertTrue($this->verdict()['verified']);
    }

    public function testAnOldVerifiedTodoCannotCloseTheNextGoalOrExcuseItsMissingPlan(): void
    {
        $this->store->start('s', self::SINGLE_GOAL, AutonomyMode::Auto);
        $this->store->setTodo('s', new Todo('previous', 'Implement health check', TodoStatus::Pending));
        $this->promotePingAndRentals($this->wholeOperations());
        $this->store->completeTodo('s', 'previous', Evidence::operationOk('e1', 'sandbox_promote'));
        self::assertTrue($this->verdict()['verified']);

        $this->store->setGoal('s', 'Serve GET /reports');
        self::assertFalse($this->verdict()['verified']);
        $this->store->setGoal('s', "  + Serve GET /ping\n  + Bill the booking");
        self::assertFalse($this->verdict()['verified']);
        $this->promotePingAndRentals($this->wholeOperations());
        self::assertFalse($this->verdict()['verified']);
        self::assertStringContainsString('lists 2 objectives', implode(' ', $this->verdict()['reasons']));
        self::assertFalse($this->betweenSteps()['verified']);

        $this->store->setTodo('s', new Todo('billing', 'Bill the booking', TodoStatus::Pending));
        self::assertFalse($this->verdict()['verified']);
        $this->store->completeTodo('s', 'billing', Evidence::operationOk('e2', 'sandbox_promote'));
        self::assertTrue($this->verdict()['verified']);
    }

    public function testANewTurnAfterTheGoalChangeIsPartOfTheStandingAsk(): void
    {
        $this->store->start('s', 'Replace this goal', AutonomyMode::Auto);
        $this->store->setGoal('s', 'Build a service');
        $this->store->recordTurn('s', 'user', "  1. Serve GET /ping\n  2. Implement billing");
        $probe = new SessionProgressProbe($this->events, 's');
        $this->promotePingAndRentals($this->wholeOperations());

        self::assertFalse($this->verdict()['verified']);
        self::assertArrayNotHasKey('epilogue', $this->step($probe, 0) ?? []);
    }

    public function testOpenTodosAreAPlanButNotPositiveEvidence(): void
    {
        $this->store->start('s', self::MULTI_GOAL, AutonomyMode::Auto);
        $this->store->setTodo('s', new Todo('route', 'Serve GET /ping', TodoStatus::InProgress));
        $this->store->setTodo('s', new Todo('billing', 'Build billing', TodoStatus::Pending));
        $this->promotePingAndRentals($this->wholeOperations());

        $verdict = $this->verdict();
        self::assertFalse($verdict['verified']);
        self::assertSame('recorded_work_and_house_observation', $verdict['scope']);
        self::assertSame(['2 todos open'], $verdict['reasons']);
        self::assertFalse($this->betweenSteps()['verified']);
    }

    public function testAChangedGoalDistinguishesOldAndCurrentOpenTodos(): void
    {
        $this->store->start('s', 'Write a report', AutonomyMode::Auto);
        $this->store->setTodo('s', new Todo('old', 'Write a report', TodoStatus::Pending));
        $this->store->setGoal('s', self::MULTI_GOAL);
        $this->promotePingAndRentals($this->wholeOperations());
        self::assertStringContainsString('lists 4 objectives', $this->verdict()['reasons'][0]);

        $this->store->setTodo('s', new Todo('route', 'Serve GET /ping', TodoStatus::InProgress));
        $verdict = $this->verdict();
        self::assertFalse($verdict['verified']);
        self::assertSame(['2 todos open'], $verdict['reasons']);
    }

    public function testAnOpenCurrentPlanKeepsAnUnrelatedObservationOutOfTheVerdict(): void
    {
        $this->store->start('s', 'A previous goal', AutonomyMode::Auto);
        $this->store->setGoal('s', self::MULTI_GOAL);
        $this->store->setTodo('s', new Todo('route', 'Serve GET /ping', TodoStatus::Pending));
        $this->promote(['src/Plugins/Blog/Blog.php'], $this->wholeOperations(), [$this->served('/blog')]);

        $verdict = $this->verdict();
        self::assertFalse($verdict['verified']);
        self::assertSame('recorded_work', $verdict['scope']);
        self::assertSame(['1 todo open', 'no positive verification evidence recorded'], $verdict['reasons']);
    }

    public function testSingleRouteOnlyTodoDoesNotCloseAMultiObjectiveAskOrOpenTheEpilogue(): void
    {
        $goal = "Build the academy suite:\n"
            . "1. Academies CRUD plugin.\n"
            . "2. Athletes CRUD plugin.\n"
            . "3. Training sessions CRUD plugin.\n"
            . '4. Live dashboard serving GET /panel.';
        foreach (['/panel', '/panel/', 'panel', '/PANEL'] as $ref) {
            $this->setUp();
            $this->store->start('s', $goal, AutonomyMode::Auto);
            $this->store->recordTurn('s', 'user', $goal);
            $probe = new SessionProgressProbe($this->events, 's');

            $panel = $this->promote(['src/Plugins/Panel/Panel.php'], $this->wholeOperations(), [$this->served('/panel')]);
            $this->store->setTodo('s', new Todo('t1', 'Build /panel', TodoStatus::Pending));
            $this->store->completeTodo('s', 't1', new Evidence('e1', EvidenceKind::ScreenServed, $ref));

            $verdict = $this->verdict();
            self::assertFalse($verdict['verified'], "single route-only todo ({$ref}) must not close a 4-objective ask");
            self::assertStringContainsString('lists 4 objectives', $verdict['reasons'][0]);
            self::assertStringContainsString("only 1 todo (t1) covering the observed route «/panel» (seq {$panel})", $verdict['reasons'][0]);
            self::assertFalse($this->betweenSteps()['verified'] ?? true);
            self::assertArrayNotHasKey('epilogue', $this->step($probe, 0) ?? []);
            self::assertSame([], $this->facts(SessionProgressProbe::EPILOGUE_OPENED));
        }

        // Opening a second todo switches cleanly to the open-todo reason without duplicating the single-route guard.
        $this->store->setTodo('s', new Todo('t2', 'Build Training sessions CRUD plugin', TodoStatus::InProgress));
        self::assertSame(['1 todo open'], $this->verdict()['reasons']);

        // Completing a second narrow plugin todo on a 4-objective ask with route observation STILL holds closure (2 < 4).
        $this->store->completeTodo('s', 't2', Evidence::testPassed('e2', 'tests/Plugins/Training'));
        $twoOfFour = $this->verdict();
        self::assertFalse($twoOfFour['verified']);
        self::assertStringContainsString('lists 4 objectives', $twoOfFour['reasons'][0]);
        self::assertStringContainsString('only 2 todos (t1, t2) covering', $twoOfFour['reasons'][0]);
        self::assertFalse($this->betweenSteps()['verified'] ?? true);
        self::assertArrayNotHasKey('epilogue', $this->step($probe, 1) ?? []);

        // Completing the remaining 2 todos (4/4) closes cleanly and opens the epilogue.
        $this->store->setTodo('s', new Todo('t3', 'Build Academies CRUD plugin', TodoStatus::Pending));
        $this->store->completeTodo('s', 't3', Evidence::testPassed('e3', 'tests/Plugins/Academies'));
        $this->store->setTodo('s', new Todo('t4', 'Build Athletes CRUD plugin', TodoStatus::Pending));
        $this->store->completeTodo('s', 't4', Evidence::testPassed('e4', 'tests/Plugins/Athletes'));
        $closed = $this->verdict();
        self::assertTrue($closed['verified'], implode('; ', $closed['reasons']));
        self::assertSame(SessionProgressProbe::EPILOGUE_CALLS, $this->step($probe, 2)['epilogue'] ?? null);
    }

    public function testSingleTodoWithBroaderEvidenceOrSingleObjectiveGoalStillClosesCleanly(): void
    {
        // Control 1: multi-objective ask with 1 todo backed by broad test suite evidence (not just a narrow plugin or route) closes.
        $this->store->start('s', self::MULTI_GOAL, AutonomyMode::Auto);
        $this->promotePingAndRentals($this->wholeOperations());
        $this->store->setTodo('s', new Todo('t1', 'Verify full rentals suite', TodoStatus::Pending));
        $this->store->completeTodo('s', 't1', Evidence::testPassed('e1', 'tests'));
        self::assertTrue($this->verdict()['verified'], implode('; ', $this->verdict()['reasons']));

        // Control 2: single-objective goal with 1 todo backed by screen-served /ping closes and opens epilogue.
        $this->setUp();
        $this->store->start('s', self::SINGLE_GOAL, AutonomyMode::Auto);
        $probe = new SessionProgressProbe($this->events, 's');
        $this->promotePingAndRentals($this->wholeOperations());
        $this->store->setTodo('s', new Todo('t1', 'Serve /ping', TodoStatus::Pending));
        $this->store->completeTodo('s', 't1', new Evidence('e1', EvidenceKind::ScreenServed, '/ping'));
        self::assertTrue($this->verdict()['verified'], implode('; ', $this->verdict()['reasons']));
        self::assertSame(SessionProgressProbe::EPILOGUE_CALLS, $this->step($probe, 0)['epilogue'] ?? null);

        // Control 3: an old verified todo from a prior goal cannot mask a single route-only todo under a new multi-objective goal.
        $this->store->setGoal('s', self::MULTI_GOAL);
        $this->promotePingAndRentals($this->wholeOperations());
        $this->store->setTodo('s', new Todo('t2', 'Serve /ping again', TodoStatus::Pending));
        $this->store->completeTodo('s', 't2', new Evidence('e2', EvidenceKind::ScreenServed, '/ping'));
        $afterGoalChange = $this->verdict();
        self::assertFalse($afterGoalChange['verified']);
        self::assertStringContainsString('only 1 todo (t2) covering the observed route «/ping»', $afterGoalChange['reasons'][0]);

        // Control 4: a declared DeliveryScope still routes to DeliveryClosure (never opens epilogue between steps).
        DeliveryScope::record($this->events, 's', DeliveryScopeTest::scope(), ObservedExecutor::unknown());
        self::assertNull($this->betweenSteps());
    }

    public function testReopenedTodoAfterGoalChangeOrPostClosureTurnIgnoresHistoricalReceipts(): void
    {
        $multiGoal = "Build the academy suite:\n"
            . "1. Academies CRUD plugin.\n"
            . "2. Athletes CRUD plugin.\n"
            . '3. Live dashboard serving GET /panel.';

        // Variant A: t1 closed on /old, goal changed to 3 deliverables, t1 reopened and closed only on /panel.
        $this->store->start('s', 'Serve GET /old', AutonomyMode::Auto);
        $this->promote(['src/Plugins/Old/Old.php'], $this->wholeOperations(), [$this->served('/old')]);
        $this->notebookCall('todo', ['text' => 'Serve page']);
        $claimedOld = $this->notebookCall('work:claim-verified', ['todo' => 't1', 'kind' => 'screen-served', 'reference' => '/old']);
        self::assertTrue($claimedOld['ok'] ?? false);

        $this->store->setGoal('s', $multiGoal);
        $this->notebookCall('todo', ['id' => 't1', 'status' => 'in_progress']);
        $this->promote(['src/Plugins/Panel/Panel.php'], $this->wholeOperations(), [$this->served('/panel')]);
        $claimedPanel = $this->notebookCall('work:claim-verified', ['todo' => 't1', 'kind' => 'screen-served', 'reference' => '/panel']);
        self::assertTrue($claimedPanel['ok'] ?? false);

        $probeA = new SessionProgressProbe($this->events, 's');
        self::assertFalse($this->verdict()['verified'], 'historical /old receipt must not bypass single-route guard after goal change');
        self::assertStringContainsString('only 1 todo (t1) covering the observed route «/panel»', $this->verdict()['reasons'][0]);
        self::assertFalse($this->betweenSteps()['verified'] ?? true);
        self::assertArrayNotHasKey('epilogue', $this->step($probeA, 0) ?? []);

        // Positive control on Variant A: reopening t1 and closing with a fresh post-cutoff broad test-passed receipt closes cleanly.
        $this->notebookCall('todo', ['id' => 't1', 'status' => 'in_progress']);
        $this->store->recordToolCall('s', 'test', ['path' => 'tests'], (string) json_encode([
            'ran_in_trial' => true, 'applied' => false, 'workspace' => 'wt', 'changed' => [],
            'output' => ['ok' => true, 'ran' => true, 'tests' => 2, 'assertions' => 4, 'failures' => 0, 'errors' => 0],
        ]), mutating: true);
        $claimedTest = $this->notebookCall('work:claim-verified', ['todo' => 't1', 'kind' => 'test-passed', 'reference' => 'tests']);
        self::assertTrue($claimedTest['ok'] ?? false);
        self::assertTrue($this->verdict()['verified'], implode('; ', $this->verdict()['reasons']));
        self::assertTrue($this->betweenSteps()['verified'] ?? false);

        // Variant B: verified closure, then post-closure human turn with 3 deliverables, t1 reopened and closed only on /panel.
        $this->setUp();
        $this->store->start('s', 'Serve GET /old', AutonomyMode::Auto);
        $this->promote(['src/Plugins/Old/Old.php'], $this->wholeOperations(), [$this->served('/old')]);
        $this->notebookCall('todo', ['text' => 'Serve page']);
        self::assertTrue($this->notebookCall('work:claim-verified', ['todo' => 't1', 'kind' => 'screen-served', 'reference' => '/old'])['ok'] ?? false);
        $first = $this->verdict();
        self::assertTrue($first['verified']);
        ClosureVerdict::record($this->events, 's', ['verified' => true, 'reasons' => [], 'scope' => (string) $first['scope']]);

        $this->store->recordTurn('s', 'user', $multiGoal);
        $this->notebookCall('todo', ['id' => 't1', 'status' => 'in_progress']);
        $this->promote(['src/Plugins/Panel/Panel.php'], $this->wholeOperations(), [$this->served('/panel')]);
        self::assertTrue($this->notebookCall('work:claim-verified', ['todo' => 't1', 'kind' => 'screen-served', 'reference' => '/panel'])['ok'] ?? false);

        $probeB = new SessionProgressProbe($this->events, 's');
        self::assertFalse($this->verdict()['verified'], 'historical /old receipt must not bypass single-route guard after post-closure reopening turn');
        self::assertStringContainsString('only 1 todo (t1) covering the observed route «/panel»', $this->verdict()['reasons'][0]);
        self::assertFalse($this->betweenSteps()['verified'] ?? true);
        self::assertArrayNotHasKey('epilogue', $this->step($probeB, 0) ?? []);
    }

    public function testSingleTodoWithTwoEquivalentRouteReceiptsStillHoldsMultiObjectiveClosure(): void
    {
        $goal = "Deliver:\n1. Module A.\n2. Module B.\n3. Live GET /panel.";
        $this->store->start('s', $goal, AutonomyMode::Auto);
        $this->promote(['src/Plugins/Panel/Panel.php'], $this->wholeOperations(), [$this->served('/panel')]);
        $this->store->setTodo('s', new Todo('t1', 'Build /panel', TodoStatus::Pending));
        $this->store->completeTodo('s', 't1', new Evidence('e1', EvidenceKind::ScreenServed, '/panel'));
        $this->store->completeTodo('s', 't1', new Evidence('e2', EvidenceKind::ScreenServed, '/panel/'));

        $probe = new SessionProgressProbe($this->events, 's');
        self::assertFalse($this->verdict()['verified']);
        self::assertStringContainsString('only 1 todo (t1) covering the observed route «/panel»', $this->verdict()['reasons'][0]);
        self::assertArrayNotHasKey('epilogue', $this->step($probe, 0) ?? []);
    }

    public function testSingleNarrowPluginTestTodoWithoutObservationHoldsMultiObjectiveClosureAndBlocksEpilogue(): void
    {
        $goal = "Build the academy platform:\n"
            . "1. Academies CRUD plugin with entities and tests.\n"
            . "2. Athletes CRUD plugin with entities and tests.\n"
            . '3. Training sessions CRUD plugin plus live dashboard at /panel.';
        $this->store->start('s', $goal, AutonomyMode::Auto);
        $this->store->recordTurn('s', 'user', $goal);
        $probe = new SessionProgressProbe($this->events, 's');

        // Module 1 promoted with no house route observation ($observation === null) and 1 narrow plugin test todo.
        $this->store->recordToolCall('s', 'sandbox_promote', ['workspace' => 'w1'], (string) json_encode([
            'ok' => true,
            'promoted' => ['src/Plugins/Academies/Academies.php', 'tests/Plugins/Academies/AcademiesTest.php'],
            'evidence' => ['predicate' => 'promoted', 'subject' => 'w1', 'environment' => ['kind' => 'house'], 'from' => ['kind' => 'trial', 'workspace' => 'w1']],
            'observed' => [],
        ]), mutating: true);
        $this->store->setTodo('s', new Todo('t1', 'Implement Academies module', TodoStatus::Pending));
        $this->store->completeTodo('s', 't1', Evidence::testPassed('e1', 'tests/Plugins/Academies/AcademiesTest.php'));

        $verdict = $this->verdict();
        self::assertFalse($verdict['verified']);
        self::assertSame('recorded_work', $verdict['scope']);
        self::assertStringContainsString('lists 3 objectives', $verdict['reasons'][0]);
        self::assertStringContainsString('only 1 todo (t1) covering plugin «Academies» (tests/Plugins/Academies/AcademiesTest.php)', $verdict['reasons'][0]);

        $between = $this->betweenSteps();
        self::assertNotNull($between);
        self::assertFalse($between['verified']);
        self::assertArrayNotHasKey('epilogue', $this->step($probe, 0) ?? []);
        self::assertSame([], $this->facts(SessionProgressProbe::EPILOGUE_OPENED));

        // Second receipt for the SAME plugin still holds closure.
        $this->store->completeTodo('s', 't1', Evidence::testPassed('e2', 'tests/Plugins/Academies/AcademyServiceTest.php'));
        self::assertFalse($this->verdict()['verified']);
        self::assertFalse($this->betweenSteps()['verified'] ?? true);

        // Completing a second narrow plugin todo on a 3-objective ask STILL holds closure (only 2 < 3 distinct targets).
        $this->store->setTodo('s', new Todo('t2', 'Implement Athletes module', TodoStatus::Pending));
        $this->store->completeTodo('s', 't2', Evidence::testPassed('e3', 'tests/Plugins/Athletes/AthletesTest.php'));
        $twoOfThree = $this->verdict();
        self::assertFalse($twoOfThree['verified']);
        self::assertStringContainsString('lists 3 objectives', $twoOfThree['reasons'][0]);
        self::assertStringContainsString('only 2 todos (t1, t2) covering', $twoOfThree['reasons'][0]);
        self::assertFalse($this->betweenSteps()['verified'] ?? true);
        self::assertArrayNotHasKey('epilogue', $this->step($probe, 1) ?? []);

        // Positive control: completing a third distinct plugin todo covers all 3 objectives and opens the epilogue.
        $this->store->setTodo('s', new Todo('t3', 'Implement Training module', TodoStatus::Pending));
        $this->store->completeTodo('s', 't3', Evidence::testPassed('e4', 'tests/Plugins/Training/TrainingTest.php'));
        $closed = $this->verdict();
        self::assertTrue($closed['verified'], implode('; ', $closed['reasons']));
        self::assertTrue($this->betweenSteps()['verified'] ?? false);
        self::assertSame(SessionProgressProbe::EPILOGUE_CALLS, $this->step($probe, 2)['epilogue'] ?? null);
    }

    public function testMultiObjectiveGuardHoldsFewerDistinctNarrowTargetsThanObjectivesAndAdmitsBroadOrFullCoverage(): void
    {
        $threeObjectives = "Build the academy platform:\n"
            . "1. Academias CRUD plugin.\n"
            . "2. Atletas CRUD plugin.\n"
            . '3. Entrenamientos CRUD plugin.';

        // 1) 3 objectives, 2 narrow plugin todos -> HELD (with exact multi-todo wording).
        $this->store->start('s', $threeObjectives, AutonomyMode::Auto);
        $probe = new SessionProgressProbe($this->events, 's');
        $this->store->setTodo('s', new Todo('t1', 'Implement Academias', TodoStatus::Pending));
        $this->store->completeTodo('s', 't1', Evidence::testPassed('e1', 'tests/Plugins/Academias/AcademiasTest.php'));
        $this->store->setTodo('s', new Todo('t2', 'Implement Atletas', TodoStatus::Pending));
        $this->store->completeTodo('s', 't2', Evidence::testPassed('e2', 'tests/Plugins/Atletas/AtletasTest.php'));

        $held = $this->verdict();
        self::assertFalse($held['verified']);
        self::assertSame(
            'the standing ask lists 3 objectives, and only 2 todos (t1, t2) covering '
            . 'plugin «Academias» (tests/Plugins/Academias/AcademiasTest.php), '
            . 'plugin «Atletas» (tests/Plugins/Atletas/AtletasTest.php) '
            . 'were closed — track remaining deliverables with todos or declare a delivery scope',
            $held['reasons'][0],
        );
        self::assertFalse($this->betweenSteps()['verified'] ?? true);
        self::assertArrayNotHasKey('epilogue', $this->step($probe, 0) ?? []);

        // 2) Single-fault control: 3 objectives, 2 todos where 1 is broad suite (`tests`) -> ADMITTED.
        $this->setUp();
        $this->store->start('s', $threeObjectives, AutonomyMode::Auto);
        $this->store->setTodo('s', new Todo('t1', 'Implement Academias', TodoStatus::Pending));
        $this->store->completeTodo('s', 't1', Evidence::testPassed('e1', 'tests/Plugins/Academias/AcademiasTest.php'));
        $this->store->setTodo('s', new Todo('t2', 'Verify full suite', TodoStatus::Pending));
        $this->store->completeTodo('s', 't2', Evidence::testPassed('e2', 'tests'));
        self::assertTrue($this->verdict()['verified'], implode('; ', $this->verdict()['reasons']));
        self::assertTrue($this->betweenSteps()['verified'] ?? false);

        // 3) Single-fault control: 3 objectives, 3 distinct narrow plugin todos -> ADMITTED.
        $this->setUp();
        $this->store->start('s', $threeObjectives, AutonomyMode::Auto);
        $this->store->setTodo('s', new Todo('t1', 'Academias', TodoStatus::Pending));
        $this->store->completeTodo('s', 't1', Evidence::testPassed('e1', 'tests/Plugins/Academias/AcademiasTest.php'));
        $this->store->setTodo('s', new Todo('t2', 'Atletas', TodoStatus::Pending));
        $this->store->completeTodo('s', 't2', Evidence::testPassed('e2', 'tests/Plugins/Atletas/AtletasTest.php'));
        $this->store->setTodo('s', new Todo('t3', 'Entrenamientos', TodoStatus::Pending));
        $this->store->completeTodo('s', 't3', Evidence::testPassed('e3', 'tests/Plugins/Entrenamientos/EntrenamientosTest.php'));
        self::assertTrue($this->verdict()['verified'], implode('; ', $this->verdict()['reasons']));
        self::assertTrue($this->betweenSteps()['verified'] ?? false);

        // 4) Complete plan control (k >= N): 4 objectives with 4 closed todos all on 1 plugin MUST remain VERIFIED.
        $fourObjectives = "Build:\n1. Domain entity.\n2. Validation rules.\n3. Operations.\n4. HTTP tests.";
        $this->setUp();
        $this->store->start('s', $fourObjectives, AutonomyMode::Auto);
        for ($i = 1; $i <= 4; ++$i) {
            $this->store->setTodo('s', new Todo("t{$i}", "Step {$i}", TodoStatus::Pending));
            $this->store->completeTodo('s', "t{$i}", Evidence::testPassed("e{$i}", "tests/Plugins/Academias/Step{$i}Test.php"));
        }
        self::assertTrue($this->verdict()['verified'], implode('; ', $this->verdict()['reasons']));
        self::assertTrue($this->betweenSteps()['verified'] ?? false);

        // 5) Complete plan control (k >= N): 3 objectives with 3 closed todos all on /blog MUST remain VERIFIED.
        $this->setUp();
        $this->store->start('s', $threeObjectives, AutonomyMode::Auto);
        for ($i = 1; $i <= 3; ++$i) {
            $this->store->setTodo('s', new Todo("t{$i}", "Blog slice {$i}", TodoStatus::Pending));
            $this->store->completeTodo('s', "t{$i}", new Evidence("e{$i}", EvidenceKind::ScreenServed, '/blog'));
        }
        self::assertTrue($this->verdict()['verified'], implode('; ', $this->verdict()['reasons']));

        // 6) Complete plan control (k >= N): 2 objectives with 2 closed todos both on 1 plugin MUST remain VERIFIED.
        $twoObjectives = "Deliver:\n1. Academias CRUD.\n2. Academias validation.";
        $this->setUp();
        $this->store->start('s', $twoObjectives, AutonomyMode::Auto);
        $this->store->setTodo('s', new Todo('t1', 'Academias CRUD', TodoStatus::Pending));
        $this->store->completeTodo('s', 't1', Evidence::testPassed('e1', 'tests/Plugins/Academias/AcademiasTest.php'));
        $this->store->setTodo('s', new Todo('t2', 'Academias validation', TodoStatus::Pending));
        $this->store->completeTodo('s', 't2', Evidence::testPassed('e2', 'tests/Plugins/Academias/ValidationTest.php'));
        self::assertTrue($this->verdict()['verified'], implode('; ', $this->verdict()['reasons']));

        // 7) Route observation present + 2 narrow todos (route + plugin) on 4-objective ask -> HELD in derive() & betweenSteps().
        $fourWithPanel = "Build:\n1. Academias.\n2. Atletas.\n3. Entrenamientos.\n4. Dashboard GET /panel.";
        $this->setUp();
        $this->store->start('s', $fourWithPanel, AutonomyMode::Auto);
        $probeObserved = new SessionProgressProbe($this->events, 's');
        $panelSeq = $this->promote(['src/Plugins/Panel/Panel.php'], $this->wholeOperations(), [$this->served('/panel')]);
        $this->store->setTodo('s', new Todo('t1', 'Panel route', TodoStatus::Pending));
        $this->store->completeTodo('s', 't1', new Evidence('e1', EvidenceKind::ScreenServed, '/panel'));
        $this->store->setTodo('s', new Todo('t2', 'Atletas', TodoStatus::Pending));
        $this->store->completeTodo('s', 't2', Evidence::testPassed('e2', 'tests/Plugins/Atletas/AtletasTest.php'));
        $observedHeld = $this->verdict();
        self::assertFalse($observedHeld['verified']);
        self::assertStringContainsString("only 2 todos (t1, t2) covering the observed route «/panel» (seq {$panelSeq}), plugin «Atletas»", $observedHeld['reasons'][0]);
        self::assertFalse($this->betweenSteps()['verified'] ?? true);
        self::assertArrayNotHasKey('epilogue', $this->step($probeObserved, 0) ?? []);

        // 8) Route observation present + 2 distinct narrow plugin todos on 4-objective ask -> HELD.
        $this->setUp();
        $this->store->start('s', $fourWithPanel, AutonomyMode::Auto);
        $this->promote(['src/Plugins/Panel/Panel.php'], $this->wholeOperations(), [$this->served('/panel')]);
        $this->store->setTodo('s', new Todo('t1', 'Academias', TodoStatus::Pending));
        $this->store->completeTodo('s', 't1', Evidence::testPassed('e1', 'tests/Plugins/Academias/AcademiasTest.php'));
        $this->store->setTodo('s', new Todo('t2', 'Atletas', TodoStatus::Pending));
        $this->store->completeTodo('s', 't2', Evidence::testPassed('e2', 'tests/Plugins/Atletas/AtletasTest.php'));
        self::assertFalse($this->verdict()['verified']);
        self::assertFalse($this->betweenSteps()['verified'] ?? true);

        // 9) Route observation present + 2 distinct narrow route todos on 4-objective ask -> HELD.
        $this->setUp();
        $this->store->start('s', $fourWithPanel, AutonomyMode::Auto);
        $this->promote(['src/Plugins/Panel/Panel.php'], $this->wholeOperations(), [$this->served('/panel')]);
        $this->store->setTodo('s', new Todo('t1', 'Route A', TodoStatus::Pending));
        $this->store->completeTodo('s', 't1', new Evidence('e1', EvidenceKind::ScreenServed, '/panel'));
        $this->store->setTodo('s', new Todo('t2', 'Route B', TodoStatus::Pending));
        $this->store->completeTodo('s', 't2', new Evidence('e2', EvidenceKind::ScreenServed, '/other'));
        self::assertFalse($this->verdict()['verified']);
        self::assertFalse($this->betweenSteps()['verified'] ?? true);

        // 10) Mixed narrow targets (1 plugin + 1 route on 3 objectives) -> HELD; adding 3rd distinct target -> ADMITTED.
        $this->setUp();
        $this->store->start('s', $threeObjectives, AutonomyMode::Auto);
        $this->store->setTodo('s', new Todo('t1', 'Academias', TodoStatus::Pending));
        $this->store->completeTodo('s', 't1', Evidence::testPassed('e1', 'tests/Plugins/Academias/AcademiasTest.php'));
        $this->store->setTodo('s', new Todo('t2', 'Panel route', TodoStatus::Pending));
        $this->store->completeTodo('s', 't2', new Evidence('e2', EvidenceKind::ScreenServed, '/panel'));
        self::assertFalse($this->verdict()['verified']);
        $this->store->setTodo('s', new Todo('t3', 'Atletas', TodoStatus::Pending));
        $this->store->completeTodo('s', 't3', Evidence::testPassed('e3', 'tests/Plugins/Atletas/AtletasTest.php'));
        self::assertTrue($this->verdict()['verified'], implode('; ', $this->verdict()['reasons']));

        // 11) DeliveryScope bypass still governs betweenSteps().
        DeliveryScope::record($this->events, 's', DeliveryScopeTest::scope(), ObservedExecutor::unknown());
        self::assertNull($this->betweenSteps());
    }

    public function testSingleNarrowTodoWithoutObservationPreservesBroaderSingleObjectiveAndDeliveryScopeControls(): void
    {
        $multiGoal = "Build:\n1. Academies module.\n2. Athletes module.\n3. Training module.";

        // Control A: 1 todo backed by full-suite test evidence closes cleanly.
        $this->store->start('s', $multiGoal, AutonomyMode::Auto);
        $this->store->setTodo('s', new Todo('t1', 'Verify full suite', TodoStatus::Pending));
        $this->store->completeTodo('s', 't1', Evidence::testPassed('e1', 'vendor/bin/phpunit'));
        self::assertTrue($this->verdict()['verified'], implode('; ', $this->verdict()['reasons']));
        self::assertTrue($this->betweenSteps()['verified'] ?? false);

        // Control B: 1 todo backed by tests across multiple plugins closes cleanly.
        $this->setUp();
        $this->store->start('s', $multiGoal, AutonomyMode::Auto);
        $this->store->setTodo('s', new Todo('t1', 'Verify all plugins', TodoStatus::Pending));
        $this->store->completeTodo('s', 't1', Evidence::testPassed('e1', 'tests/Plugins/Academies/AcademiesTest.php'));
        $this->store->completeTodo('s', 't1', Evidence::testPassed('e2', 'tests/Plugins/Athletes/AthletesTest.php'));
        self::assertTrue($this->verdict()['verified'], implode('; ', $this->verdict()['reasons']));

        // Control C: 1 todo backed by operation_ok closes cleanly.
        $this->setUp();
        $this->store->start('s', $multiGoal, AutonomyMode::Auto);
        $this->store->setTodo('s', new Todo('t1', 'Deliver modules', TodoStatus::Pending));
        $this->store->completeTodo('s', 't1', Evidence::operationOk('e1', 'sandbox_promote'));
        self::assertTrue($this->verdict()['verified'], implode('; ', $this->verdict()['reasons']));

        // Control D: single-objective ask with 1 narrow plugin test todo closes cleanly.
        $this->setUp();
        $this->store->start('s', 'Build the Academies plugin with tests.', AutonomyMode::Auto);
        $this->store->setTodo('s', new Todo('t1', 'Implement Academies', TodoStatus::Pending));
        $this->store->completeTodo('s', 't1', Evidence::testPassed('e1', 'tests/Plugins/Academies/AcademiesTest.php'));
        self::assertTrue($this->verdict()['verified'], implode('; ', $this->verdict()['reasons']));

        // Control E: reopened todo after goal change ignores historical broad receipt and holds on narrow plugin test.
        $this->setUp();
        $this->store->start('s', 'Build initial plugin', AutonomyMode::Auto);
        $this->notebookCall('todo', ['text' => 'Deliver plugin']);
        $this->store->recordToolCall('s', 'sandbox_promote', ['workspace' => 'w0'], '{"ok":true}', mutating: true);
        self::assertTrue($this->notebookCall('work:claim-verified', ['todo' => 't1', 'kind' => 'operation-ok', 'reference' => 'sandbox_promote'])['ok'] ?? false);
        self::assertTrue($this->verdict()['verified']);

        $this->store->setGoal('s', $multiGoal);
        $this->notebookCall('todo', ['id' => 't1', 'status' => 'in_progress']);
        $this->store->recordToolCall('s', 'test', ['path' => 'tests/Plugins/Academies/AcademiesTest.php'], (string) json_encode([
            'ran_in_trial' => true, 'applied' => false, 'workspace' => 'w1', 'changed' => [],
            'output' => ['ok' => true, 'ran' => true, 'tests' => 2, 'assertions' => 4, 'failures' => 0, 'errors' => 0],
        ]), mutating: true);
        self::assertTrue($this->notebookCall('work:claim-verified', ['todo' => 't1', 'kind' => 'test-passed', 'reference' => 'tests/Plugins/Academies/AcademiesTest.php'])['ok'] ?? false);
        self::assertFalse($this->verdict()['verified']);
        self::assertFalse($this->betweenSteps()['verified'] ?? true);
        self::assertStringContainsString('only 1 todo (t1) covering plugin «Academies»', $this->verdict()['reasons'][0]);

        // Control F: single narrow screen-served todo without house observation also holds on multi-objective ask.
        $this->setUp();
        $this->store->start('s', $multiGoal, AutonomyMode::Auto);
        $this->store->setTodo('s', new Todo('t1', 'Serve panel', TodoStatus::Pending));
        $this->store->completeTodo('s', 't1', new Evidence('e1', EvidenceKind::ScreenServed, '/panel'));
        self::assertFalse($this->verdict()['verified']);
        self::assertStringContainsString('only 1 todo (t1) covering route «/panel»', $this->verdict()['reasons'][0]);

        // Control G: declared DeliveryScope stays governed by DeliveryClosure (betweenSteps returns null).
        DeliveryScope::record($this->events, 's', DeliveryScopeTest::scope(), ObservedExecutor::unknown());
        self::assertNull($this->betweenSteps());
    }

    public function testNarrowPluginTestCanonicalizesLexicalSegmentsAndAbsolutePaths(): void
    {
        $multiGoal = "Build:\n1. Academies module.\n2. Athletes module.\n3. Training module.";

        // Single-plugin paths with redundant slashes, dot segments, parent jumps into one plugin, backslashes, or absolute roots must HOLD.
        $narrowCases = [
            'double slash' => ['tests//Plugins/Academies/AcademiesTest.php', 'Academies'],
            'dot segment' => ['tests/./Plugins/Academies/AcademiesTest.php', 'Academies'],
            'absolute house path' => ['/abs/house/tests/Plugins/Academies/AcademiesTest.php', 'Academies'],
            'absolute root with spaces' => ['/tmp/Club Deportivo/tests/Plugins/Academies/AcademiesTest.php', 'Academies'],
            'subdir with spaces' => ['tests/Plugins/Academies/League One/Example0Test.php', 'Academies'],
            'nested tests dir inside plugin (relative)' => ['tests/Plugins/Academies/Domain/tests/Unit/Example2Test.php', 'Academies'],
            'nested tests dir inside plugin (absolute)' => ['/tmp/mini/tests/Plugins/Academies/Domain/tests/Unit/Example2Test.php', 'Academies'],
            'parent-relative house alias' => ['../mini/tests/Plugins/Academies/AcademiesTest.php', 'Academies'],
            'parent traversal to sibling plugin' => ['tests/Plugins/Academies/../Athletes/AthletesTest.php', 'Athletes'],
            'phpunit prefix with dot and double slash' => ['vendor/bin/phpunit tests//./Plugins/Academies/AcademiesTest.php', 'Academies'],
            'windows separators' => ['tests\\Plugins\\Academies\\AcademiesTest.php', 'Academies'],
        ];
        foreach ($narrowCases as $label => [$reference, $plugin]) {
            $this->setUp();
            $this->store->start('s', $multiGoal, AutonomyMode::Auto);
            $probe = new SessionProgressProbe($this->events, 's');
            $this->store->setTodo('s', new Todo('t1', 'Implement module', TodoStatus::Pending));
            $this->store->completeTodo('s', 't1', Evidence::testPassed('e1', $reference));

            $verdict = $this->verdict();
            self::assertFalse($verdict['verified'], "{$label} ({$reference}) must hold multi-objective closure");
            self::assertStringContainsString("only 1 todo (t1) covering plugin «{$plugin}» ({$reference})", $verdict['reasons'][0], $label);
            self::assertFalse($this->betweenSteps()['verified'] ?? true, "{$label} must also hold betweenSteps");
            self::assertArrayNotHasKey('epilogue', $this->step($probe, 0) ?? [], "{$label} must not open epilogue");
        }

        // Two receipts resolving to the SAME plugin via different spellings/casing still hold closure.
        $this->setUp();
        $this->store->start('s', $multiGoal, AutonomyMode::Auto);
        $this->store->setTodo('s', new Todo('t1', 'Implement Academies', TodoStatus::Pending));
        $this->store->completeTodo('s', 't1', Evidence::testPassed('e1', 'tests/Plugins/Academies/AcademiesTest.php'));
        $this->store->completeTodo('s', 't1', Evidence::testPassed('e2', '/abs/house/tests/Plugins/academies/ServiceTest.php'));
        self::assertFalse($this->verdict()['verified']);
        self::assertFalse($this->betweenSteps()['verified'] ?? true);

        // Paths resolving above a single plugin directory (full tests/ or tests/Plugins/) are broad and close cleanly.
        $broadCases = [
            'escape to tests root' => 'tests/Plugins/Academies/../..',
            'escape to Plugins root' => 'tests/Plugins/Academies/..',
            'parent-relative escape to tests root' => '../mini/tests/Plugins/Academies/../..',
            'absolute escape to tests root' => '/abs/house/tests/Plugins/Academies/../..',
            'outer tests/Plugins directory running full app tests' => '/var/tmp/tests/Plugins/demo/app/tests',
        ];
        foreach ($broadCases as $label => $reference) {
            $this->setUp();
            $this->store->start('s', $multiGoal, AutonomyMode::Auto);
            $this->store->setTodo('s', new Todo('t1', 'Verify full suite', TodoStatus::Pending));
            $this->store->completeTodo('s', 't1', Evidence::testPassed('e1', $reference));

            $verdict = $this->verdict();
            self::assertTrue($verdict['verified'], "{$label} ({$reference}) must close cleanly: " . implode('; ', $verdict['reasons']));
            self::assertTrue($this->betweenSteps()['verified'] ?? false, "{$label} must also verify betweenSteps");
        }

        // Two receipts resolving to two distinct plugins (one via `..`) are broad and close cleanly.
        $this->setUp();
        $this->store->start('s', $multiGoal, AutonomyMode::Auto);
        $this->store->setTodo('s', new Todo('t1', 'Verify plugins', TodoStatus::Pending));
        $this->store->completeTodo('s', 't1', Evidence::testPassed('e1', 'tests/Plugins/Academies/AcademiesTest.php'));
        $this->store->completeTodo('s', 't1', Evidence::testPassed('e2', 'tests/Plugins/Academies/../Athletes/AthletesTest.php'));
        self::assertTrue($this->verdict()['verified'], implode('; ', $this->verdict()['reasons']));
        self::assertTrue($this->betweenSteps()['verified'] ?? false);
    }

    public function testLiveTestHandlerParityAcrossSpacesNestedTestsParentAliasesAndBroadSuites(): void
    {
        $base = sys_get_temp_dir() . '/milpa-closure-paths-' . bin2hex(random_bytes(5));
        $houseSpaces = $base . '/Club Deportivo';
        $houseNestedOuter = $base . '/tests/Plugins/demo/app';
        $multiGoal = "Build:\n1. Academies module.\n2. Athletes module.\n3. Training module.";
        $runner = new class () extends ProcessRunner {
            public function run(array $command, string $cwd, int $timeoutSeconds): array
            {
                return ['exit' => 0, 'output' => "OK (1 test, 1 assertion)\n"];
            }
        };
        try {
            // Prepare House A ("Club Deportivo", spaces in root + subdir + nested tests/ inside plugin).
            foreach ([
                $houseSpaces . '/vendor/bin',
                $houseSpaces . '/tests/Plugins/Academies/League One',
                $houseSpaces . '/tests/Plugins/Academies/Domain/tests/Unit',
                $houseSpaces . '/tests/Plugins/Athletes',
            ] as $dir) {
                mkdir($dir, 0o777, true);
            }
            file_put_contents($houseSpaces . '/vendor/bin/phpunit', "#!/usr/bin/env php\n");
            foreach ([
                'tests/Plugins/Academies/AcademiesTest.php',
                'tests/Plugins/Academies/League One/Example0Test.php',
                'tests/Plugins/Academies/Domain/tests/Unit/Example2Test.php',
                'tests/Plugins/Athletes/AthletesTest.php',
            ] as $rel) {
                file_put_contents($houseSpaces . '/' . $rel, "<?php\n");
            }

            // Prepare House B (outer parent path itself contains `tests/Plugins/demo`).
            foreach ([
                $houseNestedOuter . '/vendor/bin',
                $houseNestedOuter . '/tests/Plugins/Academies',
                $houseNestedOuter . '/tests/Feature',
            ] as $dir) {
                mkdir($dir, 0o777, true);
            }
            file_put_contents($houseNestedOuter . '/vendor/bin/phpunit', "#!/usr/bin/env php\n");
            file_put_contents($houseNestedOuter . '/tests/Plugins/Academies/AcademiesTest.php', "<?php\n");
            file_put_contents($houseNestedOuter . '/tests/Feature/AppTest.php', "<?php\n");

            $realSpaces = realpath($houseSpaces);
            $realOuter = realpath($houseNestedOuter);
            self::assertIsString($realSpaces);
            self::assertIsString($realOuter);

            // Narrow cases: every relative, absolute, space-bearing, nested-tests, and parent-alias spelling MUST HOLD.
            $narrowRuns = [
                'relative plugin test' => [$realSpaces, 'tests/Plugins/Academies/AcademiesTest.php', 'Academies'],
                'absolute root with spaces' => [$realSpaces, $realSpaces . '/tests/Plugins/Academies/AcademiesTest.php', 'Academies'],
                'relative subdir with spaces' => [$realSpaces, 'tests/Plugins/Academies/League One/Example0Test.php', 'Academies'],
                'absolute subdir with spaces' => [$realSpaces, $realSpaces . '/tests/Plugins/Academies/League One/Example0Test.php', 'Academies'],
                'relative nested tests inside plugin' => [$realSpaces, 'tests/Plugins/Academies/Domain/tests/Unit/Example2Test.php', 'Academies'],
                'absolute nested tests inside plugin' => [$realSpaces, $realSpaces . '/tests/Plugins/Academies/Domain/tests/Unit/Example2Test.php', 'Academies'],
                'parent-relative alias into house' => [$realSpaces, '../Club Deportivo/tests/Plugins/Academies/AcademiesTest.php', 'Academies'],
                'narrow plugin inside outer tests/Plugins house' => [$realOuter, $realOuter . '/tests/Plugins/Academies/AcademiesTest.php', 'Academies'],
            ];
            foreach ($narrowRuns as $label => [$houseRoot, $pathArg, $expectedPlugin]) {
                [$verdict, $between, $step] = $this->runLiveTestAndClaim($houseRoot, $pathArg, $multiGoal, $runner);
                self::assertFalse($verdict['verified'], "{$label} ({$pathArg}) must hold closure");
                self::assertStringContainsString("only 1 todo (t1) covering plugin «{$expectedPlugin}» ({$pathArg})", $verdict['reasons'][0], $label);
                self::assertFalse($between['verified'] ?? true, "{$label} must hold betweenSteps");
                self::assertArrayNotHasKey('epilogue', $step ?? [], "{$label} must not open epilogue");
            }

            // Broad cases: full tests/, parent traversal up to tests/, and full app tests/Feature/ MUST CLOSE.
            $broadRuns = [
                'relative tests dir' => [$realSpaces, 'tests'],
                'escape above plugin to tests dir' => [$realSpaces, 'tests/Plugins/Academies/../..'],
                'outer tests/Plugins dir running full app tests' => [$realOuter, $realOuter . '/tests'],
                'outer tests/Plugins dir running non-plugin Feature test' => [$realOuter, $realOuter . '/tests/Feature/AppTest.php'],
            ];
            foreach ($broadRuns as $label => [$houseRoot, $pathArg]) {
                [$verdict, $between, $step] = $this->runLiveTestAndClaim($houseRoot, $pathArg, $multiGoal, $runner);
                self::assertTrue($verdict['verified'], "{$label} ({$pathArg}) must close cleanly: " . implode('; ', $verdict['reasons']));
                self::assertTrue($between['verified'] ?? false, "{$label} must verify betweenSteps");
                self::assertSame(SessionProgressProbe::EPILOGUE_CALLS, $step['epilogue'] ?? null, "{$label} must open epilogue");
            }
        } finally {
            TinyHouse::remove($base);
        }
    }

    /**
     * Executes real `TestHandler`, records the receipt via `SessionToolReceipts`, claims `test-passed`
     * via `SessionBookkeeping`, and returns `[verdict, betweenSteps, progressStep]`.
     *
     * @return array{0: array<string, mixed>, 1: array<string, mixed>|null, 2: array<string, mixed>|null}
     */
    private function runLiveTestAndClaim(string $houseRoot, string $pathArg, string $goal, ProcessRunner $runner): array
    {
        $this->setUp();
        $this->store->start('s', $goal, AutonomyMode::Auto);
        $this->store->recordTurn('s', 'user', $goal);
        $session = $this->store->load('s');
        self::assertNotNull($session);

        $handler = new TestHandler(new RootResolver($houseRoot), $runner);
        $out = $handler->handle(['path' => $pathArg]);
        self::assertTrue($out['ok'], (string) ($out['error'] ?? 'test handler failed'));

        $receipts = new SessionToolReceipts($this->store, $session, $houseRoot);
        $testOp = new Operation('test', 'Run tests', static fn (): array => $out, mutating: false);
        $receipts->recorded(
            'test',
            ['path' => $pathArg],
            json_encode($out, \JSON_THROW_ON_ERROR),
            true,
            static fn (): Operation => $testOp,
            static fn (): ?string => null,
        );

        $this->notebookCall('todo', ['text' => 'Verify tests']);
        $claimed = $this->notebookCall('work:claim-verified', ['todo' => 't1', 'kind' => 'test-passed', 'reference' => $pathArg]);
        self::assertTrue($claimed['ok'] ?? false, 'work:claim-verified rejected: ' . json_encode($claimed));

        $probe = new SessionProgressProbe($this->events, 's');

        return [$this->verdict(), $this->betweenSteps(), $this->step($probe, 0)];
    }

    /**
     * @param array<string, mixed> $input
     *
     * @return array<string, mixed>
     */
    private function notebookCall(string $operation, array $input): array
    {
        foreach ((new SessionBookkeeping($this->store, 's', $this->events))->operations() as $op) {
            if ($op->name === $operation) {
                self::assertIsCallable($op->handler);
                /** @var array<string, mixed> */
                return ($op->handler)($input);
            }
        }
        self::fail("Operation {$operation} was not offered by SessionBookkeeping.");
    }
}
