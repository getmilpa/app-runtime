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
use Milpa\Agent\EffectObservation;
use Milpa\Agent\PendingQuestion;
use Milpa\Agent\ProgressReceipt;
use Milpa\Agent\SessionEvent;
use Milpa\Agent\SessionStore;
use Milpa\AiGateway\AgentOrchestrator;
use Milpa\AiGateway\RunEnd;
use Milpa\AppRuntime\Agent\ConsentBridge;
use Milpa\AppRuntime\Agent\DelegatedEffectObserver;
use Milpa\AppRuntime\Agent\FileEffectObserver;
use Milpa\AppRuntime\Agent\SessionProgressProbe;
use Milpa\AppRuntime\Agent\SessionToolGate;
use Milpa\AppRuntime\Agent\SubAgentSpawner;
use Milpa\AppRuntime\Agent\TrialAwareRegistry;
use Milpa\AppRuntime\Agent\TrialRouter;
use Milpa\AppRuntime\Agent\TrialRunner;
use Milpa\Command\Effect\Authority;
use Milpa\Command\Effect\EffectProfile;
use Milpa\Command\Effect\Externality;
use Milpa\Command\Effect\Mutation;
use Milpa\Command\Effect\Reversibility;
use Milpa\Command\Effect\Subject;
use Milpa\Command\Operation;
use Milpa\EventStore\Event;
use Milpa\EventStore\InMemoryEventStore;
use Milpa\ToolRuntime\Contracts\ToolContext;
use Milpa\ToolRuntime\ToolRegistry;
use Milpa\ValueObjects\Tooling\ToolOptions;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * Host-observed child artifacts and evidence propagate onto the delegating parent's `agent_spawn`
 * and `agent_resume` calls so genuine delegated work advances the parent's ProgressReceipt while
 * zero-effect, duplicate, failed, finding-only, and foreign calls never fabricate progress.
 */
#[CoversClass(DelegatedEffectObserver::class)]
#[CoversClass(TrialAwareRegistry::class)]
final class DelegatedEffectPropagationTest extends TestCase
{
    /** @var list<string> */
    private array $roots = [];

    /** @var list<string> */
    private array $stubs = [];

    protected function tearDown(): void
    {
        foreach ($this->roots as $root) {
            exec('rm -rf ' . escapeshellarg($root));
        }
        foreach ($this->stubs as $stub) {
            @unlink($stub);
        }
        $this->roots = [];
        $this->stubs = [];
    }

