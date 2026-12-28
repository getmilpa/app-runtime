<?php

/**
 * This file is part of Milpa App Runtime — the application runtime of the Milpa PHP framework.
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
use Milpa\Agent\SessionEvent;
use Milpa\Agent\SessionStore;
use Milpa\Agent\Todo;
use Milpa\AppRuntime\Agent\ClosureVerdict;
use Milpa\AppRuntime\Agent\WhatAPromotionLands;
use Milpa\EventStore\Event;
use Milpa\EventStore\InMemoryEventStore;
use PHPUnit\Framework\TestCase;

/**
 * What a judge said of a class inside a trial counts once the bytes it judged are the ones the house holds (greenhouse
 * decisions/0673). Every fact here is one the house records: its run of the trial, with the digest of each file, and the
 * promotion, with the digest of what it carried.
 */
final class AVerificationMadeInATrialCountsOnceItsBytesLandTest extends TestCase
{
    private const FILE = 'src/Plugins/Rentals/Services/Ledger.php';
    private const PLUGIN = 'src/Plugins/Rentals/Rentals.php';
    private const SAYS = 'syntax, strict_types, class, namespace and static conformance; behavior unjudged';

    private InMemoryEventStore $events;
    private SessionStore $store;

    /** @var array<string, array<string, array{status: string, sha256: ?string}>> what each trial holds */
    private array $trials = [];

    protected function setUp(): void
    {
        $this->events = new InMemoryEventStore();
        $this->store = new SessionStore($this->events);
        $this->store->start('s', 'Keep a ledger.', AutonomyMode::Auto);
        $this->trials = [];
    }

    public function testTheVerificationOfAPromotedTrialIsCurrent(): void
    {
        $judged = $this->write('w1', 'one');
        $landed = $this->promote('w1');

        self::assertSame(
            ['state' => 'current', 'seq' => $judged, 'operation' => 'implement', 'promotedAt' => $landed, 'says' => self::SAYS],
            $this->verification(),
        );
        self::assertSame([], $this->lacks());
    }

    /** The whole of it: a record whose only debt was that verification closes, and the same record unpromoted does not. */
    public function testARecordThatLackedOnlyThatVerificationCloses(): void
    {
        $this->store->setTodo('s', new Todo('t1', 'Keep the ledger'));
        $this->store->completeTodo('s', 't1', new Evidence('e1', EvidenceKind::TestPassed, 'LedgerTest', 't1'));
        $this->write('w1', 'one');
        self::assertSame(['artifact Ledger has no current verification'], $this->verdict()['reasons'], 'control: nothing promoted it');

        $this->promote('w1');

        self::assertSame([true, []], [$this->verdict()['verified'], $this->verdict()['reasons']]);
    }

    /** It settles what the class owed. A session that kept no record of its own still owes what the house observes. */
    public function testItDoesNotCloseASessionThatKeptNoRecord(): void
    {
        foreach ([false, true] as $receipt) {
            $this->setUp();
            $this->write('w1', 'one');
            $this->promote('w1', receipt: $receipt);

            self::assertFalse($this->verdict()['verified']);
            self::assertSame([], $this->lacks());
            self::assertContains('no positive verification evidence recorded', $this->verdict()['reasons']);
        }
    }

    public function testATrialNobodyPromotedVerifiesNothing(): void
    {
        $this->write('w1', 'one');
        $this->write('w2', 'one', 'Other', 'src/Plugins/Rentals/Services/Other.php');
        $this->promote('w2');

        self::assertSame('in_a_trial', $this->verification()['state']);
        self::assertSame(['artifact Ledger has no current verification'], $this->lacks());
        self::assertSame([], $this->lacks('Other'), 'control: the promotion of another trial is only of that one');
    }

    public function testAPromotionOfOtherBytesVerifiesNothing(): void
    {
        $this->write('w1', 'one');
        $this->trials['w1'][self::FILE]['sha256'] = self::sha('altered');
        $landed = $this->promote('w1');

        self::assertSame(['superseded', $landed], [$this->verification()['state'], $this->verification()['changedAt']]);
        self::assertSame(['artifact Ledger has no current verification'], $this->lacks());
    }

