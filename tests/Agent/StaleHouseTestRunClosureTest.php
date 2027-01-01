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
use Milpa\Agent\SessionEvent;
use Milpa\Agent\SessionStore;
use Milpa\Agent\Todo;
use Milpa\Agent\TodoStatus;
use Milpa\AppRuntime\Agent\ClosureVerdict;
use Milpa\AppRuntime\Agent\LegClosure;
use Milpa\AppRuntime\Agent\SessionProgressProbe;
use Milpa\AppRuntime\Agent\WhatAPromotionLands;
use Milpa\EventStore\Event;
use Milpa\EventStore\InMemoryEventStore;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Stale full test run hold in {@see ClosureVerdict}, {@see LegClosure}, and {@see SessionProgressProbe}.
 *
 * @internal
 */
final class StaleHouseTestRunClosureTest extends TestCase
{
    private InMemoryEventStore $events;

    private SessionStore $store;

    protected function setUp(): void
    {
        $this->events = new InMemoryEventStore();
        $this->store = new SessionStore($this->events);
        $this->store->start('s', 'Serve GET /blog and keep tests green', AutonomyMode::Auto);
    }

    public function testHouseChangeAfterPassingFullTestHoldsBothClosureVerdictAndPrematureEpilogueUntilRetested(): void
    {
        $lasting = static fn (string $tool, array $args): ?bool => $tool === 'test' ? false : null;
        $probe = new SessionProgressProbe($this->events, 's', $lasting);

        // 1. Passing unscoped full test run on the house.
        $this->modelCalled();
        $firstTestSeq = $this->recordHouseFullTest(tests: 12);

        // 2. Subsequent promotion changes the house and serves GET /blog -> 200.
        $this->modelCalled();
        $promoteSeq = $this->recordPromotionWithServedBlog('w1', ['src/Plugins/Blog/Blog.php']);

        // 3. Even with a fresh served route observation, closure AND epilogue MUST hold because full test is stale.
        $step1 = $probe->afterStep(1);
        self::assertArrayNotHasKey('epilogue', $step1 ?? [], 'epilogue must not open while full tests are stale');
        self::assertSame([], array_filter($this->store->stream('s'), static fn (Event $e): bool => $e->type === SessionProgressProbe::EPILOGUE_OPENED));

        $session = $this->store->load('s');
        self::assertNotNull($session);
        $between = LegClosure::betweenSteps($session, $this->store->stream('s'), $lasting);
        self::assertNotNull($between);
        self::assertFalse($between['verified']);
        self::assertContains(
            "the house changed at seq {$promoteSeq} after the last full test run (seq {$firstTestSeq}) — re-run `test` to confirm the house suite is still green",
            $between['reasons'],
        );

        $atEnd = LegClosure::atTheEnd($session, $this->store->stream('s'), static fn (): array => [], $lasting);
        self::assertFalse($atEnd['verified']);
        self::assertSame($between['reasons'], $atEnd['reasons']);

        // 4. Re-running a SCOPED test does NOT clear the stale full test hold.
        $this->modelCalled();
        $this->store->recordToolCall(
            's',
            'test',
            ['filter' => 'BlogTest'],
            (string) json_encode(['ok' => true, 'ran' => true, 'tests' => 2, 'errors' => 0, 'failures' => 0, 'output' => 'OK']),
            ok: true,
            mutating: true,
        );
        $step2 = $probe->afterStep(2);
        self::assertArrayNotHasKey('epilogue', $step2 ?? [], 'scoped test cannot lift stale full test hold');
        $afterScoped = ClosureVerdict::derive($session, $this->store->facts('s'), $this->store->stream('s'), $lasting);
        self::assertFalse($afterScoped['verified']);

        // 5. Re-running the UNSCOPED full test clears the hold and allows closure + epilogue.
        $this->modelCalled();
        $this->recordHouseFullTest(tests: 14);
        $session = $this->store->load('s');
        self::assertNotNull($session);
        $fresh = ClosureVerdict::derive($session, $this->store->facts('s'), $this->store->stream('s'), $lasting);
        self::assertTrue($fresh['verified'], implode('; ', $fresh['reasons']));
        self::assertSame([], $fresh['reasons']);

        $epilogue = $probe->afterStep(3);
        self::assertNotNull($epilogue);
        self::assertSame(SessionProgressProbe::EPILOGUE_CALLS, $epilogue['epilogue'] ?? null);
    }

