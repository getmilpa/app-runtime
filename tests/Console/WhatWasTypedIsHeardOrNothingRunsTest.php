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

namespace Milpa\AppRuntime\Tests\Console;

use Milpa\AppRuntime\Console\Application;
use Milpa\AppRuntime\Console\ConsoleSigner;
use Milpa\AppRuntime\Console\RunnerInput;
use Milpa\AppRuntime\Console\TerminalCall;
use Milpa\AppRuntime\Console\UnsignedTerminal;
use Milpa\AppRuntime\Operations\AgentOperations;
use Milpa\AppRuntime\Operations\FoundationOperations;
use Milpa\AppRuntime\Operations\HttpExposureOperations;
use Milpa\AppRuntime\Standing\StandingOperations;
use Milpa\AppRuntime\Tests\Fixtures\LabSigner;
use Milpa\Command\Effect\EffectProfile;
use Milpa\Command\Operation;
use Milpa\Console\CliRunner;
use Milpa\Console\Rendering\PlainTextCliRenderer;
use Milpa\Plugin\Contracts\AppRoot;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * What a person types after a command is heard as they meant it, or the call does not run.
 *
 * `coa serve --port 8770` served on port 1: a flag with no `=` was read as «yes», and the word after it was dropped.
 * `--host localhost` bound to an address called «1», and `foundation:found --domain=demo --objective other` founded a
 * house whose domain was «other». A misspelled flag (`--jsonn`) and a leftover word (`serve help`) were dropped in
 * silence, so the call ran as something nobody asked for.
 *
 * @guards the terminal of every operation that declares its input: a value may follow its flag, and a flag nobody
 *         declared, a value nobody gave and a word with no place all end the call before anything runs
 *
 * @refuses nothing that was already said right, and never a stop: a standing grant is suspended whatever its reason
 *          looks like (greenhouse decisions/0615, D15)
 */
final class WhatWasTypedIsHeardOrNothingRunsTest extends TestCase
{
    use OpensAConsole;

    /** An operation with one field of each kind; `first` and `last` are required. */
    private function every(array $schema = []): Operation
    {
        return new Operation('lab:every', 'Lab', static fn (array $input): array => ['ok' => true, 'in' => $input], $schema + [
            'type' => 'object',
            'properties' => [
                'first' => ['type' => 'string'],
                'last' => ['type' => 'string'],
                'save_as' => ['type' => 'string'],
                'port' => ['type' => 'integer'],
                'ratio' => ['type' => 'number'],
                'tag' => ['type' => 'array'],
                'any' => ['type' => ['string', 'boolean']],
                'dry_run' => ['type' => 'boolean'],
                'maybe' => ['type' => ['boolean', 'null']],
            ],
            'required' => ['first', 'last'],
        ], scopes: [], effects: EffectProfile::readOnly());
    }

    // ── What is heard ────────────────────────────────────────────────────────────────────────────────────────────────

    /** @return iterable<string, array{list<string>, list<string>}> */
    public static function heard(): iterable
    {
        yield 'a value after its flag' => [['--port', '8770'], ['--port=8770']];
        yield 'a value after a flag spelled with a dash' => [['--save-as', 'out.txt'], ['--save_as=out.txt']];
        yield 'a value that carries equals signs' => [['--save-as', 'a=b=c', '--first=x=y'], ['--save_as=a=b=c', '--first=x=y']];
        yield 'a negative number' => [['--port', '-5', '--ratio', '-.5'], ['--port=-5', '--ratio=-.5']];
        yield 'an empty value' => [['--save-as', '', '--last='], ['--save_as=', '--last=']];
        yield 'text that begins with a dash and is no flag' => [['--save-as', '- one item', '--last', '-'], ['--save_as=- one item', '--last=-']];
        yield 'a list, one flag per element' => [['--tag', 'a', '--tag=b'], ['--tag=a', '--tag=b']];
        yield 'a switch takes no word' => [['--dry-run', 'one', '--maybe'], ['--dry_run', '--first=one', '--maybe']];
        yield 'a switch with its value' => [['--dry-run=false'], ['--dry_run=false']];
        yield 'words fill what is required, in order' => [['one', 'two'], ['--first=one', '--last=two']];
        yield 'a word never replaces what a flag already said' => [['--first=one', 'two'], ['--first=one', '--last=two']];
        yield 'nor what a flag says later' => [['two', '--first', 'one'], ['--last=two', '--first=one']];
        yield 'after two dashes everything is a word' => [['--dry-run', '--', '--first', '-p'], ['--dry_run', '--first=--first', '--last=-p']];
        yield 'the signature and the renderer are the console\'s own' => [['--sign', 'one', '--json'], ['--sign', '--first=one']];
    }

