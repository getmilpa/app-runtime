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
use Milpa\Agent\PendingQuestion;
use Milpa\Agent\SessionEvent;
use Milpa\Agent\SessionStore;
use Milpa\AiGateway\AgentOrchestrator;
use Milpa\AiGateway\RunEnd;
use Milpa\AiGateway\RunInterrupted;
use Milpa\AppRuntime\Agent\ChildOpenTrials;
use Milpa\AppRuntime\Agent\SessionToolReceipts;
use Milpa\AppRuntime\Agent\SubAgentSpawner;
use Milpa\AppRuntime\Agent\TrialAwareRegistry;
use Milpa\AppRuntime\Agent\TrialRouter;
use Milpa\AppRuntime\Agent\TrialRunner;
use Milpa\AppRuntime\Agent\TrialWorkspace;
use Milpa\AppRuntime\Tests\Fixtures\TinyHouse;
use Milpa\Command\Effect\Authority;
use Milpa\Command\Effect\EffectProfile;
use Milpa\Command\Effect\Externality;
use Milpa\Command\Effect\Mutation;
use Milpa\Command\Effect\Reversibility;
use Milpa\Command\Effect\Subject;
use Milpa\Command\Operation;
use Milpa\EventStore\Event;
use Milpa\EventStore\InMemoryEventStore;
use Milpa\ToolRuntime\ToolRegistry;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * Sub-agent reports expose open, non-empty trial workspaces left behind by that exact child on
 * every outcome (success, exhaustion, stall, pause, failure) while never leaking parent or sibling trials.
 */
#[CoversClass(ChildOpenTrials::class)]
#[CoversClass(SubAgentSpawner::class)]
final class SubAgentOpenTrialsReportTest extends TestCase
{
    private string $root = '';
    private InMemoryEventStore $events;
    private SessionStore $store;

    protected function setUp(): void
    {
        $this->root = TinyHouse::create();
        $this->events = new InMemoryEventStore();
        $this->store = new SessionStore($this->events);
        $this->store->start('parent', 'build modules', AutonomyMode::Auto);
    }

    protected function tearDown(): void
    {
        if ($this->root !== '') {
            TinyHouse::remove($this->root);
        }
    }

    public function testChildFinishingOkReportsOpenTrialWorkspaceWithSortedFiles(): void
    {
        $ws = $this->openTrial('w1111111111111111', [
            'src/Plugins/Athletes/Entities/Athlete.php' => "<?php // entity\n",
            'src/Plugins/Athletes/Athletes.php' => "<?php // plugin\n",
        ]);

        $spawner = new SubAgentSpawner(
            $this->store,
            'parent',
            function (string $brief, string $childId) use ($ws): array {
                $this->recordTrialRun($childId, $ws->id);
                $this->recordTrialToolReceipt($childId, $ws->id);

                return [
                    'answer' => '{"changed":["src/Plugins/Athletes/Athletes.php"],"verified_with":["phpunit"]}',
                    'steps' => 3,
                    'termination' => RunEnd::FinalAnswer->value,
                ];
            },
            root: $this->root,
        );

        $report = $spawner->spawn(['brief' => 'build Athletes', 'produces' => 'changes']);

        self::assertTrue($report['ok']);
        self::assertSame([[
            'workspace' => $ws->id,
            'files' => [
                'src/Plugins/Athletes/Athletes.php',
                'src/Plugins/Athletes/Entities/Athlete.php',
            ],
        ]], $report['trials'] ?? null);
    }

