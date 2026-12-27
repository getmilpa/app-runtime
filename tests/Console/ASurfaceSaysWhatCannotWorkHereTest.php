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

namespace Milpa\AppRuntime\Tests\Console;

use Milpa\AppRuntime\Support\BootProbe;
use Milpa\AppRuntime\Console\ConsoleHelp;
use Milpa\AppRuntime\Console\ConsoleHouse;
use Milpa\AppRuntime\Console\HouseDoctor;
use Milpa\AppRuntime\Console\McpCommand;
use Milpa\AppRuntime\Operations\AgentOperations;
use Milpa\AppRuntime\Operations\Conditions;
use Milpa\AppRuntime\Readiness\ReadinessChecks;
use Milpa\AppRuntime\Support\AppKernel;
use Milpa\AppRuntime\Support\Operations;
use Milpa\AppRuntime\Web\LivePlugin;
use Milpa\AppRuntime\Web\Unmounted;
use Milpa\Command\Operation;
use Milpa\Runtime\Kernel;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Every surface that lists what this house has says which of it cannot work here, why, and what mends it (greenhouse
 * decisions/0674). None of them leaves it out: only a turn does.
 *
 * @guards `coa list`, its document, the list of an MCP server, the agent's catalogue and `coa doctor`, in a house with
 *         the live door closed, open, and with a check that breaks
 *
 * @refuses an operation missing from a list because it cannot work; a mark or a line where nothing is missing; a value
 *          of the configuration in any of them, also when a check repeats one
 *
 * @subject-in milpa/app-runtime
 */
#[CoversClass(ConsoleHelp::class)]
#[CoversClass(ConsoleHouse::class)]
#[CoversClass(HouseDoctor::class)]
#[CoversClass(McpCommand::class)]
final class ASurfaceSaysWhatCannotWorkHereTest extends TestCase
{
    use OpensAConsole;

    private const NEED_THE_WIRE = ['component:define', 'screen:declare', 'screen:observe'];

    private ?\Closure $check = null;

    /**
     * A house on disk with the live door in it.
     *
     * @param array<string, mixed>     $live
     * @param (\Closure(): mixed)|null $check instead of the one the live door brings
     */
    private function live(array $live, ?\Closure $check = null): void
    {
        $this->boots(LivePlugin::class);
        file_put_contents($this->root . '/config/app.php', '<?php return ' . var_export(['live' => $live], true) . ';');
        file_put_contents($this->root . '/config/plugins.php', '<?php return [\\' . LivePlugin::class . '::class];');
        mkdir($this->root . '/vendor');
        touch($this->root . '/vendor/autoload.php');
        file_put_contents($this->root . '/observe.php', '<?php echo "@@house-observe " . json_encode(["ok" => true]) . "\n";');
        $this->check = $check;
    }

    /** That house as a new process finds it. */
    private function thisHouse(): ConsoleHouse
    {
        $kernel = AppKernel::boot($this->root);
        if ($this->check !== null) {
            (new \ReflectionProperty(ReadinessChecks::class, 'checks'))->setValue(ReadinessChecks::in($kernel->container()), [Unmounted::CONDITION => $this->check]);
        }

        return new ConsoleHouse($this->root, static fn (): Kernel => $kernel, fn (): array => Operations::all($kernel, $this->root), static fn (): null => null);
    }

    /** @return array<string, mixed> */
    private function document(\Closure $act): array
    {
        return json_decode($this->said($act)[1], true, 512, \JSON_THROW_ON_ERROR);
    }

    private function doctor(): HouseDoctor
    {
        return new HouseDoctor($this->thisHouse(), new BootProbe(script: $this->root . '/observe.php'), static fn (): string => '  · contained');
    }