    /**
     * @param list<string> $typed
     * @param list<string> $tokens
     */
    #[DataProvider('heard')]
    public function testWhatWasSaidReachesTheRunner(array $typed, array $tokens): void
    {
        self::assertSame([$tokens, null], RunnerInput::terminal($this->every(), $typed));
    }

    public function testWhatIsHeardIsTheInputTheHandlerIsGiven(): void
    {
        [$tokens] = RunnerInput::terminal($this->every(), ['--port', '-5', 'one', '--any', 'x', '--last', 'two', '--dry-run', '--sign']);

        self::assertSame(
            ['first' => 'one', 'last' => 'two', 'port' => -5, 'any' => 'x', 'dry_run' => true],
            (new CliRunner())->deriveInput($this->every(), $tokens),
        );
    }

    // ── What is not ──────────────────────────────────────────────────────────────────────────────────────────────────

    /** @return iterable<string, array{list<string>, string}> */
    public static function notHeard(): iterable
    {
        yield 'a flag nobody declared' => [['--jsonn'], "unknown field 'jsonn': «lab:every» has no flag --jsonn. Nothing ran. Its flags: --first, --last, --save-as,"];
        yield 'one that carries a value, which is not repeated' => [['--pasword=hunter2'], "unknown field 'pasword': «lab:every» has no flag --pasword. Nothing ran."];
        yield 'a short one' => [['-p', '80'], "unknown field 'p': «lab:every» has no flag -p. Nothing ran."];
        yield 'a short one with its value' => [['-p=80'], "unknown field 'p': «lab:every» has no flag -p. Nothing ran."];
        yield 'a value nobody gave' => [['--port'], '--port needs a value (integer) and got none. Nothing ran. Write --port=<integer> or --port <integer>.'];
        yield 'a flag where the value goes' => [['--save-as', '--dry-run'], '--save-as needs a value (string) and got none. Nothing ran.'];
        yield 'a short flag where the value goes' => [['--port', '-p'], '--port needs a value (integer) and got none.'];
        yield 'the end of the flags where the value goes' => [['--port', '--', '80'], '--port needs a value (integer) and got none.'];
        yield 'a value of more than one type' => [['--any', '--sign'], '--any needs a value (string or boolean) and got none.'];
        yield 'a word given to a switch' => [['--dry-run', 'false', 'one'], '--dry-run is a switch, and «false» does not reach it that way. Nothing ran. Write --dry-run=false.'];
        yield 'a word with no place' => [['one', 'two', 'three'], '«three» was given without a flag, and «lab:every» takes only 2 that way. Nothing ran.'];
        yield 'a word whose place a flag took' => [['--first=a', '--last=b', 'three'], '«three» was given without a flag, and «lab:every» takes no other argument that way. Nothing ran.'];
        yield 'a long word, which may be a credential' => [['one', 'two', 'sk-live-0123456789abcdef'], '«sk-live-01234567…» was given without a flag'];
    }

    /** @param list<string> $typed */
    #[DataProvider('notHeard')]
    public function testWhatIsNotHeardIsSaid(array $typed, string $says): void
    {
        [, $refusal] = RunnerInput::terminal($this->every(), $typed);

        self::assertStringStartsWith($says, (string) $refusal);
        self::assertStringNotContainsString('hunter2', (string) $refusal);
    }