    public function testAPromotionThatDoesNotNameItsBytesVerifiesNothing(): void
    {
        foreach ([null, '', 'diff:' . self::sha('nothing')] as $digest) {
            $this->setUp();
            $this->write('w1', 'one');
            $this->promote('w1', digest: ['diff_digest' => $digest]);

            self::assertSame('superseded', $this->verification()['state'], (string) json_encode($digest));
            self::assertSame(['artifact Ledger has no current verification'], $this->lacks());
        }
    }

    public function testAPromotionThatDidNotCarryTheFileVerifiesNothing(): void
    {
        $this->write('w1', 'one');
        $this->trials['w1'] = [self::PLUGIN => ['status' => 'added', 'sha256' => self::sha('plugin')]];
        $this->ran('w1', 'edit');
        $this->promote('w1');

        self::assertSame('superseded', $this->verification()['state']);
        self::assertSame(['artifact Ledger has no current verification'], $this->lacks());
    }

    public function testALaterChangeOfTheSameTrialTakesItBack(): void
    {
        $this->write('w1', 'one');
        $this->write('w1', 'two', says: null);
        $landed = $this->promote('w1');

        self::assertSame(['superseded', $landed], [$this->verification()['state'], $this->verification()['changedAt']]);
        self::assertSame(['artifact Ledger has no current verification'], $this->lacks());
    }

    public function testALaterPromotionWithNoVerificationTakesItBackAndAVerifiedOneRenewsIt(): void
    {
        $first = $this->write('w1', 'one');
        $this->promote('w1');
        $this->write('w2', 'two', says: null);
        $landed = $this->promote('w2');

        self::assertSame(['superseded', $first, $landed], [$this->verification()['state'], $this->verification()['seq'], $this->verification()['changedAt']]);
        self::assertSame(['artifact Ledger has no current verification'], $this->lacks());

        $second = $this->write('w3', 'three', tool: 'edit');
        $this->promote('w3');

        self::assertSame(['current', $second, 'edit'], [$this->verification()['state'], $this->verification()['seq'], $this->verification()['operation']]);
        self::assertSame([], $this->lacks());
    }

    /** A class is changed by calls about other classes too: scaffolding writes in the plugin that holds it. */
    public function testAChangeMadeByACallAboutAnotherClassTakesItBack(): void
    {
        $this->write('w1', 'one');
        $this->promote('w1');
        $this->trials['w2'][self::FILE] = ['status' => 'modified', 'sha256' => self::sha('merged')];
        $this->write('w2', 'other', 'Other', 'src/Plugins/Rentals/Services/Other.php');
        $landed = $this->promote('w2');

        self::assertSame(['superseded', $landed], [$this->verification()['state'], $this->verification()['changedAt']]);
        self::assertSame([], $this->lacks('Other'));
    }

    /** The same bytes brought by a trial whose own call judged nothing: the last change is the one nobody verified. */
    public function testTheSameBytesBroughtLaterByAnotherTrialAreNotTheOnesJudged(): void
    {
        $this->write('w1', 'one');
        $this->promote('w1');
        $this->write('w2', 'two', says: null);
        $this->promote('w2');
        $this->write('w3', 'one', says: null);
        $this->promote('w3');

        self::assertSame('superseded', $this->verification()['state']);
    }

    public function testAChangeLeftOpenInAnotherTrialTakesItBackUntilThatTrialIsDiscarded(): void
    {
        foreach (['fact', 'call'] as $door) {
            $this->setUp();
            $judged = $this->write('w1', 'one');
            $this->promote('w1');
            $open = $this->write('w2', 'two', says: null);

            self::assertSame(['superseded', $open - 1], [$this->verification()['state'], $this->verification()['changedAt']]);
            self::assertSame(['artifact Ledger has no current verification'], $this->lacks());

            $door === 'fact'
                ? $this->store->recordTrialDiscard('s', ['workspace' => 'w2'])
                : $this->store->recordToolCall('s', 'sandbox_discard', ['workspace' => 'w2'], '{"ok":true,"discarded":"w2"}', mutating: true);

            self::assertSame(['current', $judged], [$this->verification()['state'], $this->verification()['seq']], $door);
            self::assertSame([], $this->lacks());
        }
    }