    /** @return array<string, array<string, mixed>> what an MCP client is listed, by name */
    private function listed(): array
    {
        file_put_contents($this->root . '/var/in', '{"jsonrpc":"2.0","id":1,"method":"tools/list"}' . "\n");
        $streams = [fopen($this->root . '/var/in', 'r'), fopen($this->root . '/var/out', 'w'), fopen($this->root . '/var/err', 'w')];
        self::assertContainsOnlyResource($streams);
        self::assertSame(0, (new McpCommand($this->thisHouse(), 'mcp — ', static fn (): null => null, ...$streams))->run(['coa', 'mcp', '--child']), (string) file_get_contents($this->root . '/var/err'));

        return array_column(json_decode((string) file_get_contents($this->root . '/var/out'), true, 512, \JSON_THROW_ON_ERROR)['result']['tools'], null, 'name');
    }

    /** @return array<string, array<string, mixed>> the catalogue of the agent, by name */
    private function catalogue(): array
    {
        return array_column((new AgentOperations($this->thisHouse()->container()))->catalogueFor([])['tools'], null, 'name');
    }

    public function testTheTerminalMarksThemAndSaysOnceWhatTheyLack(): void
    {
        $this->live([]);
        [$exit, $said] = $this->said((new ConsoleHelp($this->thisHouse()))->all(...));

        self::assertSame(0, $exit);
        foreach (self::NEED_THE_WIRE as $command) {
            self::assertMatchesRegularExpression('/^  ' . $command . ' .*  \[inoperante\]$/m', $said);
        }
        self::assertSame(3, substr_count($said, '[inoperante]'));
        self::assertMatchesRegularExpression('/^  screen:types .*[^\]]$/m', $said, 'what works is not marked');
        self::assertStringContainsString("Listed and not working here now:\n  screen:declare, screen:observe, component:define\n    live.registry_mounted: the live wire has no secret, so it stayed closed on purpose\n    remedy: declare one (", $said);
        self::assertSame(1, substr_count($said, 'live.registry_mounted'));
    }

    public function testTheDocumentOfTheTerminalSaysItOfEveryCommand(): void
    {
        $this->live([]);
        $document = $this->document((new ConsoleHelp($this->thisHouse()))->document(...));
        $rows = array_column([...$document['read'], ...$document['change']], null, 'command');

        self::assertSame(self::NEED_THE_WIRE, self::having($rows, 'inoperante'));
        self::assertSame('operativa', $rows['screen:types']['availability']);
        self::assertArrayNotHasKey('missing', $rows['screen:types']);
        self::assertSame([Unmounted::CONDITION], array_column($rows['screen:declare']['missing'], 'condition'));
    }

    public function testAnMcpClientIsListedThemWithWhatTheyLack(): void
    {
        $this->live([]);
        $tools = $this->listed();

        self::assertSame(['operativa'], array_values(array_unique(array_column(array_column(array_diff_key($tools, array_flip(['component_define', 'screen_declare', 'screen_observe'])), '_meta'), 'milpa/availability'))));
        self::assertArrayNotHasKey('milpa/missing', $tools['screen_types']['_meta']);
        foreach (['component_define', 'screen_declare', 'screen_observe'] as $tool) {
            self::assertSame('inoperante', $tools[$tool]['_meta']['milpa/availability']);
            self::assertStringContainsString('--key=live.secret', $tools[$tool]['_meta']['milpa/missing'][0]['remedy']);
            // Most clients hand their model the description and nothing else.
            self::assertStringEndsWith(' [inoperante: the live wire has no secret, so it stayed closed on purpose]', $tools[$tool]['description']);
        }
        self::assertSame(array_column($this->thisHouse()->operations(), 'description', 'name')['screen:list'], $tools['screen_list']['description'], 'what works is described as before');
    }

    public function testTheCatalogueOfTheAgentHasThemWithWhatTheyLack(): void
    {
        $this->live([]);
        $tools = $this->catalogue();

        self::assertSame(['component_define', 'screen_declare', 'screen_observe'], self::having($tools, 'inoperante'));
        self::assertSame('operativa', $tools['screen_types']['availability']);
        self::assertSame([Unmounted::CONDITION], array_column($tools['screen_declare']['missing'], 'condition'));
    }

