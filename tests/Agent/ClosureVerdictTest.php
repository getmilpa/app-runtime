<?php

/**
 * This file is part of the Milpa framework.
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
use Milpa\Agent\Evidence;
use Milpa\Agent\SessionStore;
use Milpa\Agent\Todo;
use Milpa\Agent\TodoStatus;
use Milpa\AppRuntime\Agent\ClosureVerdict;
use Milpa\AppRuntime\Tests\Support\LegacyTodoWriter;
use Milpa\EventStore\InMemoryEventStore;
use PHPUnit\Framework\TestCase;

/**
 * The closure verdict: a final answer cannot claim a completion the ledger does not back.
 *
 * Measured debt (greenhouse evidence/0442): a run ended saying «listo» while the behavioral test
 * was recorded red and todos were open. Everything here derives from RECORDED facts — nothing
 * re-scans, re-runs or asks a model — so the verdict is deterministic for a given stream.
 *
 * @internal
 */
final class ClosureVerdictTest extends TestCase
{
    private SessionStore $store;

    private InMemoryEventStore $eventos;

    protected function setUp(): void
    {
        $this->eventos = new InMemoryEventStore();
        $this->store = new SessionStore($this->eventos);
        $this->store->start('s', 'build the Tareas plugin', AutonomyMode::Auto);
    }

    public function testARedRecordedJudgeAndOpenTodosYieldUnverifiedWithNamedReasons(): void
    {
        $this->store->setTodo('s', new Todo('t1', 'write TareasService', TodoStatus::Pending));
        // The judge's verdict as the stream records it: a producer-declared verification shape
        // whose own `ok` is false — the red is a FACT of the call, not an inference.
        $this->store->recordToolCall(
            's',
            'validate',
            ['target' => 'TareasService'],
            (string) json_encode(['ok' => false, 'checks' => ['behavior' => false]]),
        );

        $sesion = $this->store->load('s');
        self::assertNotNull($sesion);
        $closure = ClosureVerdict::derive($sesion, $this->store->facts('s'));

        self::assertFalse($closure['verified']);
        self::assertContains('1 todo open', $closure['reasons']);
        self::assertContains('judge validate recorded red for TareasService', $closure['reasons']);
    }

    public function testADoneWithoutEvidenceIsNamedNotHidden(): void
    {
        // A bare done is HISTORY now (greenhouse decisions/0183): the door refuses to write one, so
        // the stream this verdict must keep naming is simulated raw — old streams exist.
        LegacyTodoWriter::write($this->eventos, 's', new Todo('t1', 'ship it', TodoStatus::Done));

        $sesion = $this->store->load('s');
        self::assertNotNull($sesion);
        $closure = ClosureVerdict::derive($sesion, $this->store->facts('s'));

        self::assertFalse($closure['verified']);
        self::assertContains('todo t1 done without evidence', $closure['reasons']);
    }

    public function testASessionWhoseDonesCarryEvidenceAndNothingOpenVerifiesTrue(): void
    {
        $this->store->setTodo('s', new Todo('t1', 'ship it', TodoStatus::Pending));
        $this->store->completeTodo('s', 't1', Evidence::testPassed('e1', 'vendor/bin/phpunit --filter TareasServiceTest', 't1'));

        $sesion = $this->store->load('s');
        self::assertNotNull($sesion);
        $closure = ClosureVerdict::derive($sesion, $this->store->facts('s'));

        self::assertTrue($closure['verified']);
        self::assertSame([], $closure['reasons'], 'a clean ledger produces no reasons, not empty prose');
    }

    public function testReasonsAreBoundedTheRestIsCounted(): void
    {
        for ($i = 1; $i <= 20; ++$i) {
            LegacyTodoWriter::write($this->eventos, 's', new Todo("t{$i}", 'unevidenced work', TodoStatus::Done));
        }

        $sesion = $this->store->load('s');
        self::assertNotNull($sesion);
        $closure = ClosureVerdict::derive($sesion, $this->store->facts('s'));

        self::assertFalse($closure['verified']);
        self::assertCount(16, $closure['reasons'], 'bounded: facts are named up to the cap');
        self::assertMatchesRegularExpression(
            '/and \d+ more recorded facts/',
            $closure['reasons'][15],
            'what is not named is counted, never dropped in silence',
        );
    }

