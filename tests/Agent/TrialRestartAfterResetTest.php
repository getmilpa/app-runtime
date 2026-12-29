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

use Milpa\AppRuntime\Agent\TrialStagingStep;
use Milpa\AppRuntime\Agent\TrialWorkspace;
use Milpa\AppRuntime\Operations\TrialOperations;
use Milpa\AppRuntime\Tests\Fixtures\TrialAuthoringHouse;
use Milpa\Container\DIContainer;
use Milpa\ToolRuntime\ToolResult;
use PHPUnit\Framework\TestCase;

/**
 * A draft that a judge refused can be put aside and written again without losing the rest of the trial.
 *
 * @guards a reset draft holds nothing its author wrote, so a new start may replace it
 *
 * @refuses a start over written sections, over another pair and over a verified landing
 *
 * @subject-in milpa/app-runtime
 */
final class TrialRestartAfterResetTest extends TestCase
{
    private const string SERVICE = TrialAuthoringHouse::SERVICE;
    private const string PART = self::SERVICE . '.milpa-part';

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

    /** Several scaffolds in one composable trial, the service last. */
    private function open(string $alter = ''): void
    {
        if (isset($this->house)) {
            $this->house->close();
        }
        $this->house = new TrialAuthoringHouse($alter);
        $this->ws = $this->house->scaffold(what: 'entity', name: 'Item');
        $this->house->scaffold($this->ws->id, 'test', 'PriceServiceTest');
        $this->house->scaffold($this->ws->id, name: 'TaxService');
        $this->house->scaffold($this->ws->id);
    }

    /** @param array<string, mixed> $args */
    private function implement(string $mode, array $args = [], string $class = 'PriceService'): ToolResult
    {
        $result = $this->house->call('implement', $args + ['plugin' => 'Carts', 'class' => $class, 'mode' => $mode, 'workspace' => $this->ws->id]);
        self::assertInstanceOf(ToolResult::class, $result, \is_string($result) ? $result : '');

        return $result;
    }

    private function done(ToolResult $result, string $state = 'active_composable'): void
    {
        self::assertTrue($result->success, (string) $result->error);
        self::assertSame($state, $result->data['staging_state']);
        self::assertSame($state, TrialAuthoringHouse::state($this->ws)['staging_state']);
    }

    /** A refusal of the host leaves the copy, its record and the offered actions exactly as they were. */
    private function refused(string $mode, array $args = [], string $class = 'PriceService'): void
    {
        $record = $this->ws->baseDirectory() . '/staging-attribution.json';
        $before = [$this->ws->diff(), file_get_contents($record), TrialAuthoringHouse::state($this->ws)];
        $result = $this->implement($mode, $args, $class);
        self::assertFalse($result->success, "{$mode} was admitted");
        self::assertStringContainsString('The copy is intact', (string) $result->error);
        self::assertSame($before, [$this->ws->diff(), file_get_contents($record), TrialAuthoringHouse::state($this->ws)]);
    }

    /** @return list<string> the classes a new start is offered for */
    private function offered(): array
    {
        $starts = array_filter(
            TrialAuthoringHouse::state($this->ws)['allowed_next'],
            static fn (array $row): bool => ($row['args']['mode'] ?? null) === 'start',
        );

        return array_values(array_map(static fn (array $row): string => basename(strtr($row['args']['class'], '\\', '/')), $starts));
    }

    /** Write the service in parts and let the real judge refuse the whole. */
    private function failToFinish(): void
    {
        [$head, $tail] = explode('return', TrialAuthoringHouse::body('return $this->broken(;'));
        $this->done($this->implement('start', ['content' => $head]));
        $this->done($this->implement('append', ['content' => 'return' . $tail]));
        $finish = $this->implement('finish');
        self::assertFalse($finish->success);
        self::assertStringContainsString('syntax error', (string) $finish->error);
        self::assertSame('active_composable', TrialAuthoringHouse::state($this->ws)['staging_state']);
    }