    /** @return iterable<string, array{list<string>, string}> */
    public static function valuesGivenToTheConsolesOwnSwitches(): iterable
    {
        foreach (['=false', '=0', '=', '=true', '=hunter2'] as $value) {
            yield '--sign' . $value => [['--sign' . $value, 'one', 'two'], '--sign takes no value: it is there or it is not. Nothing ran. Write --sign to sign this call, or leave it out.'];
            yield '--json' . $value => [['one', 'two', '--json' . $value], '--json takes no value: it is there or it is not. Nothing ran. Write --json for one line of JSON, or leave it out.'];
        }
        // `false` used to be the first required field of a call that was signed.
        yield '--sign false' => [['--sign', 'false', 'two'], '--sign takes no value: it is there or it is not. Nothing ran. Write --sign to sign this call, or leave it out. If «false» is an argument, write it before --sign.'];
        yield '--json true' => [['--json', 'true', 'two'], '--json takes no value: it is there or it is not. Nothing ran. Write --json for one line of JSON, or leave it out. If «true» is an argument, write it before --json.'];
    }

    /**
     * `--sign=false` signed. Whoever writes a value there says something the console does not hear, whatever the
     * operation declares, and the value is not repeated.
     *
     * @param list<string> $typed
     */
    #[DataProvider('valuesGivenToTheConsolesOwnSwitches')]
    public function testTheSignatureAndTheRendererTakeNoValue(array $typed, string $says): void
    {
        $bare = new Operation('lab:watch', 'Lab', static fn (array $input): array => ['ok' => true], effects: EffectProfile::readOnly());

        foreach ([$this->every(), $this->every(['additionalProperties' => true]), $bare] as $operation) {
            self::assertSame([[], $says], RunnerInput::terminal($operation, $typed), $operation->name);
        }
    }

    public function testAnArgumentBeforeTheSignatureOrAfterTwoDashesIsStillHeard(): void
    {
        self::assertSame([['--first=one', '--last=false', '--sign'], null], RunnerInput::terminal($this->every(), ['one', 'false', '--sign']));
        self::assertSame([['--sign', '--first=--sign=false', '--last=true'], null], RunnerInput::terminal($this->every(), ['--sign', '--', '--sign=false', 'true']));
    }

    /** The whole way: a real signer waits behind the console, and it signs only for the call that asked. */
    public function testACallThatSaysNoToTheSignatureIsNeitherSignedNorRun(): void
    {
        $ran = [];
        $found = new Operation('lab:found', 'Lab', static function (array $input) use (&$ran): array {
            $ran[] = $input['domain'];

            return ['ok' => true];
        }, ['type' => 'object', 'properties' => ['domain' => ['type' => 'string']], 'required' => ['domain']], mutating: true, effects: $this->operation('lab:lasts', lasting: true)->effects);

        foreach ([['--domain=demo', '--sign=false'], ['--sign=0', 'demo'], ['--sign', 'false'], ['--domain=demo', '--sign', '--json=0']] as $typed) {
            [$exit, $said] = $this->signing($found, $typed);

            self::assertSame(1, $exit, $said);
            self::assertStringContainsString(' takes no value', $said);
            self::assertStringNotContainsString('authorized by', $said);
        }
        self::assertSame([], $ran);

        [$exit, $said] = $this->signing($found, ['--domain=demo', '--sign']);
        self::assertSame(0, $exit, $said);
        self::assertStringContainsString('authorized by', $said);
        self::assertSame(['demo'], $ran);
    }

    public function testASchemaThatSaysNothingAboutOtherFieldsRefusesThemAndOneThatOpensTheDoorDoesNot(): void
    {
        self::assertNotNull(RunnerInput::terminal($this->every(), ['--other=1'])[1]);
        self::assertNotNull(RunnerInput::terminal($this->every(['additionalProperties' => false]), ['--other=1'])[1]);
        self::assertSame([['--other=1', '--more'], null], RunnerInput::terminal($this->every(['additionalProperties' => true]), ['--other=1', '--more']));
        self::assertSame([['--other=1'], null], RunnerInput::terminal($this->every(['additionalProperties' => ['type' => 'string']]), ['--other=1']));
    }

