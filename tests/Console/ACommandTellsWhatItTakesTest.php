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
use Milpa\AppRuntime\Console\CommandHelp;
use Milpa\AppRuntime\Console\ConsoleHelp;
use Milpa\AppRuntime\Console\RunnerInput;
use Milpa\AppRuntime\Console\UnsignedTerminal;
use Milpa\AppRuntime\Operations\AgentOperations;
use Milpa\AppRuntime\Operations\FoundationOperations;
use Milpa\Command\Effect\Authority;
use Milpa\Command\Effect\EffectProfile;
use Milpa\Command\Effect\Externality;
use Milpa\Command\Effect\Mutation;
use Milpa\Command\Effect\Reversibility;
use Milpa\Command\Operation;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * `coa <command> --help` is about that command, and `coa list --json` is about all of them, for a program.
 *
 * Both printed the whole catalogue as text: whoever asked what `serve` takes was answered with ninety descriptions and
 * not one flag, and a program that asked for JSON had to parse columns.
 *
 * @guards the help of a command: what it does, its flags as its operation declares them, and whether it asks for a
 *         signature; and the catalogue as one JSON document
 *
 * @refuses running the command, booting the kernel for a command of the console itself, and a success for a name that
 *          is no command
 */
final class ACommandTellsWhatItTakesTest extends TestCase
{
    use OpensAConsole;
    use HoldsOnlyTheseCapabilities;

    /** @return array{0: int, 1: string} */
    private function coa(string ...$typed): array
    {
        file_put_contents($this->root . '/config/operations.php', '<?php return [\\' . AgentOperations::class . '::class, \\' . FoundationOperations::class . '::class];');

        return $this->said(fn (): int => (new Application($this->root))->run(['coa', ...$typed]));
    }