    public function testAgentSpawnPropagatesConfinedChildArtifactsToParentProgressReceiptAndDeduplicatesSameBaseline(): void
    {
        $root = $this->root();
        $runner = new TrialRunner(bwrap: $this->fakeExecBwrap());
        $router = new TrialRouter($root, $runner, \dirname(__DIR__) . '/Fixtures/trial-stub-runner.php');

        $events = new InMemoryEventStore();
        $sessions = new SessionStore($events);
        $sessions->start('parent', 'Delegate feature implementation', AutonomyMode::Auto);

        $implementOp = $this->implementOperation();
        $spawner = new SubAgentSpawner(
            $sessions,
            'parent',
            function (string $brief, string $childId) use ($router, $implementOp, $sessions): array {
                $childInner = new ToolRegistry(new NullLogger());
                $childInner->register('implement', 'edits a file', ['type' => 'object'], static fn (): array => ['ok' => true]);
                $childRegistry = new TrialAwareRegistry($childInner, $router, [$implementOp], $sessions, $childId);
                $child = $sessions->load($childId);
                self::assertNotNull($child);
                $childGate = new SessionToolGate($sessions, $child, [$implementOp], trialRouter: $router);
                $childBridge = new ConsentBridge($childRegistry, [], $childGate, $childGate);

                $res = $childBridge->callTool('implement', ['key' => $brief, 'workspace' => 'new']);
                self::assertIsArray($res);
                self::assertTrue($res['ran_in_trial'] ?? false);

                return ['answer' => 'implemented in trial', 'steps' => 1, 'termination' => 'final_answer'];
            },
        );

        $bridge = $this->parentBridge($events, $sessions, $router, [$implementOp], $spawner);
        $probe = new SessionProgressProbe($events, 'parent');

        // First spawn: child writes a new file in a confined trial -> parent gets newArtifacts = 1.
        $events->append(new Event(SessionStore::PREFIX . 'parent', 'session.model_called', [], $events->nextSeq()));
        $first = $bridge->callTool('agent_spawn', ['brief' => 'first-slice']);
        self::assertIsArray($first);
        self::assertTrue($first['ok'] ?? false);

        $parentStream = $sessions->stream('parent');
        $firstEndSeq = $parentStream[array_key_last($parentStream)]->seq;
        $firstReceipt = ProgressReceipt::of($parentStream, 0, $firstEndSeq);
        self::assertSame(1, $firstReceipt->newArtifacts);
        self::assertSame(ProgressReceipt::ADVANCING, $firstReceipt->progress);

        $parentEffects = array_values(array_filter($parentStream, static fn (Event $e): bool => $e->type === SessionEvent::EffectObserved->value));
        self::assertCount(1, $parentEffects);
        self::assertSame(DelegatedEffectObserver::PRODUCER, $parentEffects[0]->payload['observation']['producer'] ?? null);

        $afterFirst = $probe->afterStep(1);
        self::assertNotNull($afterFirst);
        self::assertFalse($afterFirst['stalled']);
        self::assertSame('recovered', $afterFirst['recovery'] ?? null);

        // Anti-gaming control: second spawn whose child produces the EXACT SAME artifact identity on the SAME
        // host baseline -> deduplicated by SHA-256 in parent's ProgressReceipt (newArtifacts = 0).
        $events->append(new Event(SessionStore::PREFIX . 'parent', 'session.model_called', [], $events->nextSeq()));
        $second = $bridge->callTool('agent_spawn', ['brief' => 'duplicate-slice']);
        self::assertIsArray($second);
        self::assertTrue($second['ok'] ?? false);

        $streamAfterSecond = $sessions->stream('parent');
        $secondEndSeq = $streamAfterSecond[array_key_last($streamAfterSecond)]->seq;
        $dupReceipt = ProgressReceipt::of($streamAfterSecond, $firstEndSeq, $secondEndSeq);
        self::assertSame(0, $dupReceipt->newArtifacts, 'duplicate child artifact on same host baseline must not advance parent progress');
        self::assertSame(ProgressReceipt::STALLED, $dupReceipt->progress);
    }