    public function testSessionWithoutAnyFullTestRunRemainsBackwardsCompatible(): void
    {
        $this->store->setTodo('s', new Todo('t1', 'Ship blog', TodoStatus::Pending));
        $this->store->completeTodo('s', 't1', Evidence::testPassed('e1', 'BlogTest', 't1'));
        // Only a scoped test ran before the change.
        $this->store->recordToolCall(
            's',
            'test',
            ['path' => 'tests/Plugins/Blog/BlogTest.php'],
            (string) json_encode(['ok' => true, 'ran' => true, 'tests' => 3, 'errors' => 0, 'failures' => 0]),
            ok: true,
            mutating: true,
        );
        $this->recordPromotionWithServedBlog('w1', ['src/Plugins/Blog/Blog.php']);

        $session = $this->store->load('s');
        self::assertNotNull($session);
        $verdict = ClosureVerdict::derive($session, $this->store->facts('s'), $this->store->stream('s'));
        self::assertTrue($verdict['verified'], implode('; ', $verdict['reasons']));
    }

    public function testHouseFullTestWithDefaultNullLastingStillVerifiesWhenNothingChangedAfterIt(): void
    {
        // Even without a $lasting classifier, a direct house `test` recorded mutating:true at seq N
        // must not flag itself as a change after seq N on a todo-verified session.
        $this->store->start('s-todo', 'Build BlogService and keep tests green', AutonomyMode::Auto);
        $this->store->setTodo('s-todo', new Todo('t1', 'Ship service', TodoStatus::Pending));
        $this->store->completeTodo('s-todo', 't1', Evidence::testPassed('e1', 'BlogTest', 't1'));
        $this->store->recordToolCall(
            's-todo',
            'sandbox_promote',
            ['workspace' => 'w1'],
            (string) json_encode(['ok' => true, 'promoted' => ['config/x.php']]),
            ok: true,
            mutating: true,
        );
        $this->store->recordToolCall(
            's-todo',
            'test',
            [],
            (string) json_encode([
                'ok' => true,
                'ran' => true,
                'tests' => 10,
                'assertions' => 20,
                'failures' => 0,
                'errors' => 0,
                'output' => 'OK (10 tests)',
                'house_writes' => [],
            ]),
            ok: true,
            mutating: true,
        );

        $session = $this->store->load('s-todo');
        self::assertNotNull($session);
        $verdict = ClosureVerdict::derive($session, $this->store->facts('s-todo'), $this->store->stream('s-todo'));
        self::assertTrue($verdict['verified'], implode('; ', $verdict['reasons']));
    }

    public function testTrialTestedPromotionFailsClosedWhenAnotherHouseChangeIntervenedBeforePromote(): void
    {
        $lasting = static fn (string $tool, array $args): ?bool => $tool === 'test' ? false : null;
        $report = ['src/Plugins/Blog/Blog.php' => ['status' => 'modified', 'sha256' => hash('sha256', 'v1')]];
        $digest = WhatAPromotionLands::digestOf($report);

        $this->appendTrialRun('w1', 'test', $report);
        $testSeq = $this->recordTrialFullTest('w1', tests: 8);
        // Another lasting house change lands between w1's trial test and w1's promotion.
        $this->store->recordToolCall(
            's',
            'sandbox_promote',
            ['workspace' => 'w-other'],
            (string) json_encode(['ok' => true, 'promoted' => ['src/Other.php']]),
            ok: true,
            mutating: true,
        );
        $this->appendTrialPromoted('w1', ['src/Plugins/Blog/Blog.php'], $digest);
        $promoteSeq = $this->recordPromotionWithServedBlog('w1', ['src/Plugins/Blog/Blog.php']);

        $session = $this->store->load('s');
        self::assertNotNull($session);
        $verdict = ClosureVerdict::derive($session, $this->store->facts('s'), $this->store->stream('s'), $lasting);
        self::assertFalse($verdict['verified']);
        self::assertContains(
            "the house changed at seq {$promoteSeq} after the last full test run (seq {$testSeq}) — re-run `test` to confirm the house suite is still green",
            $verdict['reasons'],
        );
    }