    public function testRecordAppendsExactlyOneEventAndTheSessionStillFolds(): void
    {
        $closure = ['verified' => false, 'reasons' => ['1 todo open']];

        ClosureVerdict::record($this->eventos, 's', $closure);

        $delCierre = array_values(array_filter(
            $this->eventos->replay(SessionStore::PREFIX . 's'),
            static fn (object $evento): bool => $evento->type === ClosureVerdict::EVENT,
        ));
        self::assertCount(1, $delCierre, 'one final answer, one closure event');
        self::assertSame($closure, $delCierre[0]->payload);

        // The reducer ignores what it does not know: the verdict rides the stream without
        // toppling the fold — an old reader keeps loading the session untouched.
        $sesion = $this->store->load('s');
        self::assertNotNull($sesion);
        self::assertSame('build the Tareas plugin', $sesion->goal);
    }

    public function testEmptyLedgerAndScaffoldDoNotSupplyPositiveEvidence(): void
    {
        $session = $this->store->load('s');
        self::assertFalse(ClosureVerdict::derive($session, $this->store->facts('s'))['verified']);
        $this->store->recordToolCall('s', 'make', ['name' => 'Counter'], '{"ok":true}', mutating: true);
        $session = $this->store->load('s');
        $closure = ClosureVerdict::derive($session, $this->store->facts('s'));
        self::assertFalse($closure['verified']);
        self::assertContains('artifact Counter has no current verification', $closure['reasons']);
    }

    public function testCurrentPositiveJudgeSurvivesReadsButNotALaterMutation(): void
    {
        $this->store->recordToolCall('s', 'make', ['name' => 'Counter'], '{"ok":true}', mutating: true);
        $this->store->recordToolCall('s', 'validate', ['target' => 'Counter'], '{"ok":true,"checks":{"behavior":true}}');
        $this->store->recordToolCall('s', 'source_read', ['target' => 'UnrelatedSdk'], '{"ok":true}');
        $session = $this->store->load('s');
        $closure = ClosureVerdict::derive($session, $this->store->facts('s'));
        self::assertTrue($closure['verified']);
        self::assertSame('recorded_work', $closure['scope']);

        // Even a failed write cannot prove that the former verification survived.
        $this->store->recordToolCall('s', 'edit', ['class' => 'Counter'], '{"ok":false}', ok: false, mutating: true);
        $session = $this->store->load('s');
        self::assertFalse(ClosureVerdict::derive($session, $this->store->facts('s'))['verified']);

        $this->store->recordToolCall('s', 'validate', ['target' => 'Counter'], '{"ok":true,"checks":{"behavior":true}}');
        $session = $this->store->load('s');
        self::assertTrue(ClosureVerdict::derive($session, $this->store->facts('s'))['verified']);
    }

    public function testOneVerifiedArtifactCannotHideAnUnverifiedMutation(): void
    {
        $this->store->recordToolCall('s', 'validate', ['target' => 'Counter'], '{"ok":true,"checks":{"behavior":true}}');
        $this->store->recordToolCall('s', 'make', ['name' => 'Other'], '{"ok":true}', mutating: true);
        $session = $this->store->load('s');
        self::assertFalse(ClosureVerdict::derive($session, $this->store->facts('s'))['verified']);
    }