    public function testAnOperationThatDeclaresNoInputIsHandedWhatWasTypedAsItAlwaysWas(): void
    {
        $bare = new Operation('lab:watch', 'Lab', static fn (array $input): array => ['ok' => true], effects: EffectProfile::readOnly());

        self::assertSame([['--deep_one=a=b', '--sign', '--other'], null], RunnerInput::terminal($bare, ['word', '--deep-one=a=b', '-p', '--json', '--sign', '--other', 'word']));
    }

    /**
     * One command typed at a console that has a key to sign with.
     *
     * @param list<string> $typed
     *
     * @return array{0: int, 1: string}
     */
    private function signing(Operation $operation, array $typed): array
    {
        $key = new LabSigner();
        $house = $this->house($operation);
        $house->container()->registerService(AppRoot::class, new AppRoot($this->root));

        return $this->said(static fn (): int => (new TerminalCall($house, new ConsoleSigner($house, $key, $key)))->run(
            $operation,
            $typed,
            new PlainTextCliRenderer(),
            static fn (\Closure $run): int => $run(),
        ));
    }

    // ── The commands themselves ──────────────────────────────────────────────────────────────────────────────────────

    /**
     * @param list<string> $typed
     *
     * @return array{0: int, 1: string}
     */
    private function coa(array $typed, bool $serves = false): array
    {
        file_put_contents($this->root . '/config/operations.php', '<?php return [\\' . AgentOperations::class . '::class, \\' . FoundationOperations::class . '::class];');
        if ($serves && !is_dir($this->root . '/public')) {
            mkdir($this->root . '/public');
        }
        $key = new LabSigner();

        return $this->said(fn (): int => (new Application($this->root, $key, $key))->run(['coa', ...$typed]));
    }

    public function testTheServerListensWhereItWasTold(): void
    {
        [$exit, $said] = $this->coa(['serve', '--dry-run', '--port', '8770', '--json'], serves: true);
        self::assertSame(0, $exit, $said);
        self::assertStringContainsString('http://localhost:8770/', $said);

        [$exit, $said] = $this->coa(['serve', '--dry-run', '--host', 'localhost', '--workers', '2', '--json'], serves: true);
        self::assertSame(0, $exit, $said);
        self::assertStringContainsString('-S localhost:8000 ', $said);
        self::assertStringContainsString('"workers":2', $said);
    }

    public function testAHouseIsFoundedOnTheDomainItWasGiven(): void
    {
        [$exit, $said] = $this->coa(['foundation:found', '--dry-run', '--domain=demo', '--objective', 'other', '--json']);

        self::assertSame(0, $exit, $said);
        self::assertStringContainsString('"domain":"demo"', $said);
        self::assertStringContainsString('"objective":"other"', $said);
    }

    /** @return iterable<string, array{list<string>, string}> */
    public static function commandsNobodyMeant(): iterable
    {
        yield 'a rehearsal of what has none' => [['routes:list', '--dry-run'], "unknown field 'dry_run'"];
        yield 'a slip of a finger' => [['foundation', '--jsonn'], "unknown field 'jsonn'"];
        yield 'a word a listing does not take' => [['routes:list', 'bogus'], '«bogus» was given without a flag'];
        // This house has no public/ to serve, so a server that was asked for would have said that instead.
        yield 'somebody who asked for help' => [['serve', 'help'], '«help» was given without a flag'];
        yield 'a port nobody gave' => [['serve', '--port'], '--port needs a value (integer)'];
    }

    /** @param list<string> $typed */
    #[DataProvider('commandsNobodyMeant')]
    public function testNothingRunsWhenTheCommandWasNotHeard(array $typed, string $says): void
    {
        [$exit, $said] = $this->coa($typed);

        self::assertSame(1, $exit, $said);
        self::assertStringContainsString($says, $said);
        self::assertStringContainsString('Nothing ran.', $said);
        self::assertStringNotContainsString('public/', $said);

        [$exit, $said] = $this->coa([...$typed, '--json']);
        self::assertSame(1, $exit);
        self::assertStringContainsString($says, (string) json_encode(json_decode($said, true, flags: \JSON_THROW_ON_ERROR), \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES));
    }

    // ── What the house offers to type ────────────────────────────────────────────────────────────────────────────────