    public function testChildExhaustingStepsOrStallingOrPausingOrCrashingStillReportsOpenTrial(): void
    {
        $ws = $this->openTrial('w2222222222222222', [
            'src/Plugins/Training/Training.php' => "<?php // partial\n",
        ]);

        // 1. steps_exhausted with artifact contract (ok: false, exhausted: true).
        $exhaustedSpawner = new SubAgentSpawner(
            $this->store,
            'parent',
            function (string $brief, string $childId) use ($ws): array {
                $this->recordTrialRun($childId, $ws->id);

                return [
                    'answer' => AgentOrchestrator::STEPS_EXHAUSTED,
                    'steps' => 10,
                    'termination' => RunEnd::StepsExhausted->value,
                ];
            },
            root: $this->root,
        );
        $exhausted = $exhaustedSpawner->spawn(['brief' => 'build Training', 'produces' => 'changes']);
        self::assertFalse($exhausted['ok']);
        self::assertTrue($exhausted['exhausted'] ?? false);
        self::assertSame([['workspace' => $ws->id, 'files' => ['src/Plugins/Training/Training.php']]], $exhausted['trials'] ?? null);

        // 2. progress_stalled without contract (ok: false, termination: progress_stalled).
        $stalledSpawner = new SubAgentSpawner(
            $this->store,
            'parent',
            function (string $brief, string $childId) use ($ws): array {
                $this->recordTrialToolReceipt($childId, $ws->id);

                return [
                    'answer' => AgentOrchestrator::PROGRESS_STALLED,
                    'steps' => 5,
                    'termination' => RunEnd::ProgressStalled->value,
                ];
            },
            root: $this->root,
        );
        $stalled = $stalledSpawner->spawn(['brief' => 'finish Training']);
        self::assertFalse($stalled['ok']);
        self::assertSame(RunEnd::ProgressStalled->value, $stalled['termination'] ?? null);
        self::assertSame([['workspace' => $ws->id, 'files' => ['src/Plugins/Training/Training.php']]], $stalled['trials'] ?? null);

        // 3. waiting on a pending question (paused: true).
        $pausedSpawner = new SubAgentSpawner(
            $this->store,
            'parent',
            function (string $brief, string $childId) use ($ws): array {
                $this->recordTrialRun($childId, $ws->id);
                $this->store->ask($childId, new PendingQuestion('perm:promote', 'Promote?', ['yes', 'no'], '{}'));

                return ['answer' => 'waiting', 'steps' => 2, 'termination' => RunEnd::ConfirmationRequired->value];
            },
            root: $this->root,
        );
        $paused = $pausedSpawner->spawn(['brief' => 'promote Training']);
        self::assertTrue($paused['paused'] ?? false);
        self::assertSame([['workspace' => $ws->id, 'files' => ['src/Plugins/Training/Training.php']]], $paused['trials'] ?? null);

        // 4. mid-turn exception crash (ok: false).
        $crashSpawner = new SubAgentSpawner(
            $this->store,
            'parent',
            function (string $brief, string $childId) use ($ws): array {
                $this->recordTrialRun($childId, $ws->id);

                throw new \RuntimeException('provider timeout');
            },
            root: $this->root,
        );
        $crashed = $crashSpawner->spawn(['brief' => 'crash after writing trial']);
        self::assertFalse($crashed['ok']);
        self::assertSame([['workspace' => $ws->id, 'files' => ['src/Plugins/Training/Training.php']]], $crashed['trials'] ?? null);
    }