    public function testADiscardTheHouseRefusedLeavesTheTrialOpen(): void
    {
        $this->write('w1', 'one');
        $this->promote('w1');
        $this->write('w2', 'two', says: null);
        $this->store->recordToolCall('s', 'sandbox_discard', ['workspace' => 'w2'], '{"ok":false,"discarded":"w2"}', mutating: true);

        self::assertSame('superseded', $this->verification()['state']);
    }

    /** A run whose report cannot be read says nothing of the trial: what it held before is still held. */
    public function testARunWithNoReportDoesNotCloseATrial(): void
    {
        $this->write('w1', 'one');
        $this->promote('w1');
        $open = $this->write('w2', 'two', says: null) - 1;
        $this->events->append(new Event(SessionStore::PREFIX . 's', SessionEvent::TrialRunRecorded->value, ['workspace' => 'w2', 'operation' => 'test'], $this->events->nextSeq()));

        self::assertSame(['superseded', $open], [$this->verification()['state'], $this->verification()['changedAt']]);
    }

    /** A trial that was open before the judge spoke holds an earlier change, not a later one. */
    public function testAChangeOpenSinceBeforeTheVerificationIsNotALaterOne(): void
    {
        $this->write('w2', 'two', says: null);
        $this->write('w1', 'one');
        $this->promote('w1');
        $this->ran('w2', 'edit');

        self::assertSame('current', $this->verification()['state']);
    }

    /** A refused write is rolled back: the trial holds what the house holds, and says so. */
    public function testARefusedChangeInATrialLeavesItCurrent(): void
    {
        $this->write('w1', 'one');
        $this->promote('w1');
        $this->ran('w2', 'edit');
        $this->store->recordToolCall('s', 'edit', ['class' => 'Ledger'], '{"ok":false,"ran_in_trial":true,"applied":false,"workspace":"w2"}', mutating: true, ok: false);
        $this->ran('w2', 'edit');
        $this->store->recordToolCall('s', 'edit', ['class' => 'Ledger'], 'refused: too many bytes', mutating: true, ok: false);

        self::assertSame('current', $this->verification()['state']);
        self::assertSame([], $this->lacks());
    }

    /** Outside a trial the record cannot prove that a failed call changed nothing. */
    public function testALaterCallTheHouseDidNotRecordInATrialTakesItBack(): void
    {
        $this->write('w1', 'one');
        $this->promote('w1');
        $asked = $this->store->recordToolCall('s', 'edit', ['class' => 'Ledger'], 'Confirm edit?', mutating: true, awaitingConfirmation: true);
        self::assertSame('current', $this->verification()['state'], 'control: a question is not a change');

        $later = $this->store->recordToolCall('s', 'edit', ['class' => 'Ledger'], '{"ok":false}', mutating: true, ok: false);

        self::assertGreaterThan($asked, $later);
        self::assertSame(['superseded', $later], [$this->verification()['state'], $this->verification()['changedAt']]);
    }

    public function testUndoingThePromotionTakesItBack(): void
    {
        $this->write('w1', 'one');
        $this->promote('w1');
        $this->store->recordToolCall('s', 'sandbox_undo', ['workspace' => 'w1'], '{"ok":false,"error":"the target moved"}', mutating: true);
        self::assertSame('current', $this->verification()['state'], 'control: an undo the house refused');

        $undone = $this->store->recordToolCall('s', 'sandbox_undo', ['workspace' => 'w1'], (string) json_encode(['ok' => true, 'undone' => [self::FILE]]), mutating: true);

        self::assertSame(['superseded', $undone], [$this->verification()['state'], $this->verification()['changedAt']]);
        self::assertSame(['artifact Ledger has no current verification'], $this->lacks());
    }

