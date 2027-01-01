<?php

/**
 * This file is part of milpa/app-runtime.
 *
 * (c) Rodrigo Vicente - TeamX Agency — https://teamx.agency <hola@teamx.agency>
 *
 * @license Apache-2.0
 *
 * @link https://github.com/getmilpa/app-runtime
 */

declare(strict_types=1);

namespace Milpa\AppRuntime\Tests\Agent;

use Milpa\Agent\AutonomyMode;
use Milpa\Agent\EffectObservation;
use Milpa\Agent\ProgressReceipt;
use Milpa\Agent\SessionStore;
use Milpa\AppRuntime\Agent\ExplorationReceipt;
use Milpa\AppRuntime\Agent\SessionProgressProbe;
use Milpa\AppRuntime\Agent\SessionToolGate;
use Milpa\Command\Effect\EffectProfile;
use Milpa\Command\Operation;
use Milpa\EventStore\Event;
use Milpa\EventStore\InMemoryEventStore;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** @internal */
final class ExplorationReceiptTest extends TestCase
{
    private InMemoryEventStore $events;
    private SessionStore $sessions;

    protected function setUp(): void
    {
        $this->events = new InMemoryEventStore();
        $this->sessions = new SessionStore($this->events);
        $this->sessions->start('s', 'Build a screen', AutonomyMode::Auto);
    }

    /** @param array<string, mixed> $overrides */
    private function round(string $content, array $overrides = []): void
    {
        $this->events->append(new Event(SessionStore::PREFIX . 's', 'session.model_called', [], $this->events->nextSeq()));
        $this->events->append(new Event(SessionStore::PREFIX . 's', 'session.tool_called', array_replace([
            'tool' => 'source_read', 'arguments' => ['path' => 'example.php'], 'ok' => true,
            'mutating' => false, 'awaitingConfirmation' => false,
            'result' => json_encode(['ok' => true, 'content' => $content], \JSON_THROW_ON_ERROR),
        ], $overrides), $this->events->nextSeq()));
    }

