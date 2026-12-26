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

use Milpa\AppRuntime\Console\ConsoleHouse;
use Milpa\AppRuntime\Console\HouseDoctor;
use Milpa\AppRuntime\Web\PasskeyPlugin;
use Milpa\AppRuntime\Proposals\ProposalStore;
use Milpa\AppRuntime\Support\BootProbe;
use Milpa\Command\Effect\Authority;
use Milpa\Command\Effect\EffectProfile;
use Milpa\Command\Effect\Externality;
use Milpa\Command\Effect\Mutation;
use Milpa\Command\Effect\Reversibility;
use Milpa\Command\Operation;
use PHPUnit\Framework\TestCase;

/** `coa doctor`: the graph, what is declared twice, what waits for a person, and whether the house boots. */
final class HouseDoctorTest extends TestCase
{
    use OpensAConsole;

    /** @var list<array<string, mixed>> what the line about containment was given */
    private array $declared = [];

    /** @param array<string, bool|string> $boots what a fresh process answers */
    private function doctor(?ConsoleHouse $house = null, array $boots = ['ok' => true]): HouseDoctor
    {
        file_put_contents($this->root . '/observe.php', '<?php file_put_contents(__DIR__ . "/var/asked", "1"); echo "@@house-observe " . ' . var_export((string) json_encode($boots), true) . ' . "\n";');

        @mkdir($this->root . '/vendor');
        file_put_contents($this->root . '/vendor/autoload.php', "<?php\n"); // the probe asks for it before it starts a process

        return new HouseDoctor($house ?? $this->house(), new BootProbe(script: $this->root . '/observe.php'), function (array $app): string {
            $this->declared[] = $app;

            return '  · what contains this house';
        });
    }

    /** @param list<class-string|string> $plugins */
    private function declares(array $plugins): void
    {
        file_put_contents($this->root . '/config/plugins.php', '<?php return ' . var_export($plugins, true) . ';');
    }

    public function testAnAppThatDeclaresNoPluginsIsNotDiagnosed(): void
    {
        self::assertSame([1, "✗ no config/plugins.php — this app declares no plugins\n"], $this->said($this->doctor()->report(...)));
    }

    public function testAHouseWithNothingToSayGetsItsGraphAndItsContainment(): void
    {
        $this->declares([AShelf::class]);
        file_put_contents($this->root . '/config/app.php', '<?php return ["agent" => ["contained" => "user"]];');

        [$exit, $said] = $this->said($this->doctor()->report(...));

        self::assertSame(0, $exit, $said);
        self::assertSame("coa doctor · 1 plugin(s) declared\n\n  " . str_pad('AShelf', 22) . ' provee: ' . str_pad('—', 24) . " pide: —\n\n\n✓ el grafo cierra\n  · what contains this house\n", $said);
        self::assertSame([['agent' => ['contained' => 'user']]], $this->declared, 'what the house declares is what the line is given');
    }

    public function testAGraphThatDoesNotCloseIsTaughtAndNoProcessIsStartedForIt(): void
    {
        $this->declares([AThirstyPlugin::class, 'App\\Nobody\\Wrote']);

        [$exit, $said] = $this->said($this->doctor()->report(...));

        self::assertSame(1, $exit);
        self::assertStringContainsString('  ✗ App\\Nobody\\Wrote', $said);
        self::assertStringContainsString('provee: thirst ', $said);
        self::assertStringContainsString("pide: water.supply\n", $said);
        self::assertStringContainsString("  ✗ nadie provee «water.supply»\n", $said);
        self::assertStringContainsString("\n  MILPA_CAPABILITY_MISSING: ", $said);
        foreach (['    why:   ', '    fix:   ', '    action: {"type":', '    learn: https://'] as $taught) {
            self::assertStringContainsString("\n" . $taught, $said);
        }
        self::assertStringContainsString("✗ esta app no va a arrancar así\n", $said);
        self::assertFileDoesNotExist($this->root . '/var/asked', 'the graph already said why');
    }

    public function testAHouseThatDoesNotBootFailsWhateverItsGraphSays(): void
    {
        $this->declares([]);

        [$exit, $said] = $this->said($this->doctor(boots: ['ok' => false, 'error' => 'it broke'])->report(...));

        self::assertSame(1, $exit);
        self::assertStringEndsWith("✓ el grafo cierra\n  · what contains this house\n✗ this house does not boot: it broke\n", $said);
    }