    public function testFailedZeroEffectMakeAttemptsDoNotCreateArtifactObligations(): void
    {
        $this->store->setTodo('s', new Todo('t1', 'Ship verified work', TodoStatus::Pending));
        $this->store->completeTodo('s', 't1', Evidence::testPassed('e1', 'TareasServiceTest', 't1'));

        // Direct validation error returning zero files, boot-witness unwritten refusal, and trial zero-effect failure.
        $this->store->recordToolCall('s', 'make', ['what' => 'controller', 'name' => 'GhostController'], (string) json_encode([
            'ok' => false, 'files' => [], 'verify' => null, 'guidance' => null, 'error' => 'missing returns',
        ]), ok: false, mutating: true);
        $this->store->recordToolCall('s', 'make', ['what' => 'entity', 'name' => 'RefusedEntity'], (string) json_encode([
            'ok' => false,
            'files' => [['path' => 'src/Plugins/Tareas/Entities/RefusedEntity.php', 'action' => 'unwritten']],
            'verify' => null,
            'error' => 'house did not boot',
        ]), ok: true, mutating: true);
        $emptyObs = $this->store->recordEffectObservation('s', 'make', ['what' => 'service', 'name' => 'TrialGhost'], new EffectObservation('app-runtime/file-effects/v1', true));
        $this->store->recordToolCall('s', 'make', ['what' => 'service', 'name' => 'TrialGhost'], (string) json_encode([
            'ok' => false, 'ran_in_trial' => true, 'applied' => false, 'workspace' => 'w1', 'files' => [], 'verify' => null, 'error' => 'invalid input',
        ]), ok: false, mutating: true, effectObservationSeq: $emptyObs);

        $session = $this->store->load('s');
        self::assertNotNull($session);
        $withStream = ClosureVerdict::derive($session, $this->store->facts('s'), $this->store->stream('s'));
        self::assertTrue($withStream['verified'], implode('; ', $withStream['reasons']));
        self::assertSame([], $withStream['reasons']);

        // Negative control: without the stream, EffectObservation and complete payload cannot be verified -> fail closed.
        $withoutStream = ClosureVerdict::derive($session, $this->store->facts('s'));
        self::assertFalse($withoutStream['verified']);
        self::assertContains('artifact GhostController has no current verification', $withoutStream['reasons']);
        self::assertContains('artifact RefusedEntity has no current verification', $withoutStream['reasons']);
        self::assertContains('artifact TrialGhost has no current verification', $withoutStream['reasons']);
    }

    public function testFailedMakeWithWrittenFilesOrRedVerifyStillHoldsClosure(): void
    {
        $this->store->setTodo('s', new Todo('t1', 'Ship verified work', TodoStatus::Pending));
        $this->store->completeTodo('s', 't1', Evidence::testPassed('e1', 'TareasServiceTest', 't1'));

        // Negative control 1: incomplete make that left created files on disk still requires verification.
        $this->store->recordToolCall('s', 'make', ['what' => 'entity', 'name' => 'UnwiredEntity'], (string) json_encode([
            'ok' => false,
            'incomplete' => true,
            'files' => [['path' => 'src/Plugins/Tareas/Entities/UnwiredEntity.php', 'action' => 'created']],
            'verify' => null,
        ]), ok: false, mutating: true);

        $session = $this->store->load('s');
        self::assertNotNull($session);
        $incomplete = ClosureVerdict::derive($session, $this->store->facts('s'), $this->store->stream('s'));
        self::assertFalse($incomplete['verified']);
        self::assertContains('artifact UnwiredEntity has no current verification', $incomplete['reasons']);

        // Negative control 2: failed make with non-empty or unknown observed file mutation still holds closure.
        $mutatedObs = $this->store->recordEffectObservation('s', 'make', ['what' => 'service', 'name' => 'MutatedGhost'], new EffectObservation('app-runtime/file-effects/v1', true, [hash('sha256', 'file-changed')]));
        $this->store->recordToolCall('s', 'make', ['what' => 'service', 'name' => 'MutatedGhost'], (string) json_encode([
            'ok' => false, 'files' => [], 'verify' => null,
        ]), ok: false, mutating: true, effectObservationSeq: $mutatedObs);
        $unknownObs = $this->store->recordEffectObservation('s', 'make', ['what' => 'service', 'name' => 'UnknownObsGhost'], new EffectObservation('app-runtime/file-effects/v1', false));
        $this->store->recordToolCall('s', 'make', ['what' => 'service', 'name' => 'UnknownObsGhost'], (string) json_encode([
            'ok' => false, 'files' => [], 'verify' => null,
        ]), ok: false, mutating: true, effectObservationSeq: $unknownObs);
        $afterObs = ClosureVerdict::derive($session, $this->store->facts('s'), $this->store->stream('s'));
        self::assertContains('artifact MutatedGhost has no current verification', $afterObs['reasons']);
        self::assertContains('artifact UnknownObsGhost has no current verification', $afterObs['reasons']);

        // Negative control 3: red verification on make still fails closure with its judge reason.
        $this->store->recordToolCall('s', 'make', ['what' => 'service', 'name' => 'BrokenService'], (string) json_encode([
            'ok' => false,
            'files' => [['path' => 'src/Plugins/Tareas/Services/BrokenService.php', 'action' => 'rolled-back']],
            'verify' => ['ok' => false, 'output' => 'syntax error'],
        ]), ok: false, mutating: true);
        $afterRed = ClosureVerdict::derive($session, $this->store->facts('s'), $this->store->stream('s'));
        self::assertContains('judge make recorded red for BrokenService', $afterRed['reasons']);
    }