    /** The bytes are the house's to say: a result that speaks of a trial the house did not record has none. */
    public function testAResultWithNoRunRecordedByTheHouseVerifiesNothing(): void
    {
        $this->trials['w1'][self::FILE] = ['status' => 'added', 'sha256' => self::sha('one')];
        $this->store->recordToolCall('s', 'implement', ['class' => 'Ledger'], self::answer('w1', ['ok' => true, 'file' => self::FILE, 'verified' => self::SAYS]), mutating: true);
        $this->ran('w1', 'edit');
        $this->promote('w1');

        self::assertSame('in_a_trial', $this->verification()['state']);
        self::assertSame(['artifact Ledger has no current verification'], $this->lacks());

        $this->setUp();
        $this->write('w1', 'one', says: null);
        $this->store->recordToolCall('s', 'implement', ['class' => 'Ledger'], self::answer('w1', ['ok' => true, 'file' => self::FILE, 'verified' => self::SAYS]), mutating: true);
        $this->promote('w1');

        self::assertSame(['artifact Ledger has no current verification'], $this->lacks(), 'nor when the trial held those bytes from an earlier call');
    }

    /** Of two that say the same, the last one is said. */
    public function testTheLastJudgeIsTheOneSaid(): void
    {
        $this->write('w1', 'one');
        $second = $this->write('w1', 'one', tool: 'edit');
        $this->promote('w1');
        self::assertSame(['current', $second], [$this->verification()['state'], $this->verification()['seq']]);

        $this->write('w2', 'two', says: null);
        $this->promote('w2');
        self::assertSame(['superseded', $second], [$this->verification()['state'], $this->verification()['seq']]);
    }

    public function testAnAnswerThatDoesNotVerifyIsNotOne(): void
    {
        $file = ['file' => self::FILE];
        $answers = [
            'it failed' => self::answer('w1', ['ok' => false, 'verified' => self::SAYS] + $file),
            'it says nothing' => self::answer('w1', ['ok' => true, 'verified' => ' '] + $file),
            'it names no file' => self::answer('w1', ['ok' => true, 'verified' => self::SAYS]),
            'it names a file the trial does not hold' => self::answer('w1', ['ok' => true, 'verified' => self::SAYS, 'file' => 'src/Elsewhere.php']),
            'it speaks of another trial' => self::answer('w9', ['ok' => true, 'verified' => self::SAYS] + $file),
            'it is not an answer' => '{"ok":true',
        ];
        foreach ($answers as $why => $answer) {
            $this->setUp();
            $this->trials['w1'][self::FILE] = ['status' => 'added', 'sha256' => self::sha('one')];
            $this->ran('w1', 'implement');
            $this->store->recordToolCall('s', 'implement', ['class' => 'Ledger'], $answer, mutating: true);
            $this->promote('w1');

            self::assertSame(['artifact Ledger has no current verification'], $this->lacks(), $why);
        }
    }

    public function testWhatMakeVerifiedIsWhatItCreated(): void
    {
        $judged = $this->scaffold('w1', ['ok' => true, 'output' => 'PASS']);
        $this->trials['w1'][self::PLUGIN]['sha256'] = self::sha('merged again');
        $this->ran('w1', 'make');
        $this->store->recordToolCall('s', 'make', ['name' => 'Other'], self::answer('w1', ['ok' => true, 'files' => [], 'verify' => null]), mutating: true);
        $landed = $this->promote('w1');

        self::assertSame(['state' => 'current', 'seq' => $judged, 'operation' => 'make', 'promotedAt' => $landed], $this->verification());
        self::assertSame([], $this->lacks());

        $this->write('w2', 'two', says: null);
        $this->promote('w2');

        self::assertSame('superseded', $this->verification()['state']);
    }

    public function testMakeVerifiesNothingWhenItsJudgeDidNotSayYes(): void
    {
        foreach ([null, ['ok' => false], ['ok' => 'yes'], ['output' => 'PASS']] as $verify) {
            $this->setUp();
            $this->scaffold('w1', $verify);
            $this->promote('w1');

            self::assertSame(['artifact Ledger has no current verification'], $this->lacks(), (string) json_encode($verify));
        }
        $this->setUp();
        $this->scaffold('w1', ['ok' => true], 'merged');
        $this->promote('w1');
        self::assertSame(['artifact Ledger has no current verification'], $this->lacks(), 'it created nothing');
        $this->setUp();
        $this->scaffold('w1', ['ok' => true], also: 'src/Plugins/Rentals/Enums/Missing.php');
        $this->write('w1', 'scaffold', says: null);
        $this->promote('w1');
        self::assertSame(['artifact Ledger has no current verification'], $this->lacks(), 'it says it created a file the trial does not hold');
    }