    public function testWhatIsInstalledAndUnwiredAndWhatWaitsForAPersonAreSaid(): void
    {
        $this->declares([]);
        mkdir($this->root . '/vendor/composer', 0o777, true);
        file_put_contents($this->root . '/config/operations.php', "<?php\n\nreturn [\n];\n");
        file_put_contents($this->root . '/vendor/composer/installed.json', (string) json_encode(['packages' => [
            ['name' => 'lab/shelf', 'version' => '1.0.0', 'extra' => ['milpa' => ['capability' => ['id' => 'shelf', 'title' => 'Shelf', 'operations' => ['Lab\\Shelf\\ShelfOperations']]]]],
            ['name' => 'lab/plain', 'version' => '1.0.0'],
        ]]));
        $raised = (new ProposalStore($this->root))->raise(['category' => 'contract_gap', 'title' => 't', 'summary' => 's', 'affectedRef' => 'r', 'observedEvidence' => 'e', 'proposedChange' => 'c', 'tradeoff' => 't', 'workaroundUsed' => 'w']);
        self::assertTrue($raised['ok'] ?? false, (string) json_encode($raised));

        [$exit, $said] = $this->said($this->doctor()->report(...));

        self::assertSame(0, $exit, 'none of it is a failure');
        self::assertStringContainsString('  ! Capability lab/shelf is installed but unwired: Lab\\Shelf\\ShelfOperations', $said);
        self::assertStringNotContainsString('lab/plain', $said);
        self::assertStringContainsString("  ! 1 open agent proposal(s) awaiting human review — run: php bin/coa proposals:list\n\n", $said);
    }

    public function testATemplateTheNextUpdateWouldBreakIsAWarningAndFailsNothing(): void
    {
        $this->declares([]);
        is_dir($this->root . '/vendor/composer') || mkdir($this->root . '/vendor/composer', 0o777, true);
        is_dir($this->root . '/public') || mkdir($this->root . '/public');
        file_put_contents($this->root . '/public/index.php', '<?php $psr17 = new Psr17Factory(); $r = (new ServerRequestCreator($psr17, $psr17, $psr17, $psr17))->fromGlobals();');
        foreach (['v0.6.0' => 1, 'v0.8.1' => 0] as $version => $times) {
            file_put_contents($this->root . '/vendor/composer/installed.json', (string) json_encode(['packages' => [['name' => 'milpa/http', 'version' => $version]]]));
            [$exit, $said] = $this->said($this->doctor()->report(...));

            self::assertSame(0, $exit, $said);
            self::assertSame($times, substr_count($said, '  ! public/index.php answers with the installed milpa/http'), $said);
        }
    }

    public function testAPromiseNobodyCanKeepIsSaidAfterTheVerdictAndFailsNothing(): void
    {
        $this->declares([]);
        $promises = new Operation(name: 'shelf.put', description: 'd', handler: static fn (): array => [], mutating: true, effects: new EffectProfile(
            Mutation::Persistent,
            Externality::None,
            Reversibility::Guaranteed,
            Authority::WriteAsUser,
            rollbackContract: 'shelf.unput',
        ));

        [$exit, $said] = $this->said($this->doctor($this->house($promises))->report(...));

        self::assertSame(0, $exit);
        self::assertStringContainsString("\n\n  promesas de reversa que esta app no puede cumplir:\n  ✗ shelf.put promises «guaranteed» and names «shelf.unput»", $said);
    }

    public function testPromisesNobodyCouldReadAreNotPromisesKept(): void
    {
        $this->declares([]);
        $house = new ConsoleHouse($this->root, static fn (): never => throw new \LogicException('not asked'), static fn (): never => throw new \RuntimeException('no table'), static fn (): null => null);

        [$exit, $said] = $this->said($this->doctor($house)->report(...));

        self::assertSame(0, $exit);
        self::assertStringEndsWith("\n\n  ? no se pudieron leer las promesas de reversa: no table\n", $said);
    }

    /** What nobody wrote is a warning; what the process serving the house adds is a fact, and nothing to mend. */
    public function testTheOriginsNobodyWroteWarnAndTheOnesOfTheServerInform(): void
    {
        $this->declares([PasskeyPlugin::class]);
        file_put_contents($this->root . '/config/app.php', '<?php return ["passkey" => ["rpId" => "localhost"]];');
        $before = getenv(PasskeyPlugin::SERVED_ORIGINS_ENV);
        putenv(PasskeyPlugin::SERVED_ORIGINS_ENV . '=http://localhost:8899');
        try {
            [$exit, $said] = $this->said($this->doctor()->report(...));
        } finally {
            putenv($before === false ? PasskeyPlugin::SERVED_ORIGINS_ENV : PasskeyPlugin::SERVED_ORIGINS_ENV . '=' . $before);
        }

        self::assertSame(0, $exit, $said);
        self::assertMatchesRegularExpression('/^  ! passkey\.origins /m', $said);
        self::assertMatchesRegularExpression('/^  · .*http:\/\/localhost:8899/m', $said);
    }

    public function testAKeyDeclaredTwiceSaysWhichOneWins(): void
    {
        $this->declares([AShelf::class]);
        file_put_contents($this->root . '/config/app.php', '<?php return ["ai" => ["model" => "one"]];');
        mkdir($this->root . '/.milpa');
        file_put_contents($this->root . '/.milpa/agent.json', '{"ai": {"model": "two"}}');

        [$exit, $said] = $this->said($this->doctor()->report(...));

        self::assertSame(0, $exit);
        self::assertStringContainsString("  ! «ai.model» está en config/app.php Y en .milpa/agent.json — gana el segundo\n\n  AShelf ", $said);
    }
}