    public function testTheLineTheHouseOffersIsOneItHears(): void
    {
        $line = UnsignedTerminal::signedLine($this->every(), ['first' => 'one', 'any' => true, 'dry_run' => true]);

        self::assertSame("php bin/coa lab:every --first='one' --any='true' --dry-run --sign", $line);
        self::assertNull(RunnerInput::terminal($this->every(), ['--first=one', '--any=true', '--dry-run', '--sign'])[1]);
    }

    /** `http:openapi` mounts unless it is told not to: a line that left the `false` out did the opposite, signed. */
    public function testTheLineTheHouseOffersSaysTheNoItWasGiven(): void
    {
        $openapi = null;
        foreach ((new HttpExposureOperations(self::container(), $this->root))->operations() as $operation) {
            $openapi = $operation->name === 'http:openapi' ? $operation : $openapi;
        }
        self::assertNotNull($openapi);

        self::assertSame("php bin/coa http:openapi --enabled='false' --sign", UnsignedTerminal::signedLine($openapi, ['enabled' => false]));
        [$tokens] = RunnerInput::terminal($openapi, ['--enabled=false', '--sign']);
        self::assertFalse((new CliRunner())->deriveInput($openapi, $tokens)['enabled']);
    }

    // ── A stop ───────────────────────────────────────────────────────────────────────────────────────────────────────

    /** @return iterable<string, array{list<string>}> */
    public static function clumsyStops(): iterable
    {
        yield 'a reason with no quotes' => [['--reason', 'it', 'went', 'wrong']];
        yield 'a reason nobody finished' => [['--reason']];
        yield 'a reason under another name' => [['--because=it went wrong']];
        yield 'a renderer with a value' => [['--json=1']];
        yield 'a word that looks like a value of the signature' => [['--sign', 'false']];
    }

    /** @param list<string> $reason */
    #[DataProvider('clumsyStops')]
    public function testAStopIsNeverSentBackForItsReason(array $reason): void
    {
        $stopped = [];
        $suspend = null;
        foreach ((new StandingOperations(self::container(), $this->root))->operations() as $operation) {
            $suspend = $operation->name === 'standing:suspend' ? $operation : $suspend;
        }
        self::assertNotNull($suspend);
        $suspend = UnsignedTerminal::withHandler($suspend, static function (array $input) use (&$stopped): array {
            $stopped[] = $input['grant'];

            return ['ok' => true];
        });
        [$exit, $said] = $this->signing($suspend, ['--grant=release-line', ...$reason, '--sign']);

        self::assertSame(0, $exit, $said);
        self::assertSame(['release-line'], $stopped);
        self::assertStringNotContainsString('Nothing ran', $said);
    }

    /** @return iterable<string, array{list<string>, list<string>}> */
    public static function stopsAsTyped(): iterable
    {
        yield 'as it is documented' => [['--grant=g', '--reason=it broke', '--sign'], ['--grant=g', '--reason=it broke', '--sign']];
        yield 'the grant as a word' => [['g', '--sign'], ['--grant=g', '--sign']];
        yield 'the grant after its flag, the reason first' => [['--reason', 'it', 'broke', '--grant', 'g'], ['--grant=g', '--reason=it broke']];
        yield 'the grant as a word, after the reason' => [['--reason=it broke', 'g'], ['--grant=g', '--reason=it broke']];
        yield 'what nobody declared is part of the reason' => [['g', '--because=x', '--json'], ['--grant=g', '--reason=--because=x', '--json']];
        yield 'no grant is made up out of the reason' => [['--reason', 'broke'], ['--reason=broke']];
        yield 'a signature that says no is not one, and does not send the stop back' => [['g', '--sign=false', '--json=1'], ['--grant=g', '--reason=--sign=false --json=1']];
    }

    /**
     * @param list<string> $typed
     * @param list<string> $words
     */
    #[DataProvider('stopsAsTyped')]
    public function testEverythingThatIsNotTheGrantIsTheReasonOfAStop(array $typed, array $words): void
    {
        self::assertSame($words, StandingOperations::stopAsTyped('standing:suspend', $typed));
        self::assertSame($typed, StandingOperations::stopAsTyped('standing:reinstate', $typed), 'only a stop is heard this way');
    }
}