    /** @return array<string, mixed> the only line it printed */
    private static function document(string $said): array
    {
        self::assertSame(1, substr_count($said, "\n"), 'one line, for a program');
        $document = json_decode($said, true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($document);

        return $document;
    }

    private function every(): Operation
    {
        return new Operation('lab_every', "What it does.\nAnd a second line.", static fn (): array => ['ok' => true], [
            'type' => 'object',
            'properties' => [
                'mode' => ['type' => 'string', 'enum' => ['ask', 'auto'], 'default' => 'ask', 'description' => 'How it asks'],
                'save_as' => ['type' => 'string', 'description' => 'Where it goes'],
                'port' => ['type' => ['integer', 'null'], 'default' => 8000],
                'tag' => ['type' => 'array'],
                'fields' => ['type' => 'object'],
                'deep' => ['type' => 'boolean', 'default' => true],
                'dry_run' => ['type' => 'boolean', 'default' => false, 'description' => 'Say it, and do not do it'],
            ],
            'required' => ['save_as'],
        ], effects: EffectProfile::readOnly());
    }

    public function testAnOperationTellsWhatItsSchemaDeclares(): void
    {
        [$exit, $said] = $this->said(fn (): int => (new ConsoleHelp($this->house($this->every())))->of('lab:every', false));

        self::assertSame(0, $exit);
        self::assertSame(<<<'TEXT'
            Usage: php bin/coa lab:every <save-as> [flags]

              What it does.
              And a second line.

            Flags:
              --mode=<string>     One of: ask, auto. Default: ask. How it asks
              --save-as=<string>  Required. Where it goes
              --port=<integer>    Default: 8000.
              --tag=<array>       Once for each element, or one JSON list.
              --fields=<object>   One JSON object.
              --deep              Default: true (--deep=false turns it off).
              --dry-run           Say it, and do not do it

            It runs without a signature. --json answers in one line, for a program.

            TEXT, $said);
    }

    public function testAndTheSameForAProgram(): void
    {
        [$exit, $said] = $this->said(fn (): int => (new ConsoleHelp($this->house($this->every())))->of('lab:every', true));

        self::assertSame(0, $exit);
        $document = self::document($said);
        self::assertSame(['ok', 'command', 'operation', 'description', 'usage', 'flags', 'signature'], array_keys($document));
        self::assertSame([true, 'lab:every', 'lab_every', 'php bin/coa lab:every <save-as> [flags]', false], [$document['ok'], $document['command'], $document['operation'], $document['usage'], $document['signature']]);
        self::assertSame(['name' => '--mode', 'type' => 'string', 'required' => false, 'default' => 'ask', 'enum' => ['ask', 'auto'], 'description' => 'How it asks'], $document['flags'][0]);
        self::assertSame(['name' => '--save-as', 'type' => 'string', 'required' => true, 'description' => 'Where it goes'], $document['flags'][1]);
        self::assertSame(['name' => '--deep', 'type' => 'boolean', 'required' => false, 'default' => true, 'description' => ''], $document['flags'][5]);
    }

    public function testAnOperationWithNothingToSaySaysSo(): void
    {
        $bare = new Operation('lab:bare', 'Bare.', static fn (): array => ['ok' => true], effects: EffectProfile::readOnly());

        [$exit, $said] = $this->said(fn (): int => (new ConsoleHelp($this->house($bare)))->of('lab:bare', false));

        self::assertSame(0, $exit);
        self::assertStringStartsWith("Usage: php bin/coa lab:bare\n\n  Bare.\n\nIt declares no flags.\n", $said);
    }

    public function testACommandOfTheHouseIsExplainedAndDoesNotRun(): void
    {
        foreach (['--help', '-h'] as $asked) {
            [$exit, $said] = $this->coa('foundation:found', '--domain=demo', $asked);

            self::assertSame(0, $exit);
            self::assertStringStartsWith("Usage: php bin/coa foundation:found <domain> <objective> [flags] --sign\n", $said);
            self::assertMatchesRegularExpression('/^  --domain=<string> +Required\. \S/m', $said);
            self::assertStringContainsString("\nIt needs your signature: --sign. A --dry-run does not.", $said);
            self::assertStringNotContainsString('routes:list', $said, 'the catalogue is another question');
            self::assertFileDoesNotExist($this->root . '/.milpa/foundation.json');
        }

        [$exit, $said] = $this->coa('serve', '--help');
        self::assertSame(0, $exit);
        self::assertStringStartsWith("Usage: php bin/coa serve [flags]\n", $said);
        self::assertMatchesRegularExpression('/^  --port=<integer> +\S/m', $said);
        self::assertStringContainsString("\nIt runs without a signature.", $said);
        self::assertSame([$exit, $said], $this->coa('help', 'serve'), 'the other way to ask');
    }

    /** @return iterable<string, array{string, list<string>, string}> */
    public static function commandsOfTheConsole(): iterable
    {
        yield 'mcp' => ['mcp', ['--profile=<all|domain>', '--only=<a,b>'], 'mcp-server'];
        yield 'doctor' => ['doctor', ['--ci', '--json'], 'devtools'];
        yield 'repair' => ['repair', ['--package=<package>', '--dry-run', '--accept-unconfined=<risk>'], 'devtools'];
        yield 'update' => ['update', ['--dry-run', '--accept-unconfined=<risk>'], 'devtools'];
        yield 'shell' => ['shell', [], ''];
        yield 'panel' => ['panel', ['--json'], 'admin'];
        yield 'chat' => ['chat', ['--continue'], 'agent'];
    }

    /**
     * The house of this test does not boot: help that needed the kernel would be missing exactly when it is wanted.
     *
     * @param list<string> $flags
     */
    #[DataProvider('commandsOfTheConsole')]
    public function testACommandOfTheConsoleIsExplainedWithoutBooting(string $command, array $flags, string $package): void
    {
        file_put_contents($this->root . '/config/boot.php', '<?php throw new \RuntimeException("the kernel was booted");');

        [$exit, $said] = $this->coa($command, '--help');
        self::assertSame(0, $exit, $said);
        self::assertStringStartsWith('Usage: php bin/coa ' . $command, $said);
        preg_match_all('/^  (--\S+)/m', $said, $told);
        self::assertSame($flags, $told[1]);

        [$exit, $said] = $this->coa($command, '--help', '--json');
        self::assertSame(0, $exit, $said);
        $document = self::document($said);
        self::assertSame([true, $command], [$document['ok'], $document['command']]);
        self::assertSame($flags, array_map(static fn (array $flag): string => $flag['name'] . (isset($flag['value']) ? '=<' . $flag['value'] . '>' : ''), $document['flags']));

        [$exit, $said] = $this->having([], fn (): array => $this->coa($command, '--help'));
        self::assertSame(0, $exit, $said);
        if ($package === '') {
            self::assertStringNotContainsString('capabilities:enable', $said);
        } else {
            self::assertStringContainsString("This app does not have it yet: php bin/coa capabilities:enable milpa/{$package} --sign\n", $said);
        }
    }

    public function testTheWholeCatalogueIsStillWhatTheseAnswer(): void
    {
        [$exit, $whole] = $this->coa();

        self::assertSame(0, $exit);
        self::assertStringContainsString("They read:\n", $whole);
        self::assertStringContainsString("They change something:\n", $whole);
        foreach (['help', '--help', '-h', 'list'] as $asked) {
            self::assertSame([0, $whole], $this->coa($asked), $asked);
        }
        self::assertSame([0, $whole], $this->coa('list', '--help'));
    }

    public function testANameThatIsNoCommandHasNoHelp(): void
    {
        [$exit, $said] = $this->coa('serv', '--help');

        self::assertSame(1, $exit);
        self::assertStringStartsWith("✗ no such command «serv»\n\nthese begin with «serv»:\n  serve  ", $said);
    }

    public function testTheCatalogueIsOneDocumentForAProgram(): void
    {
        [$exit, $said] = $this->coa('list', '--json');

        self::assertSame(0, $exit);
        $document = self::document($said);
        self::assertSame(['ok', 'read', 'change', 'also'], array_keys($document));
        self::assertTrue($document['ok']);
        $rows = array_column([...$document['read'], ...$document['change']], null, 'command');
        self::assertSame(['command' => 'serve', 'operation' => 'serve', 'signature' => false, 'availability' => 'operativa'], array_diff_key($rows['serve'], ['description' => 0]));
        self::assertContains('foundation', array_column($document['read'], 'command'));
        self::assertContains('foundation:found', array_column($document['change'], 'command'));
        self::assertTrue($rows['foundation:found']['signature']);
        self::assertStringStartsWith('mcp ', array_column($document['also'], 'usage', 'command')['mcp']);
        self::assertSame([$exit, $said], $this->coa('help', '--json'));

        [, $text] = $this->coa('list');
        preg_match_all('/^  (\S+)  /m', $text, $listed);
        self::assertEqualsCanonicalizing($listed[1], array_keys($rows), 'the same commands the text lists');
    }

    /**
     * An operation may declare its empty `properties` as an object, which is how JSON Schema writes it. Read as an array
     * it ended the process: `--help` of a command that signs, and the line offered to whoever called it unsigned.
     */
    public function testAnOperationWhosePropertiesAreAnObjectIsToldLikeAnyOther(): void
    {
        $shapes = [];
        foreach ([[], new \stdClass()] as $properties) {
            $operation = new Operation(
                name: 'shelf:clear',
                description: 'Empty the shelf',
                handler: static fn (): array => ['ok' => true],
                inputSchema: ['type' => 'object', 'properties' => $properties],
                mutating: true,
                scopes: ['shelf:clear'],
                effects: new EffectProfile(Mutation::Persistent, Externality::None, Reversibility::ManualRecovery, Authority::Privileged),
            );
            $shapes[] = [
                CommandHelp::operation($operation),
                UnsignedTerminal::signedLineOrNull($operation, ['dry_run' => true, 'all' => false, 'row' => 'a']),
                UnsignedTerminal::lasts($operation, ['dry_run' => true]),
            ];
        }

        self::assertSame($shapes[0], $shapes[1]);
        self::assertSame([true, "php bin/coa shelf:clear --dry-run --row='a' --sign", true], [$shapes[1][0]['signature'], $shapes[1][1], $shapes[1][2]]);

        // The control: with the field declared, the same call is a preview and its «no» is said.
        $declared = (object) ['dry_run' => ['type' => 'boolean'], 'all' => ['type' => 'boolean']];
        $operation = new Operation(name: 'shelf:clear', description: '', handler: static fn (): array => [], inputSchema: ['type' => 'object', 'properties' => $declared], mutating: true);
        self::assertStringContainsString('--all=\'false\'', (string) UnsignedTerminal::signedLineOrNull($operation, ['all' => false]));
        self::assertFalse(UnsignedTerminal::lasts($operation, ['dry_run' => true]));
        self::assertSame([['boolean'], []], [RunnerInput::types($operation, 'all'), RunnerInput::types($operation, 'row')]);
    }
}