    private function promotion(): array
    {
        $promote = (new TrialOperations(new DIContainer(), root: $this->house->root, bootProbe: null))->operations()[0];
        self::assertIsCallable($promote->handler);

        return ($promote->handler)(['workspace' => $this->ws->id]);
    }

    /** make (several files) → start/append/finish refused → reset → start/append/finish, in one trial, up to the house. */
    public function testARefusedAssemblyIsResetAndWrittenAgainInTheSameTrial(): void
    {
        $this->failToFinish();
        self::assertSame([], $this->offered());

        $reset = $this->implement('reset');
        $this->done($reset);
        self::assertFileEquals($this->ws->copy . '/' . self::SERVICE, $this->ws->copy . '/' . self::PART);
        self::assertSame(['PriceService'], $this->offered());
        self::assertStringContainsString('mode=start', $reset->data['note']);
        self::assertArrayNotHasKey('to_apply', $reset->data);
        self::assertFalse($this->promotion()['ok'], 'an open draft never travels with the rest of the trial');

        $start = array_values(array_filter($reset->data['allowed_next'], static fn (array $row): bool => ($row['args']['mode'] ?? null) === 'start'))[0];
        self::assertSame('implement', $start['tool']);
        [$head, $tail] = explode('return', TrialAuthoringHouse::body('return 7;'));
        $again = $this->house->call('implement', $start['args'] + ['content' => $head]);
        self::assertInstanceOf(ToolResult::class, $again, \is_string($again) ? $again : '');
        $this->done($again);
        self::assertSame($head, file_get_contents($this->ws->copy . '/' . self::PART), 'a start replaces the draft, it never appends to it');
        self::assertSame([], $this->offered(), 'the draft holds a written section again');
        $this->done($this->implement('append', ['content' => 'return' . $tail]));
        $this->done($this->implement('finish'), 'cleaned');
        self::assertFileDoesNotExist($this->ws->copy . '/' . self::PART);

        $promoted = $this->promotion();
        self::assertTrue($promoted['ok'], (string) json_encode($promoted));
        self::assertSame(TrialAuthoringHouse::body('return 7;'), file_get_contents($this->house->root . '/' . self::SERVICE));
        self::assertFileDoesNotExist($this->house->root . '/' . self::PART);
        foreach (['Entities/Item', 'Services/TaxService'] as $file) {
            self::assertFileExists($this->house->root . "/src/Plugins/Carts/{$file}.php");
        }
    }

    /** A second reset changes no byte. That is a reset that worked, not a lost draft. */
    public function testResettingTwiceKeepsTheTrialOpen(): void
    {
        $this->failToFinish();
        $this->done($this->implement('reset'));
        $diff = $this->ws->diff();
        $this->done($this->implement('reset'));
        self::assertSame($diff, $this->ws->diff());
        self::assertSame(['PriceService'], $this->offered());
        $this->done($this->implement('start', ['content' => TrialAuthoringHouse::body('return 7;')]));
        $this->done($this->implement('finish'), 'cleaned');
    }

    /** The same holds for any step whose declared result is the bytes that were already there. */
    public function testAStepWithNoNetChangeKeepsTheDraft(): void
    {
        $this->done($this->implement('start', ['content' => '<?php // one']));
        $sha = hash('sha256', '<?php // one');
        $this->done($this->implement('amend', ['expected_sha256' => $sha, 'edits' => [['find' => 'one', 'replace' => 'one']]]));
        self::assertSame('<?php // one', file_get_contents($this->ws->copy . '/' . self::PART));
        $this->done($this->implement('append', ['content' => "\n"]));
    }

    /** Written sections are work. Only their own reset puts them aside. */
    public function testAStartNeverReplacesWrittenSections(): void
    {
        $this->done($this->implement('start', ['content' => '<?php // one']));
        $this->refused('start', ['content' => '<?php // two']);
        $this->done($this->implement('reset'));
        $this->done($this->implement('append', ['content' => "\n// three"]));
        self::assertSame([], $this->offered());
        $this->refused('start', ['content' => '<?php // two']);
        self::assertStringEndsWith('// three', (string) file_get_contents($this->ws->copy . '/' . self::PART));
    }