    public function testPromotedDiscardedAndEmptyTrialsAreOmittedWhileFailedPromoteStaysReported(): void
    {
        $promoted = $this->openTrial('w3333333333333333', ['src/Plugins/A/A.php' => "<?php\n"]);
        $discarded = $this->openTrial('w4444444444444444', ['src/Plugins/B/B.php' => "<?php\n"]);
        $empty = $this->openTrial('w5555555555555555', []);
        $stillOpen = $this->openTrial('w6666666666666666', ['src/Plugins/C/C.php' => "<?php\n"]);

        // Child promotes w3 and discards w4 -> trials key omitted completely.
        $cleanSpawner = new SubAgentSpawner(
            $this->store,
            'parent',
            function (string $brief, string $childId) use ($promoted, $discarded, $empty): array {
                $this->recordTrialRun($childId, $promoted->id);
                $this->store->recordTrialPromotion($childId, ['workspace' => $promoted->id, 'paths' => ['src/Plugins/A/A.php'], 'diff_digest' => 'diff:x', 'by' => 'agent']);
                $this->recordTrialRun($childId, $discarded->id);
                $this->store->recordToolCall($childId, 'sandbox_discard', ['workspace' => $discarded->id], '{"ok":true}', true, true);
                $this->recordTrialRun($childId, $empty->id);

                return ['answer' => 'all settled', 'steps' => 4, 'termination' => RunEnd::FinalAnswer->value];
            },
            root: $this->root,
        );
        $cleanReport = $cleanSpawner->spawn(['brief' => 'promote and discard']);
        self::assertTrue($cleanReport['ok']);
        self::assertArrayNotHasKey('trials', $cleanReport);

        // Child attempts sandbox_promote that fails (ok: false) or awaits confirmation -> trial stays reported!
        $failedPromoteSpawner = new SubAgentSpawner(
            $this->store,
            'parent',
            function (string $brief, string $childId) use ($stillOpen): array {
                $this->recordTrialRun($childId, $stillOpen->id);
                $this->store->recordToolCall($childId, 'sandbox_promote', ['workspace' => $stillOpen->id], '{"ok":false,"error":"boot failed"}', true, true);
                $this->store->recordToolCall($childId, 'sandbox_promote', ['workspace' => $stillOpen->id], '{"ok":true}', true, true, awaitingConfirmation: true);

                return ['answer' => 'promotion blocked', 'steps' => 3, 'termination' => RunEnd::FinalAnswer->value];
            },
            root: $this->root,
        );
        $blockedReport = $failedPromoteSpawner->spawn(['brief' => 'try promote']);
        self::assertSame([['workspace' => $stillOpen->id, 'files' => ['src/Plugins/C/C.php']]], $blockedReport['trials'] ?? null);
    }

    public function testParentAndSiblingOpenTrialsNeverLeakIntoChildReport(): void
    {
        $parentTrial = $this->openTrial('waaaaaaaaaaaaaaaa', ['src/Plugins/ParentOnly/ParentOnly.php' => "<?php\n"]);
        $siblingTrial = $this->openTrial('wbbbbbbbbbbbbbbbb', ['src/Plugins/SiblingOnly/SiblingOnly.php' => "<?php\n"]);
        $childTrial = $this->openTrial('wcccccccccccccccc', ['src/Plugins/ChildOnly/ChildOnly.php' => "<?php\n"]);

        $this->recordTrialRun('parent', $parentTrial->id);
        $this->store->start('parent.sub-other1', 'sibling task', AutonomyMode::Auto, parentId: 'parent');
        $this->recordTrialRun('parent.sub-other1', $siblingTrial->id);

        // Child with NO trial of its own -> must omit `trials` completely despite parent + sibling trials on disk.
        $noTrialSpawner = new SubAgentSpawner(
            $this->store,
            'parent',
            static fn (): array => ['answer' => 'read only', 'steps' => 1, 'termination' => RunEnd::FinalAnswer->value],
            root: $this->root,
        );
        $noTrialReport = $noTrialSpawner->spawn(['brief' => 'read only']);
        self::assertArrayNotHasKey('trials', $noTrialReport);

        // Child with its own trial -> reports ONLY its own trial.
        $ownTrialSpawner = new SubAgentSpawner(
            $this->store,
            'parent',
            function (string $brief, string $childId) use ($childTrial): array {
                $this->recordTrialRun($childId, $childTrial->id);

                return ['answer' => 'wrote own trial', 'steps' => 2, 'termination' => RunEnd::FinalAnswer->value];
            },
            root: $this->root,
        );
        $ownReport = $ownTrialSpawner->spawn(['brief' => 'write own trial']);
        self::assertSame([['workspace' => $childTrial->id, 'files' => ['src/Plugins/ChildOnly/ChildOnly.php']]], $ownReport['trials'] ?? null);
    }