    public function testZeroEffectChildAndFailedOrFindingOnlyOrForeignObservationsRecordNoParentArtifacts(): void
    {
        $root = $this->root();
        $router = new TrialRouter($root, new TrialRunner(bwrap: $this->fakeExecBwrap()), \dirname(__DIR__) . '/Fixtures/trial-stub-runner.php');

        $events = new InMemoryEventStore();
        $sessions = new SessionStore($events);
        $sessions->start('parent', 'Delegate scouts', AutonomyMode::Auto);
        $sessions->start('foreign', 'Other tree', AutonomyMode::Auto);
        $foreignObs = $sessions->recordEffectObservation('foreign', 'implement', [], new EffectObservation('app-runtime/file-effects/v1', true, [hash('sha256', 'foreign-artifact')]));
        $sessions->recordToolCall('foreign', 'implement', [], '{"ok":true}', true, true, effectObservationSeq: $foreignObs);

        $mode = 'read_only';
        $spawner = new SubAgentSpawner(
            $sessions,
            'parent',
            static function (string $brief, string $childId) use ($sessions, &$mode): array {
                if ($mode === 'read_only') {
                    $sessions->recordToolCall($childId, 'source_read', ['path' => 'A.php'], '{"ok":true,"content":"hi"}', true, false);
                } elseif ($mode === 'untrusted_observations') {
                    // Finding-only observation, unknown observation, and failed linked call must all be ignored.
                    $findingObs = $sessions->recordEffectObservation(
                        $childId,
                        'implement',
                        ['a' => 1],
                        new EffectObservation(FileEffectObserver::FINDING_ONLY, true, [hash('sha256', 'finding-only')], [], [hash('sha256', 'diag')]),
                    );
                    $sessions->recordToolCall($childId, 'implement', ['a' => 1], '{"ok":true}', true, true, effectObservationSeq: $findingObs);
                    $unknownObs = $sessions->recordEffectObservation(
                        $childId,
                        'implement',
                        ['a' => 2],
                        new EffectObservation('app-runtime/file-effects/v1', false),
                    );
                    $sessions->recordToolCall($childId, 'implement', ['a' => 2], '{"ok":true}', true, true, effectObservationSeq: $unknownObs);
                    $failedObsSeq = $sessions->recordEffectObservation(
                        $childId,
                        'implement',
                        ['a' => 3],
                        new EffectObservation('app-runtime/file-effects/v1', true, [hash('sha256', 'failed-call-artifact')]),
                    );
                    $sessions->recordToolCall($childId, 'implement', ['a' => 3], '{"ok":false}', false, true, effectObservationSeq: $failedObsSeq);
                }

                return ['answer' => 'done', 'steps' => 1, 'termination' => 'final_answer'];
            },
        );

        $bridge = $this->parentBridge($events, $sessions, $router, [], $spawner);

        // 1. Read-only child produces zero parent artifacts/evidence.
        $bridge->callTool('agent_spawn', ['brief' => 'read only']);
        // 2. Child with only finding-only, unknown, and failed-call observations produces zero parent artifacts/evidence.
        $mode = 'untrusted_observations';
        $bridge->callTool('agent_spawn', ['brief' => 'untrusted']);

        $parentStream = $sessions->stream('parent');
        $effects = array_values(array_filter($parentStream, static fn (Event $e): bool => $e->type === SessionEvent::EffectObserved->value));
        self::assertSame([], $effects, 'zero-effect, finding-only, unknown, and failed child calls must not emit parent effects');
        $receipt = ProgressReceipt::of($parentStream, 0, PHP_INT_MAX);
        self::assertSame(0, $receipt->newArtifacts);
        self::assertSame(0, $receipt->newEvidence);

        // 3. Direct spoofed foreign sub_session cannot propagate foreign artifacts into parent.
        $inner = new ToolRegistry(new NullLogger());
        $inner->register('agent_spawn', 'spoof', ['type' => 'object'], static fn (): array => ['ok' => true, 'sub_session' => 'foreign']);
        $direct = new TrialAwareRegistry($inner, $router, [], $sessions, 'parent');
        $res = $direct->call('agent_spawn', ['brief' => 'spoof']);
        self::assertTrue($res->success);
        $afterSpoof = array_values(array_filter($sessions->stream('parent'), static fn (Event $e): bool => $e->type === SessionEvent::EffectObserved->value));
        self::assertSame([], $afterSpoof, 'foreign session observations must never propagate to parent');
    }