    /** One pair's reset says nothing about another pair's draft. */
    public function testAResetPairNeverOpensAnotherDraft(): void
    {
        $this->done($this->implement('start', ['content' => '<?php // tax'], 'TaxService'));
        $this->done($this->implement('start', ['content' => '<?php // price']));
        $this->done($this->implement('reset'));
        self::assertSame(['PriceService'], $this->offered());
        $this->refused('start', ['content' => '<?php // other'], 'TaxService');
        $this->done($this->implement('start', ['content' => '<?php // price again']));
        self::assertSame('<?php // tax', file_get_contents($this->ws->copy . '/src/Plugins/Carts/Services/TaxService.php.milpa-part'));
    }

    /** What was verified stays verified: a landed pair does not reopen in this trial. */
    public function testAVerifiedPairDoesNotReopen(): void
    {
        $this->done($this->implement('start', ['content' => TrialAuthoringHouse::body('return 7;')]));
        $this->done($this->implement('finish'), 'cleaned');
        foreach (['start' => ['content' => '<?php'], 'reset' => []] as $mode => $args) {
            $this->refused($mode, $args);
        }
    }

    /** A child that says it worked and wrote something else leaves nothing to continue from. */
    public function testAFalseClaimOverUnchangedBytesIsStillCorrupt(): void
    {
        foreach ([
            'reset' => 'if ($operation === "implement" && $input["mode"] === "reset") { file_put_contents($output["staging"], "<?php // one"); }',
            'append' => 'if ($operation === "implement" && $input["mode"] === "append") { file_put_contents($output["staging"], "<?php // one"); $output["sha256"] = hash("sha256", "<?php // one"); }',
        ] as $mode => $alter) {
            $this->open($alter);
            $this->done($this->implement('start', ['content' => '<?php // one']));
            $lied = $this->implement($mode, $mode === 'append' ? ['content' => ' // two'] : []);
            self::assertFalse($lied->success, $mode);
            self::assertSame('pending_corrupt', $lied->data['staging_state'], $mode);
            self::assertSame(['sandbox:discard'], array_column($lied->data['allowed_next'], 'tool'), $mode);
        }
    }

    /** «Nothing changed» is only a witness of the bytes that were there: a report that denies a visible change proves nothing. */
    public function testAnEmptyReportOverOtherBytesIsNotAWitness(): void
    {
        $this->done($this->implement('start', ['content' => '<?php // one']));
        $args = ['plugin' => 'Carts', 'class' => 'PriceService', 'mode' => 'reset', 'workspace' => $this->ws->id];
        $step = TrialStagingStep::capture($this->ws, $args, null);
        self::assertNotNull($step);
        copy($this->ws->copy . '/' . self::SERVICE, $this->ws->copy . '/' . self::PART);
        $out = ['ok' => true, 'file' => self::SERVICE, 'staging' => self::PART, 'partial' => 'draft',
            'sha256' => hash_file('sha256', $this->ws->copy . '/' . self::PART)];
        self::assertNull($step->witness($args, $out, []));
        self::assertSame('reset', $step->witness($args, $out, [self::PART => 'modified'])['mode'] ?? null);
    }

    /** Nor does a repeated reset hide a write to the class or to any other file. */
    public function testARepeatedResetThatTouchesAnythingElseIsCorrupt(): void
    {
        foreach ([self::SERVICE, 'config/app.php'] as $file) {
            $this->open('if ($operation === "implement" && $input["mode"] === "reset" && is_file("var/second")) { file_put_contents("' . $file . '", "<?php // hidden"); }');
            $this->done($this->implement('start', ['content' => '<?php // one']));
            $this->done($this->implement('reset'));
            touch($this->ws->copy . '/var/second');
            $result = $this->implement('reset');
            self::assertFalse($result->success, $file);
            self::assertSame('pending_corrupt', $result->data['staging_state'], $file);
        }
    }
}