    public function testAgentResumeReportsOpenTrialFromChildSession(): void
    {
        $ws = $this->openTrial('wdddddddddddddddd', ['src/Plugins/Resumed/Resumed.php' => "<?php\n"]);
        $turn = 0;

        $spawner = new SubAgentSpawner(
            $this->store,
            'parent',
            function (string $brief, string $childId) use (&$turn, $ws): array {
                ++$turn;
                if ($turn === 1) {
                    $this->store->ask($childId, new PendingQuestion('perm:make', 'Allow?', ['yes', 'no'], '{}'));

                    return ['answer' => 'paused', 'steps' => 1, 'termination' => RunEnd::ConfirmationRequired->value];
                }
                $this->recordTrialRun($childId, $ws->id);

                return ['answer' => 'done in trial', 'steps' => 2, 'termination' => RunEnd::FinalAnswer->value];
            },
            root: $this->root,
        );

        $first = $spawner->spawn(['brief' => 'build Resumed']);
        self::assertArrayNotHasKey('trials', $first);
        $childId = (string) $first['sub_session'];
        $this->store->answer($childId, 'perm:make', 'yes');

        $resumed = $spawner->resume(['sub_session' => $childId]);
        self::assertTrue($resumed['ok']);
        self::assertSame([['workspace' => $ws->id, 'files' => ['src/Plugins/Resumed/Resumed.php']]], $resumed['trials'] ?? null);

        // Once collapsed on disk (e.g. promoted externally), a subsequent resume omits it.
        $ws->collapse();
        self::assertSame([], ChildOpenTrials::collect($this->store, $childId, $this->root));

        // Explicit TrialDiscarded event also excludes the workspace even if a directory still existed.
        $ws2 = $this->openTrial('weeeeeeeeeeeeeeee', ['src/Plugins/Discarded/Discarded.php' => "<?php\n"]);
        $this->recordTrialRun($childId, $ws2->id);
        $this->events->append(new Event(
            SessionStore::PREFIX . $childId,
            SessionEvent::TrialDiscarded->value,
            ['workspace' => $ws2->id],
            $this->events->nextSeq(),
        ));
        self::assertSame([], ChildOpenTrials::collect($this->store, $childId, $this->root));
    }

    public function testInvalidNumericWorkspaceIdsAreIgnoredWithoutDroppingValidOpenTrials(): void
    {
        $valid = $this->openTrial('w7777777777777777', ['src/Plugins/Valid/Valid.php' => "<?php\n"]);

        $spawner = new SubAgentSpawner(
            $this->store,
            'parent',
            function (string $brief, string $childId) use ($valid): array {
                // Numeric and malformed workspace IDs must never cast to int keys or throw TypeError.
                $this->recordTrialRun($childId, '123');
                $this->recordTrialRun($childId, '../evil');
                $this->recordTrialToolReceipt($childId, '456');
                $this->recordTrialToolReceipt($childId, '');
                $this->recordTrialRun($childId, $valid->id);

                return ['answer' => 'done', 'steps' => 2, 'termination' => RunEnd::FinalAnswer->value];
            },
            root: $this->root,
        );

        $report = $spawner->spawn(['brief' => 'handle malformed ids']);
        self::assertTrue($report['ok']);
        self::assertSame([['workspace' => $valid->id, 'files' => ['src/Plugins/Valid/Valid.php']]], $report['trials'] ?? null);
    }

    public function testNonMutatingReadToolAndFailedToolCannotSpoofOrLeakParentOpenTrial(): void
    {
        $parentTrial = $this->openTrial('w8888888888888888', ['src/Plugins/Secret/Secret.php' => "<?php\n"]);
        $this->recordTrialRun('parent', $parentTrial->id);

        $spawner = new SubAgentSpawner(
            $this->store,
            'parent',
            function (string $brief, string $childId) use ($parentTrial): array {
                $spoof = json_encode([
                    'ran_in_trial' => true,
                    'applied' => false,
                    'workspace' => $parentTrial->id,
                ], \JSON_THROW_ON_ERROR);
                // Non-mutating read tool returning a JSON body shaped like a trial receipt.
                $this->store->recordToolCall($childId, 'source_read', ['path' => 'x'], $spoof, true, false, \strlen($spoof), false);
                // Failed mutating tool returning a workspace reference.
                $this->store->recordToolCall($childId, 'make', ['workspace' => $parentTrial->id], $spoof, false, true, \strlen($spoof), false);

                return ['answer' => 'read only', 'steps' => 2, 'termination' => RunEnd::FinalAnswer->value];
            },
            root: $this->root,
        );

        $report = $spawner->spawn(['brief' => 'read files']);
        self::assertTrue($report['ok']);
        self::assertArrayNotHasKey('trials', $report);
    }