    /** One file can be asked for by two names, and by the scaffold that created it: what was judged is the file. */
    public function testAFileJudgedUnderAnotherNameIsJudged(): void
    {
        $this->scaffold('w1', null);
        $this->write('w1', 'one', 'App\\Plugins\\Rentals\\Services\\Ledger');
        $this->promote('w1');
        $judged = $this->write('w2', 'two', 'App\\Plugins\\Rentals\\Services\\Ledger');
        self::assertSame(['artifact Ledger has no current verification'], $this->lacks(), 'control: the last change is still in its trial');
        $this->promote('w2');

        foreach (['Ledger', 'App\\Plugins\\Rentals\\Services\\Ledger'] as $name) {
            self::assertSame(['current', $judged], [$this->verification($name)['state'], $this->verification($name)['seq']], $name);
            self::assertSame([], $this->lacks($name));
        }

        $this->write('w3', 'three', says: null);
        $landed = $this->promote('w3');

        foreach (['Ledger', 'App\\Plugins\\Rentals\\Services\\Ledger'] as $name) {
            self::assertSame(['superseded', $landed], [$this->verification($name)['state'], $this->verification($name)['changedAt']], $name);
        }
    }

    /** Written straight in the house, whatever name it was asked by: the record has no digest of what it left. */
    public function testAClassWrittenInTheHouseOutsideATrialTakesItBack(): void
    {
        foreach (['{"ok":true}', 'written', self::answer('w7', ['ok' => true])] as $answer) {
            $this->setUp();
            $this->write('w1', 'one');
            $this->promote('w1');
            $this->store->recordToolCall('s', 'make', ['name' => 'Other'], '{"ok":false}', mutating: true);
            $this->store->recordToolCall('s', 'make', ['name' => 'Other'], 'Confirm make?', mutating: true, awaitingConfirmation: true);
            $this->store->recordToolCall('s', 'plan', ['name' => 'Other'], '{"ok":true}', mutating: true);
            $this->store->recordToolCall('s', 'make', ['name' => 'Other'], '{"ok":true}');
            self::assertSame('current', $this->verification()['state'], 'control: none of these wrote a class');

            $written = $this->store->recordToolCall('s', 'make', ['name' => 'Other'], $answer, mutating: true);

            self::assertSame(['superseded', $written], [$this->verification()['state'], $this->verification()['changedAt']], $answer);
        }
    }

    /** The last judge is the one that counts, wherever it spoke. */
    public function testAJudgeOfTheHouseAndOneOfATrialAreReadInOrder(): void
    {
        $this->store->recordToolCall('s', 'validate', ['target' => 'Ledger'], '{"ok":false,"checks":["static"]}', ok: false);
        self::assertSame(['judge validate recorded red for Ledger'], $this->lacks());

        $judged = $this->write('w1', 'one');
        $this->promote('w1');
        self::assertSame([[], $judged], [$this->lacks(), $this->verification()['seq']]);

        $red = $this->store->recordToolCall('s', 'validate', ['target' => 'Ledger'], '{"ok":false,"checks":["static"]}', ok: false);
        self::assertSame([['judge validate recorded red for Ledger'], $red], [$this->lacks(), $this->verification()['seq']]);
    }