    public function testTheDoctorSaysWhichCannotWorkAndHowManyCan(): void
    {
        $this->live([]);
        [$exit, $said] = $this->said($this->doctor()->report(...));
        $working = \count($this->thisHouse()->operations()) - 3;

        self::assertSame(0, $exit, 'a house that lacks something is not a broken house');
        self::assertStringContainsString("\n\n  what this house lists: {$working} operativa · 3 inoperante · 0 desconocida\n  ! screen:declare, screen:observe, component:define — inoperante\n      live.registry_mounted: the live wire has no secret, so it stayed closed on purpose\n      remedy: declare one (", $said);

        $document = $this->document(fn (): int => $this->doctor()->report(['--json']));
        self::assertTrue($document['ok']);
        self::assertSame(self::NEED_THE_WIRE, self::sorted(array_column($document['readiness']['inoperante'], 'name')));
        self::assertContains('screen:types', $document['readiness']['operativa']);
        self::assertCount($working, $document['readiness']['operativa']);
    }

    /** The control: the same house with its secret says nothing of it anywhere, and lists the same three. */
    public function testWithTheSecretNothingIsMarked(): void
    {
        $this->live(['secret' => str_repeat('k', 32)]);
        $everywhere = $this->everywhere();

        self::assertStringNotContainsString('inoperante', str_replace('"inoperante":[]', '', $everywhere));
        self::assertStringNotContainsString(Unmounted::CONDITION, $everywhere);
        self::assertStringNotContainsString('what this house lists', $everywhere, 'a report that prints a heading to say nothing is a report people skip');
        foreach ([$this->listed(), $this->catalogue()] as $tools) {
            self::assertSame([], array_diff(['component_define', 'screen_declare', 'screen_observe', 'screen_draft'], array_keys($tools)));
        }
    }

    /** A check that breaks is seen in the diagnosis, and what it threw is not. */
    public function testACheckThatBreaksIsSaidAsNotKnown(): void
    {
        $this->live([], static fn (): never => throw new \RuntimeException('FAKE-SENTINEL'));

        self::assertSame(['component_define', 'screen_declare', 'screen_observe'], self::having($this->catalogue(), 'desconocida'));
        self::assertSame('desconocida', $this->listed()['screen_declare']['_meta']['milpa/availability']);
        [, $said] = $this->said($this->doctor()->report(...));
        self::assertStringContainsString("— desconocida\n      live.registry_mounted: its check failed (RuntimeException), so nobody here can tell\n", $said);
        self::assertStringContainsString('0 inoperante · 3 desconocida', $said);
        [, $list] = $this->said((new ConsoleHelp($this->thisHouse()))->all(...));
        self::assertSame(3, substr_count($list, '[desconocida]'));
        self::assertStringContainsString("    live.registry_mounted: its check failed (RuntimeException), so nobody here can tell\n\n  Also:", $list, 'a cause with no remedy');
        self::assertStringNotContainsString('SENTINEL', $this->everywhere());
    }

    /**
     * Control (d) of the decision, on every surface.
     *
     * @param array<string, mixed> $live
     */
    #[DataProvider('secrets')]
    public function testNoSurfaceRepeatsAnyPartOfTheSecret(array $live, ?\Closure $check, bool $kept): void
    {
        if ($kept) {
            mkdir($this->root . '/.milpa');
            file_put_contents($this->root . '/.milpa/secrets.json', (string) json_encode(['live' => ['secret' => 'FAKE-SENTINEL']]));
        }
        $this->live($live, $check);
        $types = array_column($this->thisHouse()->operations(), null, 'name')['screen:types'];

        self::assertStringNotContainsString('SENTINEL', $this->everywhere() . json_encode(($types->handler)([])));
    }