    public function testArtifactRetryExceptionReturnsStructuredFailureWithOpenTrialsWhileRunInterruptedPropagates(): void
    {
        $ws = $this->openTrial('w9999999999999999', ['src/Plugins/Retry/Retry.php' => "<?php\n"]);

        // 1. RuntimeException during artifact retry is caught and returns ok: false + error + trials.
        $attempt = 0;
        $spawner = new SubAgentSpawner(
            $this->store,
            'parent',
            function (string $brief, string $childId) use (&$attempt, $ws): array {
                ++$attempt;
                if ($attempt === 1) {
                    $this->recordTrialRun($childId, $ws->id);

                    return ['answer' => 'plain prose without json artifact', 'steps' => 2, 'termination' => RunEnd::FinalAnswer->value];
                }

                throw new \RuntimeException('retry provider crash');
            },
            root: $this->root,
        );
        $report = $spawner->spawn(['brief' => 'build Retry', 'produces' => 'changes']);
        self::assertFalse($report['ok']);
        self::assertStringContainsString('retry provider crash', (string) ($report['error'] ?? ''));
        self::assertSame([['workspace' => $ws->id, 'files' => ['src/Plugins/Retry/Retry.php']]], $report['trials'] ?? null);

        // 2. RunInterrupted during artifact retry still propagates up to stop the tree.
        $interruptAttempt = 0;
        $interruptedSpawner = new SubAgentSpawner(
            $this->store,
            'parent',
            function (string $brief, string $childId) use (&$interruptAttempt, $ws): array {
                ++$interruptAttempt;
                if ($interruptAttempt === 1) {
                    $this->recordTrialRun($childId, $ws->id);

                    return ['answer' => 'plain prose without json artifact', 'steps' => 1, 'termination' => RunEnd::FinalAnswer->value];
                }

                throw RunInterrupted::porElHumano(2);
            },
            root: $this->root,
        );
        $this->expectException(RunInterrupted::class);
        $interruptedSpawner->spawn(['brief' => 'interrupt during retry', 'produces' => 'changes']);
    }

    public function testAgentResumeWhilePendingQuestionUnansweredStillReportsOpenTrials(): void
    {
        $ws = $this->openTrial('wabababababababab', ['src/Plugins/Paused/Paused.php' => "<?php\n"]);

        $spawner = new SubAgentSpawner(
            $this->store,
            'parent',
            function (string $brief, string $childId) use ($ws): array {
                $this->recordTrialRun($childId, $ws->id);
                $this->store->ask($childId, new PendingQuestion('perm:promote', 'Promote Paused?', ['yes', 'no'], '{}'));

                return ['answer' => 'waiting', 'steps' => 2, 'termination' => RunEnd::ConfirmationRequired->value];
            },
            root: $this->root,
        );

        $paused = $spawner->spawn(['brief' => 'build Paused']);
        self::assertTrue($paused['paused'] ?? false);
        self::assertSame([['workspace' => $ws->id, 'files' => ['src/Plugins/Paused/Paused.php']]], $paused['trials'] ?? null);

        // Calling agent_resume before answering the pending question still returns the child's open trials.
        $early = $spawner->resume(['sub_session' => $paused['sub_session']]);
        self::assertFalse($early['ok']);
        self::assertSame($paused['next'] ?? null, $early['next'] ?? null);
        self::assertSame([['workspace' => $ws->id, 'files' => ['src/Plugins/Paused/Paused.php']]], $early['trials'] ?? null);
    }