    /**
     * Every ambiguous, truncated, malformed, or write-signaling failed `make` payload fails closed.
     *
     * @return iterable<string, array{string, ?int}>
     */
    public static function ambiguousFailedMakePayloads(): iterable
    {
        yield 'empty payload' => ['', null];
        yield 'plain-text crash' => ['Fatal error: Allowed memory size exhausted', null];
        yield 'truncated json payload' => ['{"ok":false,"files":[]}', 1024];
        yield 'missing files key' => [(string) json_encode(['ok' => false, 'error' => 'failed']), null];
        yield 'non-array files key' => [(string) json_encode(['ok' => false, 'files' => 'none']), null];
        yield 'unknown file action' => [(string) json_encode(['ok' => false, 'files' => [['path' => 'a.php', 'action' => 'modified']]]), null];
        yield 'non-empty top-level changed' => [(string) json_encode(['ok' => false, 'files' => [], 'changed' => ['a.php' => 'added']]), null];
        yield 'non-array top-level changed' => [(string) json_encode(['ok' => false, 'files' => [], 'changed' => true]), null];
        yield 'non-empty output.changed' => [(string) json_encode(['ok' => false, 'output' => ['files' => [], 'changed' => ['a.php' => 'added']]]), null];
        yield 'non-empty workspace_changed' => [(string) json_encode(['ok' => false, 'files' => [], 'workspace_changed' => ['a.php' => 'added']]), null];
        yield 'non-empty artifacts' => [(string) json_encode(['ok' => false, 'files' => [], 'artifacts' => ['src/A.php']]), null];
        yield 'non-empty output.artifacts' => [(string) json_encode(['ok' => false, 'output' => ['files' => [], 'artifacts' => ['src/A.php']]]), null];
        yield 'non-array output' => [(string) json_encode(['ok' => false, 'files' => [], 'output' => 'raw failure']), null];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('ambiguousFailedMakePayloads')]
    public function testAmbiguousOrPartialFailedMakePayloadsFailClosed(string $payload, ?int $resultChars): void
    {
        $this->store->setTodo('s', new Todo('t1', 'Ship verified work', TodoStatus::Pending));
        $this->store->completeTodo('s', 't1', Evidence::testPassed('e1', 'TareasServiceTest', 't1'));

        $this->store->recordToolCall('s', 'make', ['what' => 'service', 'name' => 'AmbiguousService'], $payload, ok: false, mutating: true, resultChars: $resultChars);

        $session = $this->store->load('s');
        self::assertNotNull($session);
        $verdict = ClosureVerdict::derive($session, $this->store->facts('s'), $this->store->stream('s'));
        self::assertFalse($verdict['verified']);
        self::assertContains('artifact AmbiguousService has no current verification', $verdict['reasons']);
    }
}