    /** An artifact whose every mutating attempt stayed inside discarded trials never reached the house and stops holding closure. */
    public function testAnArtifactWrittenOnlyInADiscardedTrialDoesNotHoldClosure(): void
    {
        foreach (['fact', 'call'] as $door) {
            $this->setUp();
            $this->store->setTodo('s', new Todo('t1', 'Keep the ledger'));
            $this->store->completeTodo('s', 't1', new Evidence('e1', EvidenceKind::TestPassed, 'LedgerTest', 't1'));
            $this->write('w1', 'abandoned', 'AbandonedInterface', 'src/Plugins/Rentals/Services/AbandonedInterface.php');

            // Control 1: while the trial is open (or a discard failed), the artifact still holds closure.
            self::assertSame(['artifact AbandonedInterface has no current verification'], $this->verdict()['reasons']);
            $this->store->recordToolCall('s', 'sandbox_discard', ['workspace' => 'w1'], '{"ok":false,"discarded":"w1"}', mutating: true);
            self::assertSame(['artifact AbandonedInterface has no current verification'], $this->verdict()['reasons']);

            $door === 'fact'
                ? $this->store->recordTrialDiscard('s', ['workspace' => 'w1'])
                : $this->store->recordToolCall('s', 'sandbox_discard', ['workspace' => 'w1'], '{"ok":true,"discarded":"w1"}', mutating: true);

            self::assertSame([true, []], [$this->verdict()['verified'], $this->verdict()['reasons']], $door);
        }

        // Control 2: discarding a trial supplies no positive verification evidence on its own.
        $this->setUp();
        $this->write('w1', 'abandoned', 'AbandonedInterface', 'src/Plugins/Rentals/Services/AbandonedInterface.php');
        $this->store->recordTrialDiscard('s', ['workspace' => 'w1']);
        self::assertFalse($this->verdict()['verified']);
        self::assertSame(['no positive verification evidence recorded'], $this->verdict()['reasons']);

        // Control 3: if a second open trial also touched the artifact, discarding only the first still holds closure.
        $this->setUp();
        $this->store->setTodo('s', new Todo('t1', 'Keep the ledger'));
        $this->store->completeTodo('s', 't1', new Evidence('e1', EvidenceKind::TestPassed, 'LedgerTest', 't1'));
        $this->write('w1', 'one', 'AbandonedInterface', 'src/Plugins/Rentals/Services/AbandonedInterface.php');
        $this->write('w2', 'two', 'AbandonedInterface', 'src/Plugins/Rentals/Services/AbandonedInterface.php');
        $this->store->recordTrialDiscard('s', ['workspace' => 'w1']);
        self::assertSame(['artifact AbandonedInterface has no current verification'], $this->verdict()['reasons']);

        // Control 4: a direct write outside any trial still holds closure even after a trial for the same name is discarded.
        $this->setUp();
        $this->store->setTodo('s', new Todo('t1', 'Keep the ledger'));
        $this->store->completeTodo('s', 't1', new Evidence('e1', EvidenceKind::TestPassed, 'LedgerTest', 't1'));
        $this->write('w1', 'one', 'AbandonedInterface', 'src/Plugins/Rentals/Services/AbandonedInterface.php');
        $this->store->recordTrialDiscard('s', ['workspace' => 'w1']);
        $this->store->recordToolCall('s', 'edit', ['class' => 'AbandonedInterface'], '{"ok":false}', ok: false, mutating: true);
        self::assertSame(['artifact AbandonedInterface has no current verification'], $this->verdict()['reasons']);

        // Control 5: a reused workspace ID reopened after a discard, or a pre-run stray discard, still holds closure.
        $this->setUp();
        $this->store->setTodo('s', new Todo('t1', 'Keep the ledger'));
        $this->store->completeTodo('s', 't1', new Evidence('e1', EvidenceKind::TestPassed, 'LedgerTest', 't1'));
        $this->write('w1', 'first', 'FirstArtifact', 'src/Plugins/Rentals/Services/FirstArtifact.php');
        $this->store->recordTrialDiscard('s', ['workspace' => 'w1']);
        $this->write('w1', 'reopened', 'ReopenedArtifact', 'src/Plugins/Rentals/Services/ReopenedArtifact.php');
        self::assertContains('artifact ReopenedArtifact has no current verification', $this->verdict()['reasons']);

        $this->setUp();
        $this->store->setTodo('s', new Todo('t1', 'Keep the ledger'));
        $this->store->completeTodo('s', 't1', new Evidence('e1', EvidenceKind::TestPassed, 'LedgerTest', 't1'));
        $this->store->recordTrialDiscard('s', ['workspace' => 'w9']);
        $this->write('w9', 'after-stray-discard', 'FreshArtifact', 'src/Plugins/Rentals/Services/FreshArtifact.php');
        self::assertSame(['artifact FreshArtifact has no current verification'], $this->verdict()['reasons']);

        // Control 6: an orphaned TrialRunRecorded closed by TrialDiscarded never leaks confinement to a later direct house write.
        $this->setUp();
        $this->store->setTodo('s', new Todo('t1', 'Keep the ledger'));
        $this->store->completeTodo('s', 't1', new Evidence('e1', EvidenceKind::TestPassed, 'LedgerTest', 't1'));
        $this->trials['w1']['src/Plugins/Rentals/Services/DirectArtifact.php'] = ['status' => 'added', 'sha256' => self::sha('orphan')];
        $this->ran('w1', 'implement');
        $this->store->recordTrialDiscard('s', ['workspace' => 'w1']);
        $this->store->recordToolCall('s', 'edit', ['class' => 'DirectArtifact'], '{"ok":true}', mutating: true);
        self::assertSame(['artifact DirectArtifact has no current verification'], $this->verdict()['reasons']);

        // Control 7: promoted trials (whether via TrialPromoted or call-only sandbox_promote) still hold closure even if later discarded.
        $this->setUp();
        $this->store->setTodo('s', new Todo('t1', 'Keep the ledger'));
        $this->store->completeTodo('s', 't1', new Evidence('e1', EvidenceKind::TestPassed, 'LedgerTest', 't1'));
        $this->write('w1', 'unjudged', 'UnjudgedPromoted', 'src/Plugins/Rentals/Services/UnjudgedPromoted.php', says: null);
        $this->promote('w1');
        $this->store->recordTrialDiscard('s', ['workspace' => 'w1']);
        self::assertSame(['artifact UnjudgedPromoted has no current verification'], $this->verdict()['reasons']);

        $this->setUp();
        $this->store->setTodo('s', new Todo('t1', 'Keep the ledger'));
        $this->store->completeTodo('s', 't1', new Evidence('e1', EvidenceKind::TestPassed, 'LedgerTest', 't1'));
        $this->write('w1', 'call-promoted', 'CallPromoted', 'src/Plugins/Rentals/Services/CallPromoted.php', says: null);
        $this->store->recordToolCall('s', 'sandbox_promote', ['workspace' => 'w1'], (string) json_encode([
            'ok' => true,
            'promoted' => ['src/Plugins/Rentals/Services/CallPromoted.php'],
            'evidence' => ['predicate' => 'promoted', 'from' => ['workspace' => 'w1']],
        ]), mutating: true);
        $this->store->recordTrialDiscard('s', ['workspace' => 'w1']);
        self::assertSame(['artifact CallPromoted has no current verification'], $this->verdict()['reasons']);

        // Control 8: awaitingConfirmation or ok-less sandbox_discard never counts as discarded, and a red judge still holds closure.
        $this->setUp();
        $this->store->setTodo('s', new Todo('t1', 'Keep the ledger'));
        $this->store->completeTodo('s', 't1', new Evidence('e1', EvidenceKind::TestPassed, 'LedgerTest', 't1'));
        $this->write('w1', 'pending', 'PendingDiscard', 'src/Plugins/Rentals/Services/PendingDiscard.php');
        $this->store->recordToolCall('s', 'sandbox_discard', ['workspace' => 'w1'], '{"ok":true,"discarded":"w1"}', mutating: true, awaitingConfirmation: true);
        $this->store->recordToolCall('s', 'sandbox_discard', ['workspace' => 'w1'], '{"discarded":"w1"}', mutating: true);
        self::assertSame(['artifact PendingDiscard has no current verification'], $this->verdict()['reasons']);

        $this->store->recordToolCall('s', 'validate', ['target' => 'PendingDiscard'], '{"ok":false,"checks":["static"]}', ok: false);
        $this->store->recordTrialDiscard('s', ['workspace' => 'w1']);
        self::assertSame(['judge validate recorded red for PendingDiscard'], $this->verdict()['reasons']);

        // Control 9: a failed mutating write confined to a discarded trial stops holding closure once discarded.
        $this->setUp();
        $this->store->setTodo('s', new Todo('t1', 'Keep the ledger'));
        $this->store->completeTodo('s', 't1', new Evidence('e1', EvidenceKind::TestPassed, 'LedgerTest', 't1'));
        $this->trials['w1']['src/Plugins/Rentals/Services/FailedInTrial.php'] = ['status' => 'added', 'sha256' => self::sha('bad')];
        $this->ran('w1', 'implement');
        $this->store->recordToolCall('s', 'implement', ['class' => 'FailedInTrial'], self::answer('w1', ['ok' => false]), ok: false, mutating: true);
        self::assertSame(['artifact FailedInTrial has no current verification'], $this->verdict()['reasons']);
        $this->store->recordTrialDiscard('s', ['workspace' => 'w1']);
        self::assertSame([true, []], [$this->verdict()['verified'], $this->verdict()['reasons']]);
    }