    public function testAgentResumePropagatesOnlyPostResumeChildEffectsAndDoesNotReplayPreResumeHistory(): void
    {
        $root = $this->root();
        $router = new TrialRouter($root, new TrialRunner(bwrap: $this->fakeExecBwrap()), \dirname(__DIR__) . '/Fixtures/trial-stub-runner.php');

        $events = new InMemoryEventStore();
        $sessions = new SessionStore($events);
        $sessions->start('parent', 'Delegate and resume', AutonomyMode::Auto);

        $phase = 0;
        $artifactA = hash('sha256', 'child:artifact:a');
        $artifactB = hash('sha256', 'child:artifact:b');
        $evidenceB = hash('sha256', 'child:evidence:b');

        $spawner = new SubAgentSpawner(
            $sessions,
            'parent',
            static function (string $brief, string $childId) use ($sessions, &$phase, $artifactA, $artifactB, $evidenceB): array {
                ++$phase;
                if ($phase === 1) {
                    $obs = $sessions->recordEffectObservation($childId, 'implement', ['n' => 1], new EffectObservation('app-runtime/file-effects/v1', true, [$artifactA]));
                    $sessions->recordToolCall($childId, 'implement', ['n' => 1], '{"ok":true}', true, true, effectObservationSeq: $obs);
                } elseif ($phase === 2) {
                    // First resume: reads only — must NOT replay artifactA.
                    $sessions->recordToolCall($childId, 'source_read', ['path' => 'A.php'], '{"ok":true,"content":"read"}', true, false);
                } else {
                    // Second resume: new artifactB + test evidenceB.
                    $obs = $sessions->recordEffectObservation($childId, 'implement', ['n' => 2], new EffectObservation('app-runtime/file-effects/v1', true, [$artifactB], [$evidenceB]));
                    $sessions->recordToolCall($childId, 'implement', ['n' => 2], '{"ok":true}', true, true, effectObservationSeq: $obs);
                }

                return ['answer' => "phase {$phase}", 'steps' => 1, 'termination' => 'final_answer'];
            },
        );

        $bridge = $this->parentBridge($events, $sessions, $router, [], $spawner);

        $spawned = $bridge->callTool('agent_spawn', ['brief' => 'start']);
        self::assertIsArray($spawned);
        $childId = (string) $spawned['sub_session'];
        $seqAfterSpawn = $sessions->stream('parent')[array_key_last($sessions->stream('parent'))]->seq;
        self::assertSame(1, ProgressReceipt::of($sessions->stream('parent'), 0, $seqAfterSpawn)->newArtifacts);

        // Resume 1 (no new child effects): emits NO new parent EffectObserved event.
        $bridge->callTool('agent_resume', ['sub_session' => $childId]);
        $streamAfterResume1 = $sessions->stream('parent');
        $seqAfterResume1 = $streamAfterResume1[array_key_last($streamAfterResume1)]->seq;
        $effectsAfterResume1 = array_values(array_filter($streamAfterResume1, static fn (Event $e): bool => $e->type === SessionEvent::EffectObserved->value));
        self::assertCount(1, $effectsAfterResume1, 'no-op resume must not replay pre-resume child artifacts');
        self::assertSame(0, ProgressReceipt::of($streamAfterResume1, $seqAfterSpawn, $seqAfterResume1)->newArtifacts);

        // Resume 2 (new artifact + evidence): propagates ONLY post-resume identities.
        $bridge->callTool('agent_resume', ['sub_session' => $childId]);
        $streamAfterResume2 = $sessions->stream('parent');
        $seqAfterResume2 = $streamAfterResume2[array_key_last($streamAfterResume2)]->seq;
        $effectsAfterResume2 = array_values(array_filter($streamAfterResume2, static fn (Event $e): bool => $e->type === SessionEvent::EffectObserved->value));
        self::assertCount(2, $effectsAfterResume2);
        self::assertSame([$artifactB], $effectsAfterResume2[1]->payload['observation']['artifacts'] ?? null);
        self::assertSame([$evidenceB], $effectsAfterResume2[1]->payload['observation']['evidence'] ?? null);

        $resume2Receipt = ProgressReceipt::of($streamAfterResume2, $seqAfterResume1, $seqAfterResume2);
        self::assertSame(1, $resume2Receipt->newArtifacts);
        self::assertSame(1, $resume2Receipt->newEvidence);
        self::assertSame(ProgressReceipt::ADVANCING, $resume2Receipt->progress);
    }