    public function testTrialTestedPromotionVerifiesOnlyWhenExactDigestMatchesWithoutMergeOrInterveningChange(): void
    {
        $lasting = static fn (string $tool, array $args): ?bool => $tool === 'test' ? false : null;
        $report = ['src/Plugins/Blog/Blog.php' => ['status' => 'modified', 'sha256' => hash('sha256', 'v1')]];
        $digest = WhatAPromotionLands::digestOf($report);

        $this->appendTrialRun('w1', 'test', $report);
        $this->recordTrialFullTest('w1', tests: 8);
        $this->appendTrialPromoted('w1', ['src/Plugins/Blog/Blog.php'], $digest);
        $this->recordPromotionWithServedBlog('w1', ['src/Plugins/Blog/Blog.php']);

        $session = $this->store->load('s');
        self::assertNotNull($session);
        $verdict = ClosureVerdict::derive($session, $this->store->facts('s'), $this->store->stream('s'), $lasting);
        self::assertTrue($verdict['verified'], implode('; ', $verdict['reasons']));
    }

    public function testTrialTestedPromotionFailsClosedWhenKeyedMergeAlteredPromotedBytes(): void
    {
        $lasting = static fn (string $tool, array $args): ?bool => $tool === 'test' ? false : null;
        $report = [
            'src/Plugins/Blog/Blog.php' => ['status' => 'added', 'sha256' => hash('sha256', 'blog')],
            'config/plugins.php' => ['status' => 'modified', 'sha256' => hash('sha256', 'plugins-trial')],
        ];
        $digest = WhatAPromotionLands::digestOf($report);

        $this->appendTrialRun('w1', 'test', $report);
        $testSeq = $this->recordTrialFullTest('w1', tests: 8);
        $this->appendTrialPromoted('w1', array_keys($report), $digest);
        $promoteSeq = $this->recordPromotionWithServedBlog('w1', array_keys($report), merged: [
            'config/plugins.php' => ['App\\Plugins\\Blog\\Blog'],
        ]);

        $session = $this->store->load('s');
        self::assertNotNull($session);
        $verdict = ClosureVerdict::derive($session, $this->store->facts('s'), $this->store->stream('s'), $lasting);
        self::assertFalse($verdict['verified']);
        self::assertContains(
            "the house changed at seq {$promoteSeq} after the last full test run (seq {$testSeq}) — re-run `test` to confirm the house suite is still green",
            $verdict['reasons'],
        );
    }