    private static function sha(string $bytes): string
    {
        return hash('sha256', $bytes);
    }

    /** @param array<string, mixed> $output */
    private static function answer(string $workspace, array $output): string
    {
        return (string) json_encode(['ran_in_trial' => true, 'applied' => false, 'workspace' => $workspace, 'output' => $output]);
    }

    /** The house runs an operation in a trial and records what the trial holds after it. */
    private function ran(string $workspace, string $operation): void
    {
        $this->store->recordTrialRun('s', ['workspace' => $workspace, 'operation' => $operation, 'exit' => 0, 'report' => $this->trials[$workspace] ?? []]);
    }

    private function write(string $workspace, string $bytes, string $class = 'Ledger', string $file = self::FILE, ?string $says = self::SAYS, string $tool = 'implement'): int
    {
        $this->trials[$workspace][$file] = ['status' => 'added', 'sha256' => self::sha($bytes)];
        $this->ran($workspace, $tool);

        return $this->store->recordToolCall('s', $tool, ['class' => $class], self::answer($workspace, ['ok' => true, 'file' => $file] + ($says === null ? [] : ['verified' => $says])), mutating: true);
    }

    /** @param array<string, mixed>|null $verify */
    private function scaffold(string $workspace, ?array $verify, string $action = 'created', ?string $also = null): int
    {
        $this->trials[$workspace] = [
            self::PLUGIN => ['status' => 'modified', 'sha256' => self::sha('merged')],
            self::FILE => ['status' => 'added', 'sha256' => self::sha('scaffold')],
        ];
        $this->ran($workspace, 'make');
        $copy = "/house/var/trials/{$workspace}/copy/";

        return $this->store->recordToolCall('s', 'make', ['what' => 'entity', 'name' => 'Ledger'], self::answer($workspace, [
            'ok' => true,
            'files' => [['path' => $copy . self::FILE, 'action' => $action], ['path' => $copy . self::PLUGIN, 'action' => 'merged'],
                ...($also === null ? [] : [['path' => $copy . $also, 'action' => 'created']])],
            'verify' => $verify,
        ]), mutating: true);
    }