    public function testNovelReadsHaveAFiniteAllowanceWithoutBecomingDelivery(): void
    {
        $probe = new SessionProgressProbe($this->events, 's');
        for ($step = 1; $step <= ExplorationReceipt::CALL_LIMIT; ++$step) {
            $this->round('contract ' . $step);
            $answer = $probe->afterStep($step);
            if ($step < ExplorationReceipt::CALL_LIMIT) {
                self::assertNull($answer);
            } else {
                self::assertSame('pending', $answer['recovery']);
                self::assertSame('stalled', $answer['receipt']['progress']);
            }
            $stream = $this->sessions->stream('s');
            self::assertSame('stalled', ProgressReceipt::of($stream, 0, PHP_INT_MAX)->progress);
        }
        self::assertCount(8, array_filter($this->sessions->stream('s'), static fn ($e) => $e->type === 'session.exploration_observed'));
        for ($step = 13; $step <= 16; ++$step) {
            $this->round('another ' . $step);
            $answer = $probe->afterStep($step);
        }
        self::assertSame('exhausted', $answer['recovery']);
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function refusedNovelty(): iterable
    {
        yield 'dispatch error' => [['ok' => false]];
        yield 'confirmation' => [['awaitingConfirmation' => true]];
        yield 'inner error' => [['result' => '{"ok":false,"content":"new"}']];
        yield 'empty' => [['result' => '{"ok":true,"content":"  "}']];
        yield 'broken envelope' => [['result' => '{"ok":true,"content":']];
        yield 'unrecognized tool' => [['tool' => 'observe']];
        yield 'model assertion' => [['result' => '{"ok":true,"newFacts":100}']];
    }

    /** @param array<string, mixed> $overrides */
    #[DataProvider('refusedNovelty')]
    public function testUnprovenReadsCannotPostponeTheOriginalStall(array $overrides): void
    {
        $probe = new SessionProgressProbe($this->events, 's');
        for ($step = 1; $step <= 4; ++$step) {
            $this->round('new ' . $step, $overrides);
            $answer = $probe->afterStep($step);
        }
        self::assertTrue($answer['stalled']);
        self::assertSame(4, $answer['receipt']['calls']);
    }

    public function testMetadataAndArgumentChangesCannotRenewRepeatedContent(): void
    {
        $probe = new SessionProgressProbe($this->events, 's');
        for ($step = 1; $step <= 4; ++$step) {
            $this->round('same contract', ['arguments' => ['path' => 'alias-' . $step],
                'result' => json_encode(['ok' => true, 'content' => 'same contract', 'cursor' => $step], \JSON_THROW_ON_ERROR)]);
            $answer = $probe->afterStep($step);
        }
        self::assertTrue($answer['stalled']);
    }

    public function testTheRealGateAllowsDiscoveryThenRefusesReadsAtTheCeiling(): void
    {
        $session = $this->sessions->load('s');
        self::assertNotNull($session);
        $gate = new SessionToolGate($this->sessions, $session, [
            new Operation('source_read', 'Read source', static fn (): array => ['ok' => true], effects: EffectProfile::readOnly()),
        ]);
        $probe = new SessionProgressProbe($this->events, 's');
        for ($step = 1; $step <= 12; ++$step) {
            self::assertNull($gate->refuse('source_read', []));
            $this->round('contract ' . $step);
            $probe->afterStep($step);
        }
        self::assertStringContainsString('Progress recovery:', $gate->refuse('source_read', []));
    }

    public function testSkillsAndSourcePagesShareContentNoveltyAcrossTools(): void
    {
        $this->round('page', ['tool' => 'source_page']);
        self::assertTrue(ExplorationReceipt::of($this->sessions->stream('s'))->permitsExploration());
        $this->round('page');
        self::assertFalse(ExplorationReceipt::of($this->sessions->stream('s'))->permitsExploration());
        $this->round('', ['tool' => 'skill_load', 'result' => '{"ok":true,"body":"a skill"}']);
        self::assertTrue(ExplorationReceipt::of($this->sessions->stream('s'))->permitsExploration());
        $this->round('', ['tool' => 'skill_load', 'result' => '{"ok":true,"body":"a skill","name":"another name"}']);
        self::assertFalse(ExplorationReceipt::of($this->sessions->stream('s'))->permitsExploration());
        $this->round('changed content', ['mutating' => true]);
        self::assertFalse(ExplorationReceipt::of($this->sessions->stream('s'))->permitsExploration());
    }

    public function testContinuationPreservesAllowanceAndObservationIsIdempotent(): void
    {
        $probe = new SessionProgressProbe($this->events, 's');
        for ($step = 1; $step <= 11; ++$step) {
            $this->round('contract ' . $step);
            self::assertNull($probe->afterStep($step));
        }
        self::assertNull($probe->afterStep(11));
        self::assertCount(8, array_filter($this->sessions->stream('s'), static fn ($e) => $e->type === 'session.exploration_observed'));
        $probe->recordContextPause();
        $this->events->append(new Event(
            SessionStore::PREFIX . 's',
            'session.run_terminated',
            ['reason' => 'context_budget_exhausted'],
            $this->events->nextSeq()
        ));
        $resumed = new SessionProgressProbe($this->events, 's');
        $this->round('contract twelve');
        self::assertSame('pending', $resumed->afterStep(1)['recovery']);
        self::assertFalse(ExplorationReceipt::of($this->sessions->stream('s'))->permitsExploration());
    }

    public function testDiscoveryCannotReopenRecoveryButAMaterialChangeCanClearIt(): void
    {
        $probe = new SessionProgressProbe($this->events, 's');
        for ($step = 1; $step <= 4; ++$step) {
            $this->round('same');
            $answer = $probe->afterStep($step);
        }
        self::assertSame('pending', $answer['recovery']);
        $this->round('different');
        self::assertFalse(ExplorationReceipt::of($this->sessions->stream('s'))->permitsExploration());
        self::assertSame('pending', $probe->afterStep(5)['recovery']);
        $this->sessions->recordToolCall('s', 'implement', [], '{"ok":true}', true, true);
        self::assertSame('recovered', $probe->afterStep(6)['recovery']);
    }

    public function testMaterialProgressOpensAFreshBoundedDiscoveryWaveAndCapsAgainAtCallLimit(): void
    {
        $probe = new SessionProgressProbe($this->events, 's');
        for ($step = 1; $step <= ExplorationReceipt::CALL_LIMIT; ++$step) {
            $this->round('wave-1 contract ' . $step);
            $answer = $probe->afterStep($step);
            if ($step < ExplorationReceipt::CALL_LIMIT) {
                self::assertNull($answer);
            } else {
                self::assertSame('pending', $answer['recovery']);
            }
        }

        // Genuine material progress (a novel observed artifact) clears recovery and opens a fresh wave.
        $this->events->append(new Event(SessionStore::PREFIX . 's', 'session.model_called', [], $this->events->nextSeq()));
        $obsSeq = $this->sessions->recordEffectObservation(
            's',
            'implement',
            ['class' => 'Widget'],
            new EffectObservation('app-runtime/file-effects/v1', true, [hash('sha256', 'proposal:widget:v1')]),
        );
        $this->sessions->recordToolCall('s', 'implement', ['class' => 'Widget'], '{"ok":true}', true, true, effectObservationSeq: $obsSeq);
        self::assertSame('recovered', $probe->afterStep(13)['recovery']);

        // Up to 11 unseen reads after progress are permitted, then the 12th call caps again at CALL_LIMIT.
        for ($waveStep = 1; $waveStep <= ExplorationReceipt::CALL_LIMIT; ++$waveStep) {
            $this->round('wave-2 contract ' . $waveStep);
            $receipt = ExplorationReceipt::of($this->sessions->stream('s'));
            $answer = $probe->afterStep(13 + $waveStep);
            if ($waveStep < ExplorationReceipt::CALL_LIMIT) {
                self::assertTrue($receipt->permitsExploration(), "wave 2 call {$waveStep} should permit unseen discovery");
                self::assertSame($waveStep, $receipt->calls);
                self::assertNull($answer);
            } else {
                self::assertFalse($receipt->permitsExploration(), 'wave 2 call 12 must hit CALL_LIMIT again');
                self::assertSame(ExplorationReceipt::CALL_LIMIT, $receipt->calls);
                self::assertNotNull($answer);
                self::assertTrue($answer['stalled']);
                self::assertSame('pending', $answer['recovery']);
            }
        }
    }

    public function testReReadingAlreadySeenContentAfterMaterialProgressCannotDeferStall(): void
    {
        $probe = new SessionProgressProbe($this->events, 's');
        for ($step = 1; $step <= 4; ++$step) {
            $this->round('already-seen-' . $step);
            self::assertNull($probe->afterStep($step));
        }

        // Material progress advances the checkpoint.
        $this->events->append(new Event(SessionStore::PREFIX . 's', 'session.model_called', [], $this->events->nextSeq()));
        $this->sessions->recordToolCall('s', 'implement', ['class' => 'First'], '{"ok":true}', true, true);
        self::assertSame('recovered', $probe->afterStep(5)['recovery']);

        // Re-reading content seen BEFORE material progress must not create novelty or defer the stall.
        $answer = null;
        for ($step = 1; $step <= 4; ++$step) {
            $this->round('already-seen-' . $step);
            self::assertFalse(ExplorationReceipt::of($this->sessions->stream('s'))->permitsExploration());
            $answer = $probe->afterStep(5 + $step);
        }
        self::assertNotNull($answer);
        self::assertTrue($answer['stalled']);
        self::assertSame('pending', $answer['recovery']);
    }

    public function testFailedZeroEffectAndDuplicateMutationsDoNotResetDiscoveryCallCount(): void
    {
        $probe = new SessionProgressProbe($this->events, 's');

        // Seed one real artifact first so we can test duplicate-artifact gaming after progress.
        $artifactId = hash('sha256', 'proposal:same:v1');
        $this->events->append(new Event(SessionStore::PREFIX . 's', 'session.model_called', [], $this->events->nextSeq()));
        $firstObs = $this->sessions->recordEffectObservation(
            's',
            'implement',
            ['class' => 'Same'],
            new EffectObservation('app-runtime/file-effects/v1', true, [$artifactId]),
        );
        $this->sessions->recordToolCall('s', 'implement', ['class' => 'Same'], '{"ok":true}', true, true, effectObservationSeq: $firstObs);
        self::assertSame('recovered', $probe->afterStep(1)['recovery']);

        // Consume 9 model calls with novel reads.
        for ($step = 1; $step <= 9; ++$step) {
            $this->round('fresh-' . $step);
            self::assertNull($probe->afterStep(1 + $step));
        }

        // Call 10: failed mutating call -> does not reset calls.
        $this->events->append(new Event(SessionStore::PREFIX . 's', 'session.model_called', [], $this->events->nextSeq()));
        $this->sessions->recordToolCall('s', 'implement', ['class' => 'Broken'], '{"ok":false}', false, true);
        self::assertSame(10, ExplorationReceipt::of($this->sessions->stream('s'))->calls);

        // Call 11: zero-effect observed mutation + duplicate observed artifact -> neither resets calls.
        $this->events->append(new Event(SessionStore::PREFIX . 's', 'session.model_called', [], $this->events->nextSeq()));
        $zeroObs = $this->sessions->recordEffectObservation(
            's',
            'implement',
            ['class' => 'Noop'],
            new EffectObservation('app-runtime/file-effects/v1', true, []),
        );
        $this->sessions->recordToolCall('s', 'implement', ['class' => 'Noop'], '{"ok":true}', true, true, effectObservationSeq: $zeroObs);
        $dupObs = $this->sessions->recordEffectObservation(
            's',
            'implement',
            ['class' => 'Same'],
            new EffectObservation('app-runtime/file-effects/v1', true, [$artifactId]),
        );
        $this->sessions->recordToolCall('s', 'implement', ['class' => 'Same'], '{"ok":true}', true, true, effectObservationSeq: $dupObs);
        self::assertSame(11, ExplorationReceipt::of($this->sessions->stream('s'))->calls);

        // Call 12: hits CALL_LIMIT and stalls immediately despite unseen read.
        $this->round('twelfth-unseen');
        $receipt = ExplorationReceipt::of($this->sessions->stream('s'));
        self::assertSame(ExplorationReceipt::CALL_LIMIT, $receipt->calls);
        self::assertFalse($receipt->permitsExploration());
        $answer = $probe->afterStep(13);
        self::assertNotNull($answer);
        self::assertTrue($answer['stalled']);
        self::assertSame('pending', $answer['recovery']);
    }

    /** @return iterable<string, array{string}> */
    public static function structuredDiscoveryTools(): iterable
    {
        foreach ([
            'artifact_contract',
            'operation_contract',
            'entity_contract',
            'contract_search',
            'components_catalogue',
            'discover',
            'routes_list',
            'plugins_list',
            'capabilities',
            'house_start',
            'house_context',
        ] as $tool) {
            yield $tool => [$tool];
        }
    }

    #[DataProvider('structuredDiscoveryTools')]
    public function testStructuredDiscoveryToolsPermitBoundedExplorationAndDedupeCanonicalContent(string $tool): void
    {
        $this->round('', [
            'tool' => $tool,
            'result' => json_encode([
                'ok' => true,
                'b' => ['nested' => 1, 'timestamp' => '2026-01-01T00:00:00Z'],
                'a' => [['name' => 'item', 'seq' => 4, 'path' => 'src/A.php']],
                'cursor' => 'c1',
                'elapsed' => 12,
                'workspace' => 'w1',
            ], \JSON_THROW_ON_ERROR),
        ]);
        $first = ExplorationReceipt::of($this->sessions->stream('s'));
        self::assertTrue($first->permitsExploration());
        self::assertCount(1, $first->identities);

        // Same semantic payload with reordered keys and changed volatile metadata must dedupe.
        $this->round('', [
            'tool' => $tool,
            'result' => json_encode([
                'a' => [['name' => 'item', 'seq' => 99, 'path' => 'src/B.php', 'at' => '2026-02-02']],
                'b' => ['nested' => 1, 'generated_at' => '2026-02-02T00:00:00Z'],
                'ok' => true,
                'cursor' => 'c2',
                'offset' => 10,
                'next_offset' => 20,
                'session' => 's-other',
                'elapsed' => 99,
            ], \JSON_THROW_ON_ERROR),
        ]);
        $second = ExplorationReceipt::of($this->sessions->stream('s'));
        self::assertFalse($second->permitsExploration());
        self::assertSame([], $second->identities);
    }

    public function testStructuredDiscoveryReadsDeferPrematureStallUpToCallLimitAndExcludeEmptyReplayOrFailedReads(): void
    {
        $probe = new SessionProgressProbe($this->events, 's');
        $tools = [
            ['house_start', ['app' => 'demo']],
            ['house_context', ['routes' => ['/']]],
            ['plugins_list', ['plugins' => ['Blog']]],
            ['routes_list', ['routes' => ['/blog']]],
            ['capabilities', ['capabilities' => ['web']]],
            ['discover', ['operations' => ['posts:list']]],
            ['artifact_contract', ['artifact' => 'Post']],
            ['operation_contract', ['operation' => 'posts:list']],
            ['entity_contract', ['entity' => 'Post']],
            ['contract_search', ['matches' => ['Post']]],
            ['components_catalogue', ['components' => ['data-table']]],
        ];

        // 11 distinct structured discovery reads defer stall cleanly without triggering CALL_LIMIT.
        foreach ($tools as $index => [$tool, $payload]) {
            $this->round('', [
                'tool' => $tool,
                'result' => json_encode($payload, \JSON_THROW_ON_ERROR),
            ]);
            self::assertNull($probe->afterStep($index + 1), "step " . ($index + 1) . " ({$tool}) should defer stall");
        }

        // 12th call hits CALL_LIMIT even with unseen structured content.
        $this->round('', [
            'tool' => 'discover',
            'result' => json_encode(['operations' => ['posts:create']], \JSON_THROW_ON_ERROR),
        ]);
        $capped = $probe->afterStep(12);
        self::assertNotNull($capped);
        self::assertTrue($capped['stalled']);
        self::assertSame('pending', $capped['recovery']);
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function rejectedStructuredReads(): iterable
    {
        yield 'self-log agent_result' => [['tool' => 'agent_result', 'result' => '{"ok":true,"data":"replayed"}']];
        yield 'self-log agent_argument' => [['tool' => 'agent_argument', 'result' => '{"ok":true,"data":"replayed"}']];
        yield 'empty object payload' => [['tool' => 'plugins_list', 'result' => '{}']];
        yield 'empty list payload' => [['tool' => 'routes_list', 'result' => '[]']];
        yield 'ok true only payload' => [['tool' => 'plugins_list', 'result' => '{"ok":true}']];
        yield 'volatile-only payload with ok true' => [['tool' => 'house_context', 'result' => '{"ok":true,"path":"a","workspace":"w1","seq":1,"session":"s","cursor":"c","offset":0,"next_offset":1,"elapsed":2,"timestamp":3,"at":4,"generated_at":5}']];
        yield 'nested volatile-only map payload' => [['tool' => 'house_context', 'result' => '{"ok":true,"meta":{"cursor":"c1","elapsed":5,"nested":{"at":"2026-01-01"}}}']];
        yield 'nested volatile-only list payload' => [['tool' => 'discover', 'result' => '{"ok":true,"items":[{"timestamp":1},{"cursor":"c2"}]}']];
        yield 'inner ok false' => [['tool' => 'capabilities', 'result' => '{"ok":false,"capabilities":["web"]}']];
        yield 'inner ok integer zero' => [['tool' => 'capabilities', 'result' => '{"ok":0,"capabilities":["web"]}']];
        yield 'inner ok null' => [['tool' => 'capabilities', 'result' => '{"ok":null,"capabilities":["web"]}']];
        yield 'inner ok string false' => [['tool' => 'capabilities', 'result' => '{"ok":"false","capabilities":["web"]}']];
        yield 'envelope ok false' => [['tool' => 'discover', 'ok' => false, 'result' => '{"operations":["a"]}']];
        yield 'mutating read' => [['tool' => 'discover', 'mutating' => true, 'result' => '{"operations":["a"]}']];
        yield 'awaiting confirmation' => [['tool' => 'discover', 'awaitingConfirmation' => true, 'result' => '{"operations":["a"]}']];
    }

    /** @param array<string, mixed> $overrides */
    #[DataProvider('rejectedStructuredReads')]
    public function testExcludedEmptyOrFailedStructuredReadsNeverPermitExploration(array $overrides): void
    {
        $this->round('', $overrides);
        $receipt = ExplorationReceipt::of($this->sessions->stream('s'));
        self::assertFalse($receipt->permitsExploration());
        self::assertSame([], $receipt->identities);
    }

    public function testStructuredDiscoveryReadsCannotReopenRecoveryAfterAStall(): void
    {
        $probe = new SessionProgressProbe($this->events, 's');
        for ($step = 1; $step <= 4; ++$step) {
            $this->round('same');
            $answer = $probe->afterStep($step);
        }
        self::assertSame('pending', $answer['recovery']);

        $this->round('', ['tool' => 'routes_list', 'result' => '{"ok":true,"routes":["/blog"]}']);
        $receipt = ExplorationReceipt::of($this->sessions->stream('s'));
        self::assertTrue($receipt->recovering);
        self::assertFalse($receipt->permitsExploration());
        self::assertSame('pending', $probe->afterStep(5)['recovery']);
    }
}
