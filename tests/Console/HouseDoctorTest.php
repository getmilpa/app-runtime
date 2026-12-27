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
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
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
        self::assertStringEndsWith("\n\n  ? no se pudieron leer las promesas de reversa: no table\n\n  ? what works in this house could not be read: no table\n", $said);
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

    /** The entry every release up to 0.59.3 carried, under a milpa/http that answers 404 to it. */
    private function answers404(): void
    {
        foreach (['vendor/composer', 'public'] as $dir) {
            is_dir($this->root . '/' . $dir) || mkdir($this->root . '/' . $dir, 0o777, true);
        }
        file_put_contents($this->root . '/public/index.php', '<?php $psr17 = new Psr17Factory(); $r = (new ServerRequestCreator($psr17, $psr17, $psr17, $psr17))->fromGlobals();');
        file_put_contents($this->root . '/vendor/composer/installed.json', (string) json_encode(['packages' => [['name' => 'milpa/http', 'version' => 'v0.8.2']]]));
    }

    /**
     * @param list<string> $typed
     *
     * @return array{int, array<string, mixed>} the exit, and the one document it printed
     */
    private function document(HouseDoctor $doctor, array $typed = ['--json']): array
    {
        [$exit, $said] = $this->said(static fn (): int => $doctor->report($typed));
        self::assertSame(1, substr_count($said, "\n"), $said);

        return [$exit, (array) json_decode($said, true, flags: \JSON_THROW_ON_ERROR)];
    }

    /** `coa update` reads this exit as its boot check, so it goes on meaning what it meant: the house boots. */
    public function testAHouseThatBootsWithoutServiceIsToldAndFailsOnlyWhereItWasAskedTo(): void
    {
        $this->declares([]);
        $this->answers404();

        [$exit, $said] = $this->said($this->doctor()->report(...));

        self::assertSame(0, $exit, $said);
        self::assertStringContainsString("✓ el grafo cierra\n", $said);
        self::assertStringContainsString("\n\n  what leaves this house without service:\n  ✗ public/index.php builds its request with ServerRequestCreator alone", $said);
        self::assertStringEndsWith("\n  run with --ci to fail on service unavailability\n", $said);
        self::assertSame(1, substr_count($said, 'every route answers 404'), 'one cause is said once, whoever found it');
        self::assertStringNotContainsString('! public/index.php', $said);

        [$exit, $said] = $this->said(fn (): int => $this->doctor()->report(['--ci']));

        self::assertSame(1, $exit, $said);
        self::assertStringContainsString('  ✗ public/index.php builds its request', $said);
        self::assertStringNotContainsString('--ci', $said, 'it was already asked for');
    }

    /** What can be better is not what is broken: with all of it at once, the service is healthy. */
    public function testNoAdviceFailsCi(): void
    {
        $this->declares([]);
        mkdir($this->root . '/vendor/composer', 0o777, true);
        mkdir($this->root . '/src/Plugins/OperationsHttpPlugin', 0o777, true);
        file_put_contents($this->root . '/src/Plugins/OperationsHttpPlugin/OperationsHttpPlugin.php', '<?php foreach (Operations::declared($c, $d, $root) as $operation) {}');
        file_put_contents($this->root . '/config/operations.php', "<?php\n\nreturn [\n];\n");
        file_put_contents($this->root . '/vendor/composer/installed.json', (string) json_encode(['packages' => [
            ['name' => 'lab/shelf', 'version' => '1.0.0', 'extra' => ['milpa' => ['capability' => ['id' => 'shelf', 'title' => 'Shelf', 'operations' => ['Lab\\Shelf\\ShelfOperations']]]]],
        ]]));
        (new ProposalStore($this->root))->raise(['category' => 'contract_gap', 'title' => 't', 'summary' => 's', 'affectedRef' => 'r', 'observedEvidence' => 'e', 'proposedChange' => 'c', 'tradeoff' => 't', 'workaroundUsed' => 'w']);

        [$exit, $said] = $this->said(fn (): int => $this->doctor()->report(['--ci']));

        self::assertSame(0, $exit, $said);
        foreach (['is installed but unwired', 'awaiting human review', 'builds every operation of the house on each request'] as $advice) {
            self::assertSame(1, substr_count($said, $advice), $advice);
        }
        self::assertStringNotContainsString('✗', $said);

        file_put_contents($this->root . '/config/http.php', '<?php return ["expose" => ["*"]];');
        [$exit, $said] = $this->said(fn (): int => $this->doctor()->report(['--ci']));
        self::assertSame(0, $exit, $said);
        self::assertSame(1, substr_count($said, "  · config/http.php exposes '*', which builds the whole catalogue on each request. If this house"), $said);
        self::assertStringNotContainsString('✗', $said);

        [$exit, $document] = $this->document($this->doctor(), ['--json', '--ci']);
        self::assertSame([0, true, true], [$exit, $document['ok'], $document['ci_ok']]);
        self::assertSame('forced_wildcard', $document['adoption'][0]['status']);
    }

    /** What stopped `coa doctor` stops `coa doctor --ci` too. */
    public function testCiFailsOnWhateverAlreadyFailed(): void
    {
        $this->declares([AThirstyPlugin::class]);
        self::assertSame(1, $this->said(fn (): int => $this->doctor()->report(['--ci']))[0]);

        $this->declares([]);
        [$exit, $said] = $this->said(fn (): int => $this->doctor(boots: ['ok' => false, 'error' => 'it broke'])->report(['--ci']));
        self::assertSame(1, $exit);
        self::assertStringEndsWith("✗ this house does not boot: it broke\n", $said);

        self::assertSame(0, $this->said(fn (): int => $this->doctor()->report(['--ci']))[0], 'control');
    }

    public function testTheWholeDiagnosisIsOneDocument(): void
    {
        $this->declares([AShelf::class]);
        file_put_contents($this->root . '/config/app.php', '<?php echo "noise\n"; return ["ai" => ["model" => "one"]];');
        file_put_contents($this->root . '/config/http.php', '<?php echo "more noise\n"; return [];');
        mkdir($this->root . '/.milpa');
        file_put_contents($this->root . '/.milpa/agent.json', '{"ai": {"model": "two"}}');

        [$exit, $document] = $this->document($this->doctor());

        self::assertSame(0, $exit);
        self::assertSame(['ok', 'ci_ok', 'boots', 'boot_error', 'plugins', 'unreadable', 'missing', 'errors', 'service_issues', 'warnings', 'notes', 'adoption', 'rollback_debt', 'readiness'], array_keys($document));
        self::assertSame([true, true, true, null], [$document['ok'], $document['ci_ok'], $document['boots'], $document['boot_error']]);
        self::assertSame(['AShelf'], array_column($document['plugins'], 'name'));
        self::assertSame(['«ai.model» está en config/app.php Y en .milpa/agent.json — gana el segundo'], $document['warnings'], 'without the mark a terminal needs');
        self::assertSame(['what contains this house'], $document['notes']);
        self::assertSame(['selective_http_operations'], array_column($document['adoption'], 'capability'));
        foreach (['unreadable', 'missing', 'errors', 'service_issues', 'rollback_debt'] as $empty) {
            self::assertSame([], $document[$empty], $empty);
        }
    }

    /** Both answers are always in the document; the exit is the one that was asked for. */
    public function testTheDocumentCarriesTheServiceAndTheExitIsTheOneAskedFor(): void
    {
        $this->declares([]);
        $this->answers404();

        [$exit, $document] = $this->document($this->doctor());
        self::assertSame([0, true, false, true], [$exit, $document['ok'], $document['ci_ok'], $document['boots']]);
        self::assertSame([['http_entry_mismatch', 'public/index.php']], array_map(static fn (array $issue): array => [$issue['code'], $issue['file']], $document['service_issues']));
        self::assertSame([], $document['warnings'], 'the doctor of the tools says it as a warning too, and once is enough');

        self::assertSame([1, $document], $this->document($this->doctor(), ['--ci', '--json']));
    }

    public function testAHouseThatDoesNotBootSaysWhyInTheDocumentAndOneThatWasNotAskedSaysNeither(): void
    {
        $this->declares([]);
        [$exit, $document] = $this->document($this->doctor(boots: ['ok' => false, 'error' => 'it broke']));
        self::assertSame([1, false, false, false, 'it broke', null], [$exit, $document['ok'], $document['ci_ok'], $document['boots'], $document['boot_error'], $document['rollback_debt']]);

        unlink($this->root . '/var/asked');
        $this->declares([AThirstyPlugin::class, 'App\\Nobody\\Wrote']);
        [$exit, $document] = $this->document($this->doctor());
        self::assertSame([1, false, false, null, null, null], [$exit, $document['ok'], $document['ci_ok'], $document['boots'], $document['boot_error'], $document['rollback_debt']]);
        self::assertSame(['water.supply'], array_column($document['missing'], 'id'));
        self::assertStringContainsString('App\\Nobody\\Wrote', $document['unreadable'][0]);
        self::assertSame('MILPA_CAPABILITY_MISSING', $document['errors'][0]['code']);
        self::assertFileDoesNotExist($this->root . '/var/asked', 'the graph already said why');
    }

    /** Owing nothing and not having been able to ask must not look alike, in a document either. */
    public function testTheDebtOfThisHouseIsListedAndOneNobodyCouldReadIsNotZero(): void
    {
        $this->declares([]);
        $promises = new Operation(name: 'shelf.put', description: 'd', handler: static fn (): array => [], mutating: true, effects: new EffectProfile(
            Mutation::Persistent,
            Externality::None,
            Reversibility::Guaranteed,
            Authority::WriteAsUser,
            rollbackContract: 'shelf.unput',
        ));
        [$exit, $document] = $this->document($this->doctor($this->house($promises)), ['--ci', '--json']);
        self::assertSame(0, $exit, 'a debt is not a failure');
        self::assertCount(1, $document['rollback_debt']);
        self::assertStringStartsWith('shelf.put promises «guaranteed»', $document['rollback_debt'][0]);

        $house = new ConsoleHouse($this->root, static fn (): never => throw new \LogicException('not asked'), static fn (): never => throw new \RuntimeException('no table'), static fn (): null => null);
        [$exit, $document] = $this->document($this->doctor($house), ['--ci', '--json']);
        self::assertSame(0, $exit);
        self::assertNull($document['rollback_debt']);
        self::assertSame(['no se pudieron leer las promesas de reversa: no table', 'what works in this house could not be read: no table'], $document['warnings']);
    }

    public function testAnAppThatDeclaresNoPluginsIsADocumentToo(): void
    {
        self::assertSame([1, ['ok' => false, 'ci_ok' => false, 'error' => 'no config/plugins.php — this app declares no plugins']], $this->document($this->doctor()));
    }

    /** @return iterable<string, array{list<string>, string}> */
    public static function slips(): iterable
    {
        $flags = 'Nothing ran. Its flags: --ci, --json.';
        yield 'a flag nobody declared' => [['--strict'], '«doctor» has no flag --strict. ' . $flags];
        yield 'one letter away' => [['--ci', '--jsom=1'], '«doctor» has no flag --jsom. ' . $flags];
        yield 'one dash' => [['-ci'], '«doctor» has no flag -ci. ' . $flags];
        yield 'a value' => [['--ci=false'], '--ci takes no value: it is there or it is not. Nothing ran.'];
        yield 'a word' => [['ci'], '«doctor» takes no words and got «ci». ' . $flags];
        yield 'an empty word' => [[''], '«doctor» takes no words and got «». ' . $flags];
    }

    /** @param list<string> $typed */
    #[DataProvider('slips')]
    public function testASlipIsRefusedBeforeAnythingIsDiagnosed(array $typed, string $why): void
    {
        $this->declares([]);

        self::assertSame([1, '✗ ' . $why . "\n"], $this->said(fn (): int => $this->doctor()->report($typed)));
        self::assertSame([1, ['ok' => false, 'ci_ok' => false, 'error' => $why]], $this->document($this->doctor(), ['--json', ...$typed]));
        self::assertFileDoesNotExist($this->root . '/var/asked');
    }

    /** A newer milpa/devtools gives its own rows (`serviceIssues`), and one this runtime knows nothing of stops CI too. */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testWhatTheToolsCallUnavailableIsHeardOnce(): void
    {
        self::assertFalse(class_exists(\Milpa\DevTools\Doctor\AppDoctor::class, false), 'the stand-ins of this process come first');
        eval('namespace Milpa\DevTools\Doctor;
            final class DoctorReport {
                public array $plugins = [], $unreadable = [], $missing = [], $errors = [];
                public array $warnings = ["public/index.php is down. Mend it", "the queue is down. Start it", "something else"];
                public array $serviceIssues = [
                    ["code" => "http_entry_mismatch", "severity" => "unavailable", "file" => "public/index.php", "message" => "public/index.php is down", "action" => "Mend it"],
                    ["code" => "queue_down", "severity" => "unavailable", "file" => "config/queue.php", "message" => "the queue is down", "action" => "Start it"],
                    "not a row",
                    ["code" => "half a row"],
                ];
                public function ok(): bool { return true; }
            }
            final class AppDoctor { public function diagnose(array $classes, string $root): DoctorReport { return new DoctorReport(); } }');
        $this->declares([]);
        $this->answers404();

        [$exit, $document] = $this->document($this->doctor(), ['--ci', '--json']);

        self::assertSame(1, $exit);
        self::assertSame(['public/index.php', 'config/queue.php'], array_column($document['service_issues'], 'file'));
        self::assertStringContainsString('ServerRequestCreator', $document['service_issues'][0]['message'], 'of one cause, the row of this runtime: it reads the birth record');
        self::assertSame(['something else'], $document['warnings']);
    }
}