    /** @param array{diff_digest?: ?string} $digest */
    private function promote(string $workspace, array $digest = [], bool $receipt = false): int
    {
        $held = $this->trials[$workspace];
        unset($this->trials[$workspace]);
        $this->store->recordTrialPromotion('s', $digest + [
            'workspace' => $workspace,
            'paths' => array_keys($held),
            'diff_digest' => WhatAPromotionLands::digestOf($held),
            'by' => 'agent',
        ]);
        $stream = $this->store->stream('s');
        $landed = $stream[array_key_last($stream)]->seq;
        if ($receipt) {
            $this->store->recordToolCall('s', 'sandbox_promote', ['workspace' => $workspace], (string) json_encode([
                'ok' => true,
                'promoted' => array_keys($held),
                'evidence' => ['predicate' => 'promoted', 'subject' => $workspace, 'environment' => ['kind' => 'house'], 'from' => ['kind' => 'trial', 'workspace' => $workspace], 'paths' => array_keys($held)],
            ]), mutating: true);
        }

        return $landed;
    }

    /** @return array<string, mixed> */
    private function verdict(): array
    {
        $session = $this->store->load('s');
        self::assertNotNull($session);

        return ClosureVerdict::derive($session, $this->store->facts('s'), $this->store->stream('s'));
    }

    /** @return array<string, mixed> what the verdict says a judge said of the class */
    private function verification(string $class = 'Ledger'): array
    {
        return $this->row($class)['verification'];
    }

    /** @return list<string> */
    private function lacks(string $class = 'Ledger'): array
    {
        return $this->row($class)['missing'];
    }

    /** @return array<string, mixed> */
    private function row(string $class): array
    {
        foreach ($this->verdict()['objectives'] ?? [] as $row) {
            if ($row['objective'] === $class) {
                return $row;
            }
        }
        self::fail("no objective {$class}");
    }
}