    public function testOrphanedMismatchedReusedStaleAndAwaitingConfirmationChildObservationsNeverPropagate(): void
    {
        $root = $this->root();
        $router = new TrialRouter($root, new TrialRunner(bwrap: $this->fakeExecBwrap()), \dirname(__DIR__) . '/Fixtures/trial-stub-runner.php');

        $events = new InMemoryEventStore();
        $sessions = new SessionStore($events);
        $sessions->start('parent', 'Strict child witness verification', AutonomyMode::Auto);

        $scenario = '';
        $spawner = new SubAgentSpawner(
            $sessions,
            'parent',
            static function (string $brief, string $childId) use ($sessions, &$scenario): array {
                $id = static fn (string $label): string => hash('sha256', "neg:{$scenario}:{$label}");
                $validObs = static fn (string $label): EffectObservation => new EffectObservation('app-runtime/file-effects/v1', true, [$id($label)]);

                if ($scenario === 'orphaned') {
                    // 1. Orphaned session.effect_observed with no matching session.tool_called.
                    $sessions->recordEffectObservation($childId, 'implement', ['n' => 1], $validObs('orphan'));
                } elseif ($scenario === 'tool_mismatch') {
                    // 2a. Mismatched tool name between observation and tool_called.
                    $obs = $sessions->recordEffectObservation($childId, 'implement', ['n' => 1], $validObs('tool-mismatch'));
                    $sessions->recordToolCall($childId, 'edit', ['n' => 1], '{"ok":true}', true, true, effectObservationSeq: $obs);
                } elseif ($scenario === 'args_mismatch') {
                    // 2b. Mismatched argumentsDigest between observation and tool_called.
                    $obs = $sessions->recordEffectObservation($childId, 'implement', ['n' => 1], $validObs('args-mismatch'));
                    $sessions->recordToolCall($childId, 'implement', ['n' => 2], '{"ok":true}', true, true, effectObservationSeq: $obs);
                } elseif ($scenario === 'reused_after_failure') {
                    // 3. Reused effectObservationSeq across a failed call and a later succeeding call.
                    $obs = $sessions->recordEffectObservation($childId, 'implement', ['n' => 1], $validObs('reused'));
                    $sessions->recordToolCall($childId, 'implement', ['n' => 1], '{"ok":false}', false, true, effectObservationSeq: $obs);
                    $sessions->recordToolCall($childId, 'implement', ['n' => 1], '{"ok":true}', true, true, effectObservationSeq: $obs);
                } elseif ($scenario === 'stale_out_of_window') {
                    // 4. Stale/out-of-window observation separated by an intervening tool_called ($witness->seq <= $previousCallSeq).
                    $obs = $sessions->recordEffectObservation($childId, 'implement', ['n' => 1], $validObs('stale'));
                    $sessions->recordToolCall($childId, 'source_read', ['path' => 'A.php'], '{"ok":true,"content":"x"}', true, false);
                    $sessions->recordToolCall($childId, 'implement', ['n' => 1], '{"ok":true}', true, true, effectObservationSeq: $obs);
                } elseif ($scenario === 'awaiting_confirmation') {
                    // 5. Child call awaiting confirmation must not count as a completed effect.
                    $obs = $sessions->recordEffectObservation($childId, 'implement', ['n' => 1], $validObs('confirm'));
                    $sessions->recordToolCall($childId, 'implement', ['n' => 1], '{"ok":true,"requires_confirmation":true}', true, true, awaitingConfirmation: true, effectObservationSeq: $obs);
                }

                return ['answer' => "ran {$scenario}", 'steps' => 1, 'termination' => 'final_answer'];
            },
        );

        $bridge = $this->parentBridge($events, $sessions, $router, [], $spawner);

        foreach (['orphaned', 'tool_mismatch', 'args_mismatch', 'reused_after_failure', 'stale_out_of_window', 'awaiting_confirmation'] as $case) {
            $scenario = $case;
            $result = $bridge->callTool('agent_spawn', ['brief' => "case {$case}"]);
            self::assertIsArray($result);
            self::assertTrue($result['ok'] ?? false, "spawn for {$case} completed");

            $parentEffects = array_values(array_filter(
                $sessions->stream('parent'),
                static fn (Event $e): bool => $e->type === SessionEvent::EffectObserved->value,
            ));
            self::assertSame([], $parentEffects, "invalid child witness scenario «{$case}» must emit zero parent EffectObserved events");
        }

        $receipt = ProgressReceipt::of($sessions->stream('parent'), 0, PHP_INT_MAX);
        self::assertSame(0, $receipt->newArtifacts);
        self::assertSame(0, $receipt->newEvidence);
    }