    /** @return iterable<string, array{array<string, mixed>, ?\Closure, bool}> */
    public static function secrets(): iterable
    {
        yield 'too short to sign with, so the wire is closed with a value there' => [['secret' => 'FAKE-SENTINEL'], null, false];
        yield 'long enough, so it is open' => [['secret' => 'FAKE-SENTINEL-' . str_repeat('x', 40)], null, false];
        yield 'kept where the house keeps its secrets, and a check repeats it' => [[], static fn (): array => ['reason' => 'the secret FAKE-SENTINEL is short', 'remedy' => 'replace FAKE-SENTINEL'], true];
    }

    /** The doctor explains houses that cannot be read, so a table nobody could compose is said and breaks nothing. */
    public function testAHouseWhoseOperationsCannotBeReadIsNotOneWhereEverythingWorks(): void
    {
        $this->live([]);
        $house = new ConsoleHouse($this->root, static fn (): never => throw new \LogicException('not asked'), static fn (): never => throw new \RuntimeException('no table'), static fn (): null => null);
        $doctor = new HouseDoctor($house, new BootProbe(script: $this->root . '/observe.php'), static fn (): string => '  · contained');

        [$exit, $said] = $this->said($doctor->report(...));
        self::assertSame(0, $exit);
        self::assertStringContainsString('  ? what works in this house could not be read: no table', $said);
        self::assertNull($this->document(static fn (): int => $doctor->report(['--json']))['readiness']);
    }

    /** Nobody is asked what works in a house that does not start. */
    public function testAHouseThatDoesNotBootIsNotAsked(): void
    {
        $this->live([]);
        file_put_contents($this->root . '/observe.php', '<?php echo "@@house-observe " . json_encode(["ok" => false, "error" => "no"]) . "\n";');
        $house = new ConsoleHouse($this->root, static fn (): never => throw new \LogicException('not asked'), static fn (): never => throw new \RuntimeException('no table'), static fn (): null => null);
        $doctor = new HouseDoctor($house, new BootProbe(script: $this->root . '/observe.php'), static fn (): string => '  · contained');

        $document = $this->document(static fn (): int => $doctor->report(['--json']));
        self::assertSame([false, null], [$document['boots'], $document['readiness']]);
        self::assertStringNotContainsString('what works in this house', json_encode($document['warnings'], \JSON_THROW_ON_ERROR));
    }

    /** The name in the list is the one that is typed, whatever the operation is called. */
    public function testAStateIsFoundByTheNameACommandIsTypedWith(): void
    {
        $house = $this->house(new Operation(name: 'garden_wet', description: 'Water it.', handler: static fn (): array => [], preconditions: Conditions::of(['water.on' => 'the tap is open'])));
        ReadinessChecks::in($house->container())->register('water.on', static fn (): array => ['reason' => 'the tap is closed']);

        [, $said] = $this->said((new ConsoleHelp($house))->all(...));
        self::assertStringContainsString("  garden:wet  Water it.  [inoperante]\n", $said);
        self::assertStringContainsString("Listed and not working here now:\n  garden:wet\n    water.on: the tap is closed\n\n", $said);
        self::assertSame('inoperante', $this->document((new ConsoleHelp($house))->document(...))['read'][0]['availability'] ?? null);
    }

    private function everywhere(): string
    {
        return $this->said((new ConsoleHelp($this->thisHouse()))->all(...))[1]
            . $this->said((new ConsoleHelp($this->thisHouse()))->document(...))[1]
            . $this->said($this->doctor()->report(...))[1]
            . $this->said(fn (): int => $this->doctor()->report(['--json']))[1]
            . json_encode([$this->listed(), $this->catalogue()], \JSON_UNESCAPED_SLASHES);
    }

    /**
     * @param array<string, array<string, mixed>> $rows
     *
     * @return list<string> the names whose row says that state
     */
    private static function having(array $rows, string $availability): array
    {
        return self::sorted(array_keys(array_filter($rows, static fn (array $row): bool => $row['availability'] === $availability)));
    }

    /**
     * @param list<string> $names
     *
     * @return list<string>
     */
    private static function sorted(array $names): array
    {
        sort($names);

        return $names;
    }
}
