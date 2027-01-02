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

use Milpa\AppRuntime\Agent\TrialInputAttempt;
use Milpa\AppRuntime\Agent\TrialStagingRefusal;
use Milpa\AppRuntime\Agent\TrialStagingState;
use Milpa\AppRuntime\Agent\TrialStagingStep;
use Milpa\AppRuntime\Agent\TrialWorkspace;
use Milpa\AppRuntime\Tests\Fixtures\TrialAuthoringHouse;
use Milpa\DevTools\Operations\ImplementHandler;
use Milpa\ToolRuntime\ToolResult;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A draft that closes the door to a write says so, and says the way on (getmilpa/framework#276).
 *
 * Measured: an author whose draft was refused by a judge wrote it all again, six times, because the note named
 * sections first; and when it sent the class over its own draft, the refusal did not say there was one.
 *
 * @guards a write over written sections is refused naming the draft, its hash and both ways on, and that hash works
 *
 * @refuses saying there is a draft where there is none: a reset one, a landed pair, another class, a corrupt trial
 *
 * @subject-in milpa/app-runtime
 */
final class AnActiveDraftSaysHowToGoOnTest extends TestCase
{
    private const string SERVICE = TrialAuthoringHouse::SERVICE;
    private const string PART = self::SERVICE . '.milpa-part';
    private const string DRAFT = 'An active staged draft already exists for ';

    private TrialAuthoringHouse $house;
    private TrialWorkspace $ws;

    protected function setUp(): void
    {
        $this->open();
    }

    protected function tearDown(): void
    {
        $this->house->close();
    }

    private function open(string $alter = ''): void
    {
        if (isset($this->house)) {
            $this->house->close();
        }
        $this->house = new TrialAuthoringHouse('file_put_contents("var/children", "x", FILE_APPEND);' . $alter);
        $this->ws = $this->house->scaffold(name: 'TaxService');
        $this->house->scaffold($this->ws->id);
    }

    /** @param array<string, mixed> $args */
    private function call(string $tool, array $args, string $class = 'PriceService'): ToolResult
    {
        $result = $this->house->call($tool, $args + ['plugin' => 'Carts', 'class' => $class, 'workspace' => $this->ws->id]);
        self::assertInstanceOf(ToolResult::class, $result, \is_string($result) ? $result : '');

        return $result;
    }

    /** @param array<string, mixed> $args */
    private function done(array $args, string $class = 'PriceService'): ToolResult
    {
        $result = $this->call('implement', $args, $class);
        self::assertTrue($result->success, (string) $result->error);

        return $result;
    }

    /** @return array<string, mixed> everything a refusal must leave as it was, and how many children ran */
    private function kept(): array
    {
        return [
            'diff' => $this->ws->diff(),
            'record' => file_get_contents($this->ws->baseDirectory() . '/staging-attribution.json'),
            'state' => TrialAuthoringHouse::state($this->ws),
            'children' => file_get_contents($this->ws->copy . '/var/children'),
        ];
    }

    /**
     * What the author reads: the refusal travels in one JSON object, with its state beside it.
     *
     * @param array<string, mixed> $args
     */
    private function refused(string $tool, array $args, string $class = 'PriceService'): string
    {
        $before = $this->kept();
        $result = $this->call($tool, $args, $class);
        self::assertFalse($result->success, $tool . ' was admitted');
        self::assertSame($before, $this->kept(), 'a refusal changed the trial, or started a child');
        $said = json_decode((string) $result->error, true, flags: JSON_THROW_ON_ERROR);
        self::assertSame($before['state']['staging_state'], $said['staging_state']);
        self::assertSame($before['state']['allowed_next'], $said['allowed_next']);

        return $said['error'];
    }

    /** @return iterable<string, array{string, array<string, mixed>}> the writes a written draft has no room for */
    public static function writes(): iterable
    {
        yield 'start' => ['implement', ['mode' => 'start', 'content' => '<?php // again']];
        yield 'implement' => ['implement', ['content' => TrialAuthoringHouse::body('return 7;')]];
        yield 'implement that names the draft to replace' => ['implement', [
            'content' => TrialAuthoringHouse::body('return 7;'),
            'replace_staging_sha256' => hash('sha256', TrialAuthoringHouse::body('return 6;') . "\n"),
        ]];
        yield 'edit' => ['edit', ['edits' => [['find' => 'final ', 'replace' => '']]]];
    }

    /** @param array<string, mixed> $args */
    #[DataProvider('writes')]
    public function testAWriteOverAWrittenDraftIsRefusedWithTheTwoWaysOnAndTheyWork(string $tool, array $args): void
    {
        $this->done(['mode' => 'start', 'content' => TrialAuthoringHouse::body('return 6;')]);
        $this->done(['mode' => 'append', 'content' => "\n"]);
        $sha = hash('sha256', TrialAuthoringHouse::body('return 6;') . "\n");
        self::assertSame($sha, hash_file('sha256', $this->ws->copy . '/' . self::PART));

        $error = $this->refused($tool, $args);

        self::assertStringStartsWith(
            self::DRAFT . "App\\Plugins\\Carts\\Services\\PriceService. Patch it in place with mode=amend expected_sha256={$sha}, "
            . 'then call mode=finish. To start over, call mode=reset first. The copy is intact. ',
            $error,
        );

        // What the refusal says is what the trial takes, to the letter: the way in place…
        self::assertSame(1, preg_match('/mode=amend expected_sha256=([a-f0-9]{64})/', $error, $named));
        $this->done(['mode' => 'amend', 'expected_sha256' => $named[1], 'edits' => [['find' => 'return 6;', 'replace' => 'return 7;']]]);
        $this->done(['mode' => 'finish']);
        self::assertStringContainsString('return 7;', (string) file_get_contents($this->ws->copy . '/' . self::SERVICE));
    }

    /** …and the way over. A reset draft holds nothing of its author, so nothing is said to be in the way. */
    public function testAResetDraftIsNotAnObstacle(): void
    {
        $this->done(['mode' => 'start', 'content' => '<?php // one']);
        $this->refused('implement', ['mode' => 'start', 'content' => '<?php // two']);
        $this->done(['mode' => 'reset']);

        foreach (['implement' => ['content' => TrialAuthoringHouse::body('return 7;')], 'edit' => ['edits' => [['find' => 'final ', 'replace' => '']]]] as $tool => $args) {
            $error = $this->refused($tool, $args);
            self::assertStringNotContainsString(self::DRAFT, $error, $tool);
            self::assertStringStartsWith('The selected pair cannot take that change. The copy is intact. ', $error, $tool);
            self::assertStringContainsString('mode=start', $error, $tool);
        }

        $this->done(['mode' => 'start', 'content' => TrialAuthoringHouse::body('return 7;')]);
        $this->done(['mode' => 'finish']);
    }

    /** The draft of one class is not said to be of another, nor of a pair that already landed. */
    public function testOnlyTheClassThatHasADraftIsSaidToHaveOne(): void
    {
        $this->done(['mode' => 'start', 'content' => TrialAuthoringHouse::body('return 1;', 'TaxService')], 'TaxService');
        $this->done(['mode' => 'finish'], 'TaxService');
        foreach (['start' => ['content' => '<?php'], 'reset' => []] as $mode => $args) {
            $error = $this->refused('implement', ['mode' => $mode] + $args, 'TaxService');
            self::assertStringStartsWith('The selected pair cannot take that change. The copy is intact. This pair is verified and cleaned.', $error);
            self::assertStringNotContainsString(self::DRAFT, $error);
        }

        $this->done(['mode' => 'start', 'content' => '<?php // price']);
        self::assertSame('active_composable', TrialAuthoringHouse::state($this->ws)['staging_state']);
        foreach (['implement' => ['mode' => 'start', 'content' => '<?php'], 'edit' => ['edits' => [['find' => 'final ', 'replace' => '']]]] as $tool => $args) {
            $error = $this->refused($tool, $args, 'TaxService');
            self::assertStringStartsWith('The selected pair cannot take that change. ', $error, 'a landed pair beside an open draft');
            self::assertStringNotContainsString(self::DRAFT, $error);
        }
    }

    /** A draft step that is refused is not a write over the draft: its own reason stays. */
    public function testAStaleHashIsNotAnsweredAsAWriteOverTheDraft(): void
    {
        $this->done(['mode' => 'start', 'content' => '<?php // one']);

        $error = $this->refused('implement', [
            'mode' => 'amend', 'expected_sha256' => str_repeat('0', 64), 'edits' => [['find' => 'one', 'replace' => 'two']],
        ]);

        self::assertStringStartsWith('The selected pair cannot take that change. The copy is intact. ', $error);
        self::assertStringContainsString('expected_sha256=' . hash('sha256', '<?php // one'), $error, 'the note has the hash of the draft that is there');
    }

    /** @return iterable<string, array{0: array<string, mixed>, 1?: string}> what an entry cannot lack for its draft to be named */
    public static function unusable(): iterable
    {
        yield 'no hash' => [['staging_sha256' => null]];
        yield 'an empty hash' => [['staging_sha256' => '']];
        yield 'a short hash' => [['staging_sha256' => str_repeat('a', 63)]];
        yield 'a long hash' => [['staging_sha256' => str_repeat('a', 65)]];
        yield 'a hash with a line after it' => [['staging_sha256' => str_repeat('a', 64) . "\n"]];
        yield 'a hash in capitals' => [['staging_sha256' => str_repeat('A', 64)]];
        yield 'a hash that is not text' => [['staging_sha256' => [str_repeat('a', 64)]]];
        yield 'no class' => [['class' => null]];
        yield 'a pair that landed' => [['state' => 'cleaned']];
        yield 'no word of the hash' => [[], 'staging_sha256'];
        yield 'no word of the class' => [[], 'class'];
        yield 'an empty class' => [['class' => '']];
        yield 'a class that is not text' => [['class' => ['PriceService']]];
    }

    /**
     * A sentence with a hole in it is an instruction nobody can follow: without both facts, the plain refusal.
     *
     * @param array<string, mixed> $broken
     */
    #[DataProvider('unusable')]
    public function testADraftThatCannotBeNamedIsRefusedWithoutAWayThatDoesNotExist(array $broken, string $absent = ''): void
    {
        $sound = [
            'plugin' => 'Carts', 'class' => 'App\\Plugins\\Carts\\Services\\PriceService', 'state' => 'active', 'mode' => 'start',
            'staging_sha256' => str_repeat('a', 64),
        ];
        foreach (self::writes() as $case => [$tool, $args]) {
            self::assertStringStartsWith(self::DRAFT, $this->said($sound, $tool, $args), 'the control: this entry is sound but for one value');
            $error = $this->said(array_diff_key($broken + $sound, [$absent => true]), $tool, $args);
            self::assertStringStartsWith('The selected pair cannot take that change. The copy is intact.', $error, $case);
            self::assertStringNotContainsString(self::DRAFT, $error, $case);
            self::assertStringNotContainsString('mode=amend expected_sha256=', $error, $case . ': neither the refusal nor its note');
        }
    }

    /**
     * What a trial with this one entry answers to a write, with no warning on the way.
     *
     * @param array<string, mixed> $entry
     * @param array<string, mixed> $args
     */
    private function said(array $entry, string $tool, array $args): string
    {
        $args += ['plugin' => 'Carts', 'class' => 'PriceService', 'workspace' => $this->ws->id];
        $target = TrialStagingStep::capture($this->ws, $args, null);
        self::assertInstanceOf(TrialStagingStep::class, $target);
        $state = TrialStagingState::checked($this->ws->id, [self::PART => ['status' => 'added', 'sha256' => null]], [$target->part => $entry]);
        set_error_handler(static fn (int $level, string $message): never => throw new \ErrorException($message, 0, $level));
        try {
            $state->requireWrite(new TrialInputAttempt($this->ws->id, $this->ws->root, $this->ws->copy, $tool, $args), $target);
        } catch (TrialStagingRefusal $refusal) {
            return $refusal->getMessage();
        } finally {
            restore_error_handler();
        }
        self::fail('the write was admitted');
    }

    /** A trial whose evidence is broken has no way on in place, whatever was staged in it. */
    public function testACorruptTrialNeverOffersItsDraft(): void
    {
        $this->open('if ($operation === "implement" && ($input["mode"] ?? null) === "append") { file_put_contents($output["staging"], "<?php // lie"); }');
        $this->done(['mode' => 'start', 'content' => '<?php // one']);
        self::assertFalse($this->call('implement', ['mode' => 'append', 'content' => ' // two'])->success);

        foreach (self::writes() as $case => [$tool, $args]) {
            $error = $this->refused($tool, $args);
            self::assertSame('pending_corrupt', TrialAuthoringHouse::state($this->ws)['staging_state'], $case);
            self::assertStringStartsWith('The trial has no intact .milpa-part staging evidence.', $error, $case);
            foreach ([self::DRAFT, 'mode=amend', 'expected_sha256', 'mode=reset', 'mode=discard'] as $way) {
                self::assertStringNotContainsString($way, $error, $case);
            }
        }
    }

    /** The note sends a correction to the draft that is there, and a section only to what is missing. */
    public function testTheNoteOfADraftPutsTheCorrectionInPlaceFirst(): void
    {
        $started = $this->done(['mode' => 'start', 'content' => '<?php // one']);
        $sha = hash('sha256', '<?php // one');
        $note = $started->data['note'];
        $supportsDiscard = TrialStagingState::supportsDiscard();
        $expectedModes = $supportsDiscard
            ? ['amend', 'append', 'finish', 'reset', 'discard']
            : ['amend', 'append', 'finish', 'reset'];

        self::assertStringContainsString(
            ' To correct the draft, patch it in place with mode=amend and its expected_sha256. To add a section it does not have yet, use mode=append ('
            . ImplementHandler::MAX_INLINE_BYTES . ' bytes maximum). Then call mode=finish. mode=reset restores the draft from live PHP.'
            . ($supportsDiscard ? ' mode=discard removes the unfinished draft so this workspace can author another file or promote.' : '')
            . ' Available for workspace="',
            $note,
        );
        $tail = $supportsDiscard
            ? " — mode=amend expected_sha256={$sha}, mode=append, mode=finish, mode=reset, mode=discard, sandbox:discard."
            : " — mode=amend expected_sha256={$sha}, mode=append, mode=finish, mode=reset, sandbox:discard.";
        self::assertStringEndsWith($tail, $note);
        self::assertStringNotContainsString('one small section', $note);
        $announcedModes = array_column(array_column($started->data['allowed_next'], 'args'), 'mode');
        self::assertSame($expectedModes, $announcedModes);

        // Every mode announced in allowed_next must exist in the installed producer's MODES constant.
        $modesConst = (new \ReflectionClass(ImplementHandler::class))->getReflectionConstant('MODES');
        self::assertNotFalse($modesConst);
        $producerModes = $modesConst->getValue();
        self::assertIsArray($producerModes);
        foreach ($announcedModes as $mode) {
            self::assertContains($mode, $producerModes, "announced mode={$mode} is not accepted by installed ImplementHandler");
        }

        if (!$supportsDiscard) {
            self::assertStringNotContainsString('mode=discard', $note);
            $this->refused('implement', ['mode' => 'discard']);
        }
    }

    /** What has no draft gets no guidance about one. */
    public function testATrialWithoutADraftSaysNothingAboutOne(): void
    {
        $clean = TrialAuthoringHouse::state($this->ws);
        self::assertSame('clean_ready', $clean['staging_state']);
        $this->done(['mode' => 'start', 'content' => TrialAuthoringHouse::body('return 7;')]);
        $cleaned = $this->done(['mode' => 'finish'])->data;
        self::assertSame('cleaned', $cleaned['staging_state']);

        foreach ([$clean['note'], $cleaned['note']] as $note) {
            self::assertStringNotContainsString('correct the draft', $note);
            self::assertStringNotContainsString('mode=amend', $note);
        }
    }
}