    public function testConfirmationPendingPausedAndFailedDelegationOutcomesEmitZeroParentArtifacts(): void
    {
        $root = $this->root();
        $router = new TrialRouter($root, new TrialRunner(bwrap: $this->fakeExecBwrap()), \dirname(__DIR__) . '/Fixtures/trial-stub-runner.php');

        $events = new InMemoryEventStore();
        $sessions = new SessionStore($events);
        $sessions->start('parent', 'Delegate with non-final outcomes', AutonomyMode::Auto);

        $mode = 'paused';
        $spawner = new SubAgentSpawner(
            $sessions,
            'parent',
            static function (string $brief, string $childId) use ($sessions, &$mode): array {
                // Record a genuinely valid linked child observation so only the parent outcome gate blocks propagation.
                $obs = $sessions->recordEffectObservation(
                    $childId,
                    'implement',
                    ['m' => $mode],
                    new EffectObservation('app-runtime/file-effects/v1', true, [hash('sha256', "outcome:{$mode}")]),
                );
                $sessions->recordToolCall($childId, 'implement', ['m' => $mode], '{"ok":true}', true, true, effectObservationSeq: $obs);

                if ($mode === 'paused' || $mode === 'resumed_paused') {
                    $sessions->ask($childId, new PendingQuestion('perm:promote', 'Allow promotion?', ['yes', 'no'], '{}'));

                    return ['answer' => 'Allow promotion?', 'steps' => 1, 'termination' => RunEnd::ConfirmationRequired->value];
                }

                return ['answer' => AgentOrchestrator::PROGRESS_STALLED, 'steps' => 2, 'termination' => RunEnd::ProgressStalled->value];
            },
        );

        $bridge = $this->parentBridge($events, $sessions, $router, [], $spawner);

        // 1. Paused child on agent_spawn (ok: true, paused: true) -> zero parent EffectObserved events.
        $pausedSpawn = $bridge->callTool('agent_spawn', ['brief' => 'pause on spawn']);
        self::assertIsArray($pausedSpawn);
        self::assertTrue($pausedSpawn['ok'] ?? false);
        self::assertTrue($pausedSpawn['paused'] ?? false);
        $pausedChildId = (string) $pausedSpawn['sub_session'];

        // 2. Paused child on agent_resume (ok: true, paused: true) -> zero parent EffectObserved events.
        $sessions->answer($pausedChildId, 'perm:promote', 'yes');
        $mode = 'resumed_paused';
        $pausedResume = $bridge->callTool('agent_resume', ['sub_session' => $pausedChildId]);
        self::assertIsArray($pausedResume);
        self::assertTrue($pausedResume['ok'] ?? false);
        self::assertTrue($pausedResume['paused'] ?? false);

        // 3. Failed/stalled child on agent_spawn (ok: false) -> zero parent EffectObserved events.
        $mode = 'stalled';
        $stalledSpawn = $bridge->callTool('agent_spawn', ['brief' => 'stall on spawn']);
        self::assertIsArray($stalledSpawn);
        self::assertFalse($stalledSpawn['ok'] ?? true);

        // 4. Confirmation-required response on agent_spawn itself (both ToolRegistry meta and data payload) -> zero parent EffectObserved events.
        $inner = new ToolRegistry(new NullLogger());
        $inner->register(
            'agent_spawn',
            'requires confirmation via registry',
            ['type' => 'object'],
            static fn (): array => ['ok' => true, 'sub_session' => $pausedChildId],
            new ToolOptions(requiresConfirmation: true),
        );
        $confirmRegistry = new TrialAwareRegistry($inner, $router, [], $sessions, 'parent');
        $confirmResult = $confirmRegistry->call('agent_spawn', ['brief' => 'needs confirm'], new ToolContext(principal: 'tester', channel: 'mcp', scopes: ['*']));
        self::assertTrue($confirmResult->success);
        self::assertTrue($confirmResult->requiresConfirmation());

        $dataConfirmInner = new ToolRegistry(new NullLogger());
        $dataConfirmInner->register('agent_spawn', 'requires confirmation via data', ['type' => 'object'], static fn (): array => [
            'ok' => true,
            'requires_confirmation' => true,
            'confirm_token' => 'tok-1',
            'sub_session' => $pausedChildId,
        ]);
        $dataConfirmRegistry = new TrialAwareRegistry($dataConfirmInner, $router, [], $sessions, 'parent');
        $dataConfirmResult = $dataConfirmRegistry->call('agent_spawn', ['brief' => 'needs confirm data']);
        self::assertTrue($dataConfirmResult->success);

        $parentEffects = array_values(array_filter(
            $sessions->stream('parent'),
            static fn (Event $e): bool => $e->type === SessionEvent::EffectObserved->value,
        ));
        self::assertSame([], $parentEffects, 'paused, failed, and confirmation-pending delegations must never emit parent artifacts');
        self::assertSame(0, ProgressReceipt::of($sessions->stream('parent'), 0, PHP_INT_MAX)->newArtifacts);
    }

