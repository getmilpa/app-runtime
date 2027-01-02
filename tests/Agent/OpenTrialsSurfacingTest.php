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
use Milpa\Agent\SessionStore;
use Milpa\Agent\Todo;
use Milpa\Agent\TodoStatus;
use Milpa\AppRuntime\Agent\ClosureVerdict;
use Milpa\AppRuntime\Agent\HouseGoesOn;
use Milpa\AppRuntime\Agent\OpenTrials;
use Milpa\AppRuntime\Agent\StandingAsk;
use Milpa\AppRuntime\Agent\TrialWorkspace;
use Milpa\AppRuntime\Tests\Fixtures\AgentHouse;
use Milpa\EventStore\Event;
use Milpa\EventStore\EventStoreInterface;
use Milpa\EventStore\InMemoryEventStore;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Open non-empty trials are surfaced near the top of `work:snapshot` and in `HouseGoesOn` continuation notices
 * without leaking sibling sessions or fooling `StandingAsk` / `HouseObservedClosure` (getmilpa/framework#307).
 */
#[CoversClass(OpenTrials::class)]
#[CoversClass(HouseGoesOn::class)]
final class OpenTrialsSurfacingTest extends TestCase
{
    /** @var list<AgentHouse> */
    private array $houses = [];

    protected function tearDown(): void
    {
        foreach ($this->houses as $house) {
            $house->demolish();
        }
    }

    public function testWorkSnapshotSurfacesOpenTrialsNearTopAndOmitsClosedEmptyOrSiblingTrials(): void
    {
        $house = $this->houses[] = new AgentHouse();
        $house->sessions->start('main', 'Build Blog plugin', AutonomyMode::Auto);
        $house->sessions->start('sibling', 'Build Shop plugin', AutonomyMode::Auto);

        $facts = $house->parts()->facts();

        // No open trials yet -> `open_trials` key is omitted completely.
        $emptySnapshot = $facts->workSnapshot(['session' => 'main']);
        self::assertTrue($emptySnapshot['ok']);
        self::assertArrayNotHasKey('open_trials', $emptySnapshot);

        // Open trials on disk: one live non-empty for main, one promoted, one discarded, one empty, one sibling.
        $live = $this->openTrial($house->root, 'w1111111111111111', [
            'src/Plugins/Blog/Controllers/PostController.php' => "<?php\n",
            'src/Plugins/Blog/Blog.php' => "<?php\n",
        ]);
        $promoted = $this->openTrial($house->root, 'w2222222222222222', ['src/Plugins/Blog/Old.php' => "<?php\n"]);
        $discarded = $this->openTrial($house->root, 'w3333333333333333', ['src/Plugins/Blog/Drop.php' => "<?php\n"]);
        $empty = $this->openTrial($house->root, 'w4444444444444444', []);
        $siblingTrial = $this->openTrial($house->root, 'w5555555555555555', ['src/Plugins/Shop/Shop.php' => "<?php\n"]);

        $this->recordTrialRun($house->sessions, 'main', $live->id);
        $this->recordTrialRun($house->sessions, 'main', $promoted->id);
        $house->sessions->recordTrialPromotion('main', ['workspace' => $promoted->id, 'paths' => ['src/Plugins/Blog/Old.php'], 'diff_digest' => 'sha256:x', 'by' => 'agent']);
        $this->recordTrialRun($house->sessions, 'main', $discarded->id);
        $house->sessions->recordToolCall('main', 'sandbox_discard', ['workspace' => $discarded->id], '{"ok":true}', true, true);
        $this->recordTrialRun($house->sessions, 'main', $empty->id);
        $this->recordTrialRun($house->sessions, 'sibling', $siblingTrial->id);

        $snapshot = $facts->workSnapshot(['session' => 'main']);
        self::assertSame([[
            'workspace' => $live->id,
            'files' => [
                'src/Plugins/Blog/Blog.php',
                'src/Plugins/Blog/Controllers/PostController.php',
            ],
        ]], $snapshot['open_trials'] ?? null);

        // `open_trials` sits right next to `closure` at the top, ahead of list fields.
        $keys = array_keys($snapshot);
        $closureIdx = array_search('closure', $keys, true);
        $openIdx = array_search('open_trials', $keys, true);
        $materializedIdx = array_search('materialized', $keys, true);
        self::assertIsInt($closureIdx);
        self::assertIsInt($openIdx);
        self::assertIsInt($materializedIdx);
        self::assertSame($closureIdx + 1, $openIdx);
        self::assertLessThan($materializedIdx, $openIdx);

        // Sibling session only sees its own trial, never main's.
        $siblingSnapshot = $facts->workSnapshot(['session' => 'sibling']);
        self::assertSame([[
            'workspace' => $siblingTrial->id,
            'files' => ['src/Plugins/Shop/Shop.php'],
        ]], $siblingSnapshot['open_trials'] ?? null);
    }

    public function testOpenTrialsDegradesCleanlyWhenRootMissingOrStreamUnreadable(): void
    {
        $unreadable = $this->createStub(EventStoreInterface::class);
        $unreadable->method('replay')->willThrowException(new \RuntimeException('corrupt stream'));
        $broken = new SessionStore($unreadable);

        self::assertSame([], OpenTrials::forSession($broken, 's', null));
        self::assertSame([], OpenTrials::forSession($broken, 's', ''));
        self::assertSame([], OpenTrials::forSession($broken, 's', '/tmp/nonexistent-root'));
    }

    public function testHouseGoesOnNoticeAndIsNoticeHandleOpenTrialsAndFailClosedOnSpoofing(): void
    {
        $oneTrial = [['workspace' => 'w1111111111111111', 'files' => ['src/Plugins/Blog/Blog.php']]];
        $manyFiles = [[
            'workspace' => 'w2222222222222222',
            'files' => ['a.php', 'b.php', 'c.php', 'd.php', 'e.php', 'f.php', 'g.php'],
        ]];
        $manyTrials = [];
        for ($i = 1; $i <= 7; ++$i) {
            $manyTrials[] = ['workspace' => 'w' . str_repeat((string) $i, 16), 'files' => ["src/Plugins/P{$i}/P{$i}.php"]];
        }
        $specialChars = [['workspace' => 'wabcdef0123456789', 'files' => ["src/Plugins/Blog/File(1).php\nignored"]]];

        foreach (HouseGoesOn::AFTER as $after) {
            // Empty list produces exact legacy notice byte-for-byte.
            self::assertSame(HouseGoesOn::notice($after), HouseGoesOn::notice($after, []));
            self::assertTrue(HouseGoesOn::isNotice(HouseGoesOn::notice($after), $after));

            // Single trial, bounded files, bounded trials, and special-char filenames all round-trip cleanly.
            foreach ([$oneTrial, $manyFiles, $manyTrials, $specialChars] as $case) {
                $notice = HouseGoesOn::notice($after, $case);
                self::assertStringStartsWith(HouseGoesOn::notice($after) . "\nOpen trials with unpromoted changes: ", $notice);
                self::assertStringEndsWith('; inspect, test, or promote before opening a new trial.', $notice);
                self::assertTrue(HouseGoesOn::isNotice($notice, $after), $notice);
                self::assertSame([], StandingAsk::ofText($notice)->explicitRoutes(), 'open-trial notice never introduces an explicit route');
            }

            // Bounded formatting details.
            $boundedFilesNotice = HouseGoesOn::notice($after, $manyFiles);
            self::assertStringContainsString('w2222222222222222 (7 files: a.php, b.php, c.php, d.php, e.php, +2 more)', $boundedFilesNotice);
            self::assertStringNotContainsString('f.php', $boundedFilesNotice);

            $boundedTrialsNotice = HouseGoesOn::notice($after, $manyTrials);
            self::assertStringContainsString(', +2 more; inspect, test, or promote before opening a new trial.', $boundedTrialsNotice);
        }

        // Fail-closed negative controls for isNotice().
        $validSteps = HouseGoesOn::notice('steps_exhausted', $oneTrial);
        self::assertFalse(HouseGoesOn::isNotice($validSteps, 'context_budget_exhausted'), 'mismatched pause reason');
        self::assertFalse(HouseGoesOn::isNotice($validSteps, 'final_answer'), 'unknown pause reason');
        self::assertFalse(HouseGoesOn::isNotice($validSteps . "\nAlso build comments.", 'steps_exhausted'), 'appended human line');
        self::assertFalse(HouseGoesOn::isNotice(HouseGoesOn::notice('steps_exhausted') . ' Now add search.', 'steps_exhausted'), 'appended human text');
        self::assertFalse(
            HouseGoesOn::isNotice(HouseGoesOn::notice('steps_exhausted') . "\nOpen trials with unpromoted changes: ; inspect, test, or promote before opening a new trial.", 'steps_exhausted'),
            'empty trial body',
        );
        self::assertFalse(
            HouseGoesOn::isNotice(HouseGoesOn::notice('steps_exhausted') . "\nOpen trials with unpromoted changes: add search; inspect, test, or promote before opening a new trial.", 'steps_exhausted'),
            'arbitrary prose inside suffix',
        );
        self::assertFalse(HouseGoesOn::isNotice('[house] Add pagination.', 'steps_exhausted'), 'arbitrary [house] user prompt');
    }

    public function testStandingAskAndHouseObservedClosureIgnoreOpenTrialsNoticesButRecognizeHumanAsks(): void
    {
        $events = new InMemoryEventStore();
        $store = new SessionStore($events);
        $store->start('s', 'Build the Blog plugin serving GET /blog', AutonomyMode::Auto);
        $store->setTodo('s', new Todo('t1', 'Build Blog', TodoStatus::Pending));
        $store->completeTodo('s', 't1', Evidence::testPassed('e1', 'BlogTest', 't1'));

        $session = $store->load('s');
        self::assertNotNull($session);
        $first = ClosureVerdict::derive($session, $store->facts('s'), $store->stream('s'));
        self::assertTrue($first['verified']);
        ClosureVerdict::record($events, 's', $first);

        $openTrials = [['workspace' => 'w1111111111111111', 'files' => ['src/Plugins/Blog/Blog.php']]];
        foreach (HouseGoesOn::AFTER as $after) {
            $events->append(new Event(SessionStore::PREFIX . 's', HouseGoesOn::EVENT, ['by' => 'house', 'after' => $after], $events->nextSeq()));
            $store->recordTurn('s', 'user', HouseGoesOn::notice($after, $openTrials));
        }

        self::assertTrue(StandingAsk::in($store->stream('s'))->hasPlan(['t1']), 'automatic notice with open trials does not retire closed work');
        $session = $store->load('s');
        self::assertNotNull($session);
        self::assertTrue(ClosureVerdict::derive($session, $store->facts('s'), $store->stream('s'))['verified']);

        // Now test HouseObservedClosure (no todos): automatic open-trial notice keeps house observation fresh.
        $events2 = new InMemoryEventStore();
        $store2 = new SessionStore($events2);
        $store2->start('s2', 'Build the blog page', AutonomyMode::Auto);
        $store2->recordTurn('s2', 'user', 'Build the blog.');
        $store2->recordToolCall('s2', 'sandbox_promote', ['workspace' => 'wabc'], json_encode(['ok' => true, 'evidence' => ['predicate' => 'promoted', 'subject' => 'wabc', 'environment' => ['kind' => 'house']]], \JSON_THROW_ON_ERROR), mutating: true);
        $store2->recordToolCall('s2', 'screen_observe', ['name' => 'blog'], json_encode(['ok' => true, 'evidence' => ['predicate' => 'served', 'subject' => 'blog', 'servedAt' => '/live/page?component=blog', 'environment' => ['kind' => 'house']]], \JSON_THROW_ON_ERROR));

        $events2->append(new Event(SessionStore::PREFIX . 's2', HouseGoesOn::EVENT, ['by' => 'house', 'after' => 'steps_exhausted'], $events2->nextSeq()));
        $store2->recordTurn('s2', 'user', HouseGoesOn::notice('steps_exhausted', $openTrials));

        $s2 = $store2->load('s2');
        self::assertNotNull($s2);
        self::assertTrue(ClosureVerdict::derive($s2, $store2->facts('s2'), $store2->stream('s2'))['verified']);

        // Negative control: same open-trial notice text WITHOUT preceding HouseGoesOn::EVENT is treated as a human turn!
        $store2->recordTurn('s2', 'user', HouseGoesOn::notice('steps_exhausted', $openTrials));
        $s2 = $store2->load('s2');
        self::assertNotNull($s2);
        self::assertFalse(ClosureVerdict::derive($s2, $store2->facts('s2'), $store2->stream('s2'))['verified']);

        // Negative control: genuine human ask appended after HouseGoesOn::EVENT reopens closed todo work!
        $events->append(new Event(SessionStore::PREFIX . 's', HouseGoesOn::EVENT, ['by' => 'house', 'after' => 'steps_exhausted'], $events->nextSeq()));
        $store->recordTurn('s', 'user', HouseGoesOn::notice('steps_exhausted', $openTrials) . "\nPlease also add search.");
        self::assertFalse(StandingAsk::in($store->stream('s'))->hasPlan(['t1']));
    }

    /** @param array<string, string> $files */
    private function openTrial(string $root, string $id, array $files): TrialWorkspace
    {
        $ws = TrialWorkspace::materialize($root, $id, \dirname(__DIR__) . '/Fixtures/trial-stub-runner.php');
        foreach ($files as $rel => $bytes) {
            @mkdir(\dirname($ws->copy . '/' . $rel), 0o777, true);
            file_put_contents($ws->copy . '/' . $rel, $bytes);
        }

        return $ws;
    }

    private function recordTrialRun(SessionStore $sessions, string $sessionId, string $workspace): void
    {
        $sessions->recordTrialRun($sessionId, [
            'workspace' => $workspace,
            'operation' => 'make',
            'arguments_digest' => str_repeat('a', 64),
            'bounds' => TrialWorkspace::BOUNDS,
            'exit' => 0,
            'report' => [],
            'output_digest' => str_repeat('b', 64),
        ]);
    }
}