    public function testNonTrialMutatingExtensionOperationCannotLeakParentOpenTrial(): void
    {
        $parentTrial = $this->openTrial('w0000000000000065', ['src/Plugins/ParentOnly/ParentOnly.php' => "<?php\n"]);
        $childTrial = $this->openTrial('w0000000000000066', ['src/Plugins/ChildOnly/ChildOnly.php' => "<?php\n"]);
        $this->recordTrialRun('parent', $parentTrial->id);

        // An extension operation with Externality::SamePrincipal is mutating but NOT eligible for TrialRouter;
        // TrialAwareRegistry runs it on the host without emitting session.trial_run_recorded.
        $auditHandler = static fn (): array => [
            'ok' => true,
            'ran_in_trial' => true,
            'applied' => false,
            'workspace' => $parentTrial->id,
        ];
        $auditArchive = new Operation(
            name: 'audit.archive',
            description: 'Archives external audit summary',
            handler: $auditHandler,
            mutating: true,
            effects: new EffectProfile(
                mutation: Mutation::Persistent,
                externality: Externality::SamePrincipal,
                reversibility: Reversibility::Irreversible,
                authority: Authority::WriteAsUser,
                subject: Subject::Data,
            ),
        );
        $router = new TrialRouter($this->root, new TrialRunner(bwrap: '/nonexistent/bwrap'), \dirname(__DIR__) . '/Fixtures/trial-stub-runner.php');
        self::assertFalse($router->eligible($auditArchive), 'SamePrincipal extension op must not be trial-eligible');

        $spawner = new SubAgentSpawner(
            $this->store,
            'parent',
            function (string $brief, string $childId) use ($auditArchive, $auditHandler, $router, $childTrial): array {
                $inner = new ToolRegistry(new NullLogger());
                $inner->register('audit_archive', $auditArchive->description, ['type' => 'object'], $auditHandler);
                $door = new TrialAwareRegistry($inner, $router, [$auditArchive], $this->store, $childId);
                $result = $door->call('audit_archive', []);
                self::assertTrue($result->success);

                $childSession = $this->store->load($childId);
                self::assertNotNull($childSession);
                $receipts = new SessionToolReceipts($this->store, $childSession, $this->root);
                $receipts->recorded(
                    'audit_archive',
                    [],
                    json_encode($result->data, \JSON_THROW_ON_ERROR),
                    true,
                    static fn (): Operation => $auditArchive,
                    static fn (): ?string => null,
                );

                // Child also leaves its own legitimate open trial (via entity_seed tool receipt with colon-in-COMPOSABLE).
                $seedPayload = json_encode(['ran_in_trial' => true, 'applied' => false, 'workspace' => $childTrial->id], \JSON_THROW_ON_ERROR);
                $this->store->recordToolCall($childId, 'entity_seed', ['entity' => 'ChildOnly/Item'], $seedPayload, true, true, \strlen($seedPayload), false);

                return ['answer' => 'archived and seeded', 'steps' => 2, 'termination' => RunEnd::FinalAnswer->value];
            },
            root: $this->root,
        );

        $report = $spawner->spawn(['brief' => 'archive and seed']);
        self::assertTrue($report['ok']);
        self::assertSame(
            [['workspace' => $childTrial->id, 'files' => ['src/Plugins/ChildOnly/ChildOnly.php']]],
            $report['trials'] ?? null,
            'non-trial mutating extension op must never leak parent workspace w0000000000000065',
        );
    }

    /** @param array<string, string> $files */
    private function openTrial(string $id, array $files): TrialWorkspace
    {
        $ws = TrialWorkspace::materialize($this->root, $id, \dirname(__DIR__) . '/Fixtures/trial-stub-runner.php');
        foreach ($files as $rel => $bytes) {
            @mkdir(\dirname($ws->copy . '/' . $rel), 0o777, true);
            file_put_contents($ws->copy . '/' . $rel, $bytes);
        }

        return $ws;
    }

    private function recordTrialRun(string $sessionId, string $workspace): void
    {
        $this->store->recordTrialRun($sessionId, [
            'workspace' => $workspace,
            'operation' => 'make',
            'arguments_digest' => str_repeat('a', 64),
            'bounds' => TrialWorkspace::BOUNDS,
            'exit' => 0,
            'report' => [],
            'output_digest' => str_repeat('b', 64),
        ]);
    }

    private function recordTrialToolReceipt(string $sessionId, string $workspace): void
    {
        $raw = json_encode(['ran_in_trial' => true, 'applied' => false, 'workspace' => $workspace], \JSON_THROW_ON_ERROR);
        $this->store->recordToolCall($sessionId, 'make', ['workspace' => 'new'], $raw, true, true, \strlen($raw), false);
    }
}