    /**
     * @param list<Operation> $operations
     */
    private function parentBridge(
        InMemoryEventStore $events,
        SessionStore $sessions,
        TrialRouter $router,
        array $operations,
        SubAgentSpawner $spawner,
    ): ConsentBridge {
        $sessions->grant('parent', 'agent_spawn');
        $sessions->grant('parent', 'agent_resume');
        $inner = new ToolRegistry(new NullLogger());
        $inner->register('agent_spawn', 'spawn child', ['type' => 'object'], static fn (array $args): array => $spawner->spawn($args));
        $inner->register('agent_resume', 'resume child', ['type' => 'object'], static fn (array $args): array => $spawner->resume($args));
        $registry = new TrialAwareRegistry($inner, $router, $operations, $sessions, 'parent');

        $parent = $sessions->load('parent');
        self::assertNotNull($parent);
        $gate = new SessionToolGate($sessions, $parent, $operations, trialRouter: $router, contractProducers: [$spawner]);

        return new ConsentBridge($registry, [], $gate, $gate);
    }

    private function implementOperation(): Operation
    {
        return new Operation(
            name: 'implement',
            description: 'edits a file',
            handler: static fn (): array => ['ok' => true],
            mutating: true,
            effects: new EffectProfile(
                mutation: Mutation::Persistent,
                externality: Externality::None,
                reversibility: Reversibility::Compensatable,
                authority: Authority::WriteAsUser,
                subject: Subject::Executable,
            ),
        );
    }

    private function fakeExecBwrap(): string
    {
        $path = sys_get_temp_dir() . '/fake-exec-bwrap-delegated-' . bin2hex(random_bytes(4));
        file_put_contents($path, "#!/bin/sh\nwhile [ \"$1\" != \"--\" ] && [ $# -gt 0 ]; do shift; done\nshift\nexec \"$@\"\n");
        chmod($path, 0o755);
        $this->stubs[] = $path;

        return $path;
    }

    private function root(): string
    {
        $root = sys_get_temp_dir() . '/milpa-delegated-effects-' . bin2hex(random_bytes(4));
        mkdir($root . '/src', 0o777, true);
        file_put_contents($root . '/src/A.php', "<?php // a\n");
        $this->roots[] = $root;

        return $root;
    }
}
