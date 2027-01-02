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
use Milpa\AppRuntime\Agent\StandingAsk;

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

        // Completing the second todo closes cleanly and opens the epilogue.
        $this->store->completeTodo('s', 't2', Evidence::testPassed('e2', 'tests/Plugins/Training'));
        $closed = $this->verdict();
        self::assertTrue($closed['verified'], implode('; ', $closed['reasons']));
        self::assertSame(SessionProgressProbe::EPILOGUE_CALLS, $this->step($probe, 1)['epilogue'] ?? null);
    }

    public function testSingleTodoWithBroaderEvidenceOrSingleObjectiveGoalStillClosesCleanly(): void
    {
        // Control 1: multi-objective ask with 1 todo backed by test evidence (not just screen-served /ping) closes.
        $this->store->start('s', self::MULTI_GOAL, AutonomyMode::Auto);
        $this->promotePingAndRentals($this->wholeOperations());
        $this->store->setTodo('s', new Todo('t1', 'Verify full rentals suite', TodoStatus::Pending));
        $this->store->completeTodo('s', 't1', Evidence::testPassed('e1', 'tests/Plugins/Rentals'));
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

        // Positive control on Variant A: reopening t1 and closing with a fresh post-cutoff test-passed receipt closes cleanly.
        $this->notebookCall('todo', ['id' => 't1', 'status' => 'in_progress']);
        $this->store->recordToolCall('s', 'test', ['path' => 'tests/Plugins/Panel'], (string) json_encode([
            'ran_in_trial' => true, 'applied' => false, 'workspace' => 'wt', 'changed' => [],
            'output' => ['ok' => true, 'ran' => true, 'tests' => 2, 'assertions' => 4, 'failures' => 0, 'errors' => 0],
        ]), mutating: true);
        $claimedTest = $this->notebookCall('work:claim-verified', ['todo' => 't1', 'kind' => 'test-passed', 'reference' => 'tests/Plugins/Panel']);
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

        // Positive control 1: completing a second todo closes cleanly and opens the epilogue.
        $this->store->setTodo('s', new Todo('t2', 'Implement Athletes and Training modules', TodoStatus::Pending));
        $this->store->completeTodo('s', 't2', Evidence::testPassed('e3', 'tests/Plugins/Athletes/AthletesTest.php'));
        $closed = $this->verdict();
        self::assertTrue($closed['verified'], implode('; ', $closed['reasons']));
        self::assertTrue($this->betweenSteps()['verified'] ?? false);
        self::assertSame(SessionProgressProbe::EPILOGUE_CALLS, $this->step($probe, 1)['epilogue'] ?? null);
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