    public function testTrialTestedPromotionFailsClosedWhenDiffDigestChangedAfterTrialTestOrAnotherChangeIntervened(): void
    {
        $lasting = static fn (string $tool, array $args): ?bool => $tool === 'test' ? false : null;
        $testedReport = ['src/Plugins/Blog/Blog.php' => ['status' => 'modified', 'sha256' => hash('sha256', 'v1')]];
        $editedReport = ['src/Plugins/Blog/Blog.php' => ['status' => 'modified', 'sha256' => hash('sha256', 'v2')]];

        $this->appendTrialRun('w1', 'test', $testedReport);
        $testSeq = $this->recordTrialFullTest('w1', tests: 8);
        // Trial was edited after test ran, so promoted digest no longer matches tested digest.
        $this->appendTrialPromoted('w1', ['src/Plugins/Blog/Blog.php'], WhatAPromotionLands::digestOf($editedReport));
        $promoteSeq = $this->recordPromotionWithServedBlog('w1', ['src/Plugins/Blog/Blog.php']);

        $session = $this->store->load('s');
        self::assertNotNull($session);
        $verdict = ClosureVerdict::derive($session, $this->store->facts('s'), $this->store->stream('s'), $lasting);
        self::assertFalse($verdict['verified']);
        self::assertContains(
            "the house changed at seq {$promoteSeq} after the last full test run (seq {$testSeq}) — re-run `test` to confirm the house suite is still green",
            $verdict['reasons'],
        );
    }

    public function testFreshEmptyDiffTrialTestAfterHouseChangeClearsHoldWhileNonEmptyTrialTestDoesNot(): void
    {
        $lasting = static fn (string $tool, array $args): ?bool => $tool === 'test' ? false : null;

        $firstTestSeq = $this->recordHouseFullTest(tests: 5);
        $promoteSeq = $this->recordPromotionWithServedBlog('w1', ['src/Plugins/Blog/Blog.php']);

        // Non-empty unpromoted trial `w2` test does NOT prove the house is green.
        $this->appendTrialRun('w2', 'test', ['src/Plugins/Blog/Blog.php' => ['status' => 'modified', 'sha256' => hash('sha256', 'unpromoted')]]);
        $this->recordTrialFullTest('w2', tests: 5);

        $session = $this->store->load('s');
        self::assertNotNull($session);
        $stillStale = ClosureVerdict::derive($session, $this->store->facts('s'), $this->store->stream('s'), $lasting);
        self::assertFalse($stillStale['verified']);
        self::assertContains(
            "the house changed at seq {$promoteSeq} after the last full test run (seq {$firstTestSeq}) — re-run `test` to confirm the house suite is still green",
            $stillStale['reasons'],
        );

        // Fresh empty-diff trial `w3` (materialized after $promoteSeq) proves the current house is green.
        $this->appendTrialRun('w3', 'test', []);
        $this->recordTrialFullTest('w3', tests: 5);

        $fresh = ClosureVerdict::derive($session, $this->store->facts('s'), $this->store->stream('s'), $lasting);
        self::assertTrue($fresh['verified'], implode('; ', $fresh['reasons']));
    }

    /** @return iterable<string, array{array<string, mixed>, array<string, mixed>, bool}> */
    public static function nonQualifyingTestRuns(): iterable
    {
        yield 'scoped by filter' => [['filter' => 'BlogTest'], ['ok' => true, 'ran' => true, 'tests' => 3, 'errors' => 0, 'failures' => 0], true];
        yield 'scoped by path' => [['path' => 'tests/Plugins/Blog'], ['ok' => true, 'ran' => true, 'tests' => 3, 'errors' => 0, 'failures' => 0], true];
        yield 'scoped by plugin' => [['plugin' => 'Blog'], ['ok' => true, 'ran' => true, 'tests' => 3, 'errors' => 0, 'failures' => 0], true];
        yield 'zero tests executed' => [[], ['ok' => true, 'ran' => true, 'tests' => 0, 'errors' => 0, 'failures' => 0], true];
        yield 'ran is false' => [[], ['ok' => true, 'ran' => false, 'tests' => 3, 'errors' => 0, 'failures' => 0], true];
        yield 'has failures' => [[], ['ok' => false, 'ran' => true, 'tests' => 3, 'errors' => 0, 'failures' => 1], false];
        yield 'has errors' => [[], ['ok' => false, 'ran' => true, 'tests' => 3, 'errors' => 1, 'failures' => 0], false];
    }

    /**
     * @param array<string, mixed> $arguments
     * @param array<string, mixed> $result
     */
    #[DataProvider('nonQualifyingTestRuns')]
    public function testScopedOrNonGreenTestRunsNeverTriggerTheStaleFullTestHold(array $arguments, array $result, bool $ok): void
    {
        $lasting = static fn (string $tool, array $args): ?bool => $tool === 'test' ? false : null;
        $this->store->recordToolCall('s', 'test', $arguments, (string) json_encode($result), ok: $ok, mutating: true);
        $this->recordPromotionWithServedBlog('w1', ['src/Plugins/Blog/Blog.php']);

        $session = $this->store->load('s');
        self::assertNotNull($session);
        $verdict = ClosureVerdict::derive($session, $this->store->facts('s'), $this->store->stream('s'), $lasting);
        self::assertTrue($verdict['verified'], implode('; ', $verdict['reasons']));
    }

    private function modelCalled(): void
    {
        $this->events->append(new Event(SessionStore::PREFIX . 's', 'session.model_called', [], $this->events->nextSeq()));
    }

    private function recordHouseFullTest(int $tests): int
    {
        return $this->store->recordToolCall(
            's',
            'test',
            [],
            (string) json_encode([
                'ok' => true,
                'ran' => true,
                'tests' => $tests,
                'assertions' => $tests * 2,
                'failures' => 0,
                'errors' => 0,
                'output' => "PHPUnit 11.5\nOK ({$tests} tests)",
                'house_writes' => [],
            ]),
            ok: true,
            mutating: true,
        );
    }

    private function recordTrialFullTest(string $workspace, int $tests): int
    {
        return $this->store->recordToolCall(
            's',
            'test',
            ['workspace' => $workspace],
            (string) json_encode([
                'ok' => true,
                'ran_in_trial' => true,
                'applied' => false,
                'workspace' => $workspace,
                'output' => [
                    'ok' => true,
                    'ran' => true,
                    'tests' => $tests,
                    'assertions' => $tests * 2,
                    'failures' => 0,
                    'errors' => 0,
                    'output' => "OK ({$tests} tests)",
                ],
            ]),
            ok: true,
            mutating: true,
        );
    }

    /** @param array<string, mixed> $report */
    private function appendTrialRun(string $workspace, string $operation, array $report): void
    {
        $this->events->append(new Event(
            SessionStore::PREFIX . 's',
            SessionEvent::TrialRunRecorded->value,
            ['workspace' => $workspace, 'operation' => $operation, 'exit' => 0, 'report' => $report],
            $this->events->nextSeq(),
        ));
    }

    /** @param list<string> $paths */
    private function appendTrialPromoted(string $workspace, array $paths, string $diffDigest): void
    {
        $this->store->recordTrialPromotion('s', [
            'workspace' => $workspace,
            'paths' => $paths,
            'diff_digest' => $diffDigest,
            'by' => 'agent',
        ]);
    }

    /**
     * @param list<string>                $paths
     * @param array<string, list<string>> $merged
     */
    private function recordPromotionWithServedBlog(string $workspace, array $paths, array $merged = []): int
    {
        $payload = [
            'ok' => true,
            'promoted' => $paths,
            'evidence' => [
                'predicate' => 'promoted',
                'subject' => $workspace,
                'environment' => ['kind' => 'house'],
                'from' => ['kind' => 'trial', 'workspace' => $workspace],
                'paths' => $paths,
            ],
            'observed' => [[
                'predicate' => 'served',
                'subject' => '/blog',
                'status' => 200,
                'environment' => ['kind' => 'house'],
                'sha256' => hash('sha256', '<h1>Blog posts</h1>'),
            ]],
        ];
        if ($merged !== []) {
            $payload['merged'] = $merged;
        }

        return $this->store->recordToolCall(
            's',
            'sandbox_promote',
            ['workspace' => $workspace],
            (string) json_encode($payload),
            ok: true,
            mutating: true,
        );
    }
}
