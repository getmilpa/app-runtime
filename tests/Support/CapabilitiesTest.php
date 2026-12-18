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

namespace Milpa\AppRuntime\Tests\Support;

use Milpa\AppRuntime\Operations\CapabilityOperations;
use Milpa\AppRuntime\Support\Capabilities;
use Milpa\AppRuntime\Support\CapabilityComposerManifest;
use Milpa\AppRuntime\Support\CapabilityInstallPolicy;
use PHPUnit\Framework\TestCase;

/**
 * El contrato por el que un paquete se anuncia solo.
 *
 * Lo que se prueba aquí es el LECTOR del contrato, contra vendors falsos escritos en disco: es la
 * única forma de ejercitar «no está instalado» sin desinstalar nada. Que el contrato esté bien
 * DECLARADO en los seis paquetes reales lo prueba el gate `verify-capability-contract.php`, que mira
 * los `composer.json` de verdad — dos preguntas distintas, dos instrumentos.
 */
final class CapabilitiesTest extends TestCase
{
    private string $vendor;

    /** @var list<string> extra vendors created per test — each one its own tree */
    private array $extras = [];

    protected function setUp(): void
    {
        $this->vendor = sys_get_temp_dir() . '/milpa-cap-' . bin2hex(random_bytes(6));
        mkdir($this->vendor . '/composer', 0o775, true);
    }

    protected function tearDown(): void
    {
        @unlink($this->vendor . '/composer/installed.json');
        @rmdir($this->vendor . '/composer');
        @rmdir($this->vendor);
        foreach ($this->extras as $extra) {
            exec('rm -rf ' . escapeshellarg($extra));
        }
        $this->extras = [];
    }

    /**
     * A vendor SEPARATE from the main one — the tests where the before and the after of an
     * install must be different trees, because in real life they are.
     *
     * @param list<array<string, mixed>> $paquetes
     */
    private function otroVendorCon(array $paquetes): string
    {
        $dir = sys_get_temp_dir() . '/milpa-cap-otro-' . bin2hex(random_bytes(6));
        mkdir($dir . '/composer', 0o775, true);
        file_put_contents(
            $dir . '/composer/installed.json',
            json_encode(['packages' => $paquetes], \JSON_THROW_ON_ERROR),
        );
        $this->extras[] = $dir;

        return $dir;
    }

    /** @param array<int, mixed> $paquetes — mixed on purpose: some tests feed deliberate garbage */
    private function vendorCon(array $paquetes): string
    {
        file_put_contents(
            $this->vendor . '/composer/installed.json',
            json_encode(['packages' => $paquetes], \JSON_THROW_ON_ERROR),
        );

        return $this->vendor;
    }

    /** @return array<string, mixed> */
    private function paquete(string $nombre, string $id, string $puerto, string $briefing = ''): array
    {
        return [
            'name' => $nombre,
            'extra' => ['milpa' => ['capability' => [
                'id' => $id,
                'title' => 'lo que sea',
                'unlocks' => ['algo'],
                'provides' => [$puerto],
                'briefing' => $briefing,
            ]]],
        ];
    }

    /** Un paquete instalado que declara su capacidad se ve, con lo que él dice de sí mismo. */
    public function testAnInstalledPackageAnnouncesItself(): void
    {
        $v = $this->vendorCon([$this->paquete('milpa/agent', 'agent', 'agent.sessions')]);

        self::assertTrue(Capabilities::installed('agent', $v));
        self::assertArrayHasKey('milpa/agent', Capabilities::declaredBy($v));
    }

    /** Y uno que no está, no. */
    public function testAPackageThatIsNotThereIsNotInstalled(): void
    {
        $v = $this->vendorCon([]);

        self::assertFalse(Capabilities::installed('agent', $v));
        self::assertSame([], Capabilities::declaredBy($v));
    }

    /**
     * Un paquete SIN el bloque `extra.milpa` se ignora, sin romper nada.
     *
     * La mayoría de lo que hay en `vendor/` es de terceros y nunca va a declarar nada. Un lector que
     * se cayera ante eso haría el contrato inservible en la única app que importa: una real.
     */
    public function testPackagesWithoutTheContractAreSimplyIgnored(): void
    {
        $v = $this->vendorCon([
            ['name' => 'symfony/console'],       // de terceros: nunca va a declarar nada
            ['sin' => 'nombre'],                 // una entrada sin `name`
            'ni siquiera un objeto',             // y una que no es ni un mapa
            ['name' => 'milpa/mudo', 'extra' => ['milpa' => ['capability' => ['sin' => 'id']]]],
            $this->paquete('milpa/agent', 'agent', 'agent.sessions'),
        ]);

        self::assertSame(['milpa/agent'], array_keys(Capabilities::declaredBy($v)));
    }

    /**
     * DOS paquetes en el mismo puerto se ven los dos. **No es un error aquí.**
     *
     * Es la pregunta de Rod hecha prueba: si mañana `milpa/agent-postgres` guarda las sesiones en
     * otro lado, el sistema tiene que poder NOMBRAR a los dos. Quién gana lo decide la app al
     * registrar el servicio — ADR-0037 dice por qué este archivo no es el lugar para decidirlo.
     */
    public function testTwoPackagesOnTheSamePortAreBothVisible(): void
    {
        $v = $this->vendorCon([
            $this->paquete('milpa/agent', 'agent', 'agent.sessions'),
            $this->paquete('milpa/agent-postgres', 'agent-postgres', 'agent.sessions'),
        ]);

        self::assertSame(
            ['milpa/agent', 'milpa/agent-postgres'],
            Capabilities::ports($v)['agent.sessions'] ?? [],
        );
    }

    /** El contexto que el agente recibe sale de lo instalado, no de una lista del framework. */
    public function testTheAgentBriefingComesFromWhatIsInstalled(): void
    {
        $v = $this->vendorCon([
            $this->paquete('milpa/agent', 'agent', 'agent.sessions', 'Esta app guarda sesiones.'),
            $this->paquete('milpa/data', 'persistence', 'data.repository', 'Esta app persiste.'),
            $this->paquete('milpa/mudo', 'mudo', 'x'),
        ]);

        self::assertSame(['Esta app guarda sesiones.', 'Esta app persiste.'], Capabilities::briefing($v));
    }

    /**
     * Sin `installed.json` no se adivina.
     *
     * Un catálogo inventado enseñaría un camino que nadie recorrió, y el agente lo seguiría.
     */
    public function testWithoutAnInstalledJsonNothingIsInvented(): void
    {
        self::assertSame([], Capabilities::declaredBy($this->vendor));
        self::assertFalse(Capabilities::installed('agent', $this->vendor));
    }

    /** El estado separa lo puesto de lo que falta, y lo que falta trae su comando armado. */
    public function testStateSeparatesWhatIsInstalledFromWhatIsMissing(): void
    {
        $v = $this->vendorCon([$this->paquete('milpa/agent', 'agent', 'agent.sessions')]);

        $estado = Capabilities::state($v);

        self::assertSame(['milpa/agent'], array_column($estado['installed'], 'package'));
        $faltan = array_column($estado['available'], 'package');
        self::assertContains('milpa/auth', $faltan);
        self::assertNotContains('milpa/agent', $faltan);
        foreach ($estado['available'] as $fila) {
            // THE GOVERNED DOOR, in the catalogue (greenhouse decisions/0241). This used to assert
            // `composer require <package>` — the house offering the way past its own gate as if it
            // were the way in. What the operation RUNS is still composer; what it TEACHES is this.
            self::assertSame('php bin/coa capabilities:enable ' . $fila['package'] . ' --sign', $fila['command']);
        }
    }

    /** @return callable */
    private function enable(): callable
    {
        foreach ((new CapabilityOperations())->operations() as $o) {
            if ($o->name === 'capabilities:enable') {
                $h = $o->handler;
                self::assertIsCallable($h);

                return $h;
            }
        }
        self::fail('capabilities:enable no se ofrece');
    }

    /**
     * `dry_run` ensena el comando EXACTO y no corre nada.
     *
     * Es lo que hace que el consentimiento se de sobre algo legible en vez de sobre un nombre: quien
     * autoriza ve la misma linea que se va a ejecutar.
     */
    public function testDryRunShowsTheExactCommandAndRunsNothing(): void
    {
        /** @var array<string, mixed> $r */
        $r = ($this->enable())(['capability' => 'milpa/agent', 'dry_run' => true]);

        // En este monorepo agent ESTA puesto, asi que la respuesta correcta es «ya esta» y no un
        // comando: pedir dos veces no es un error, y decir que fallo mandaria a buscar otra via.
        self::assertTrue($r['ok'] ?? false);
        self::assertStringContainsString('already installed', (string) ($r['hint'] ?? ''));

        // Y sobre un vendor donde SI falta, ensena el comando exacto y no corre nada.
        $corrio = false;
        $seco = Capabilities::install(
            'milpa/agent',
            $this->vendorCon([]),
            static function (string $c) use (&$corrio): array {
                $corrio = true;
                return [0, []];
            },
            dryRun: true,
        );

        self::assertTrue($seco['ok']);
        self::assertSame('composer require milpa/agent', $seco['command']);
        self::assertTrue($seco['dry_run']);
        self::assertFalse($corrio, 'dry-run no corre nada');
    }

    /** Sin nombre, no adivina cual. */
    public function testWithoutANameItDoesNotGuess(): void
    {
        /** @var array<string, mixed> $r */
        $r = ($this->enable())([]);

        self::assertFalse($r['ok'] ?? true);
        self::assertStringContainsString('capability', (string) ($r['error'] ?? ''));
    }

    /** The operation wrapper travels whole: dry_run reaches install through the declared handler. */
    public function testTheEnableHandlerPassesDryRunThrough(): void
    {
        /** @var array<string, mixed> $r */
        $r = ($this->enable())(['capability' => 'milpa/definitely-not-a-package', 'dry_run' => true]);

        self::assertFalse($r['ok'] ?? true);
        self::assertIsArray($r['available'] ?? null, 'the refusal travels with the valid answers');
    }

    /**
     * Un nombre que no existe se rechaza CON las respuestas validas.
     *
     * Decir solo «desconocida» obliga a correr una segunda operacion para saber que se debio decir —
     * un paso mas para quien ya se equivoco una vez.
     */
    public function testAnUnknownNameIsRefusedWithTheValidAnswers(): void
    {
        /** @var array<string, mixed> $r */
        $r = ($this->enable())(['capability' => 'milpa/teleport']);

        self::assertFalse($r['ok'] ?? true);
        self::assertStringContainsString('milpa/teleport', (string) ($r['error'] ?? ''));
        self::assertIsArray($r['available'] ?? null);
    }

    /** La pista aparece cuando falta algo, y calla cuando no. */
    public function testTheHintOnlyShowsUpWhenSomethingIsMissing(): void
    {
        self::assertNull(Capabilities::hintFor([]));
        self::assertNotNull(Capabilities::hintFor([['package' => 'milpa/agent']]));
    }

    /**
     * With a derived index, `available` answers from the REGISTRY — packages the offline floor
     * never heard of appear, their unlocks arrive filled, and the answer names its authority and
     * its date. Rank: installed.json > derived index > offline floor.
     */
    public function testWithAnIndexAvailableAnswersFromTheRegistryAndNamesItsSource(): void
    {
        $index = [
            'derived_at' => '2026-08-06T09:00:00+00:00',
            'capabilities' => [
                'acme/teleport' => [
                    'id' => 'teleport', 'title' => 'Teleportation', 'unlocks' => ['coa teleport'],
                    'provides' => ['transport.instant'], 'briefing' => '', 'version' => 'v2.0.0',
                ],
            ],
            'undeclared' => [],
        ];

        $estado = Capabilities::state($this->vendorCon([]), $index);

        $fila = null;
        foreach ($estado['available'] as $f) {
            if ($f['package'] === 'acme/teleport') {
                $fila = $f;
            }
        }
        self::assertNotNull($fila, 'un tercero del registro no aparece — el piso sigue mandando');
        self::assertSame(['coa teleport'], $fila['unlocks']);
        self::assertSame('v2.0.0', $fila['version']);
        self::assertStringContainsString('2026-08-06', (string) $estado['source']);
    }

    /** Without an index the floor answers — and SAYS it is the floor. */
    public function testWithoutAnIndexTheFloorAnswersAndSaysSo(): void
    {
        $estado = Capabilities::state($this->vendorCon([]));

        self::assertStringContainsString('offline floor', (string) $estado['source']);
    }

    /**
     * The promise the registry made travels into the install verification: what ARRIVED is
     * compared with what was PROMISED, and any difference is RECORDED — its own declaration about
     * itself is a claim, not a classification (GOV-11). The record is the deliverable; deciding
     * what to do about a mismatch has no evidence yet and stays deferred.
     */
    public function testADeliveryThatDiffersFromThePromiseIsRecorded(): void
    {
        $index = [
            'derived_at' => '2026-08-06T09:00:00+00:00',
            'capabilities' => [
                'milpa/agent' => [
                    'id' => 'agent', 'title' => 'Sessions', 'unlocks' => ['coa chat', 'agent:answer'],
                    'provides' => ['agent.sessions'], 'briefing' => '', 'version' => 'v0.6.0',
                ],
            ],
            'undeclared' => [],
        ];
        // The delivered vendor declares FEWER unlocks than the registry promised.
        $deliveredVendor = $this->otroVendorCon([$this->paquete('milpa/agent', 'agent', 'agent.sessions')]);

        $r = Capabilities::install('milpa/agent', $this->vendorCon([]), static fn (string $c): array => [0, ['ok']], index: $index, vendorAfter: $deliveredVendor);

        self::assertTrue($r['ok'], (string) ($r['error'] ?? ''));
        self::assertSame('v0.6.0', $r['promised_version']);
        self::assertIsArray($r['promise_mismatch'] ?? null, 'la diferencia con la promesa no quedó registrada');
    }

    /**
     * `capabilities:refresh` exists with its effects said: it reaches a third-party registry, it
     * writes a deletable cache, and it never changes what the app can DO — only what it knows
     * exists. And it is not offered over http: a web request that makes this server fan out to a
     * registry is a surface nobody asked for.
     */
    public function testRefreshDeclaresItsEffectsAndStaysOffTheWeb(): void
    {
        $refresh = null;
        foreach ((new CapabilityOperations())->operations() as $o) {
            if ($o->name === 'capabilities:refresh') {
                $refresh = $o;
            }
        }

        self::assertNotNull($refresh, 'capabilities:refresh no se ofrece');
        self::assertTrue($refresh->mutating, 'escribe el artefacto y lo dice');
        self::assertNotContains('http', $refresh->surfaces ?? []);
    }

    /** A delivery that matches its promise carries no mismatch — the field only exists when true. */
    public function testADeliveryThatMatchesItsPromiseCarriesNoMismatch(): void
    {
        $cap = ['id' => 'agent', 'title' => 'Sessions', 'unlocks' => ['algo'], 'provides' => ['agent.sessions'], 'briefing' => '', 'version' => 'v0.6.0'];
        $index = ['derived_at' => '2026-08-06T09:00:00+00:00', 'capabilities' => ['milpa/agent' => $cap], 'undeclared' => []];
        $deliveredVendor = $this->otroVendorCon([$this->paquete('milpa/agent', 'agent', 'agent.sessions')]);

        $r = Capabilities::install('milpa/agent', $this->vendorCon([]), static fn (string $c): array => [0, ['ok']], index: $index, vendorAfter: $deliveredVendor);

        self::assertTrue($r['ok'], (string) ($r['error'] ?? ''));
        self::assertArrayNotHasKey('promise_mismatch', $r);
    }

    /**
     * La operación existe, no muta, y se ofrece en TODAS las superficies.
     *
     * Si el agente no la pudiera llamar, el sistema le estaría enseñando el camino sólo a quien ya
     * sabía dónde mirar — que es lo que esta operación existe para no hacer.
     */
    public function testTheOperationIsOfferedOnEverySurfaceAndChangesNothing(): void
    {
        $operaciones = (new CapabilityOperations())->operations();
        $porNombre = [];
        foreach ($operaciones as $o) {
            $porNombre[$o->name] = $o;
        }

        self::assertArrayHasKey('capabilities', $porNombre);
        self::assertFalse($porNombre['capabilities']->mutating);
        foreach (['cli', 'tui', 'mcp', 'http'] as $superficie) {
            self::assertContains($superficie, $porNombre['capabilities']->surfaces ?? []);
        }

        // Y la que INSTALA muta, y ahora tambien se ofrece por HTTP (greenhouse decisions/0193): el
        // runner aplica el mismo veredicto en toda superficie y HTTP ya carga el grant (compuerta de
        // confirmacion + ceremonia passkey same-origin). Sigue mutating + Privileged.
        self::assertTrue($porNombre['capabilities:enable']->mutating);
        self::assertContains('http', $porNombre['capabilities:enable']->surfaces ?? []);
        self::assertContains('cli', $porNombre['capabilities:enable']->surfaces ?? []);
    }

    /**
     * Y la operación ARMA la respuesta: estado, puertos, y la pista sólo si falta algo.
     *
     * Se prueba contra un vendor falso porque en esta app no falta nada, y una rama que sólo corre
     * cuando falta algo no se ejercitaría nunca aquí.
     */
    public function testTheOperationBuildsTheAnswerWithTheHintWhenSomethingIsMissing(): void
    {
        $r = Capabilities::answer($this->vendorCon([]));

        self::assertTrue($r['ok']);
        self::assertSame([], $r['installed']);
        self::assertNotEmpty($r['available']);
        self::assertArrayHasKey('hint', $r, 'si falta algo, se dice cómo conseguirlo');

        // DERIVADO DEL PISO, no enumerado: esta lista escrita a mano se quedó atrás el día que el
        // piso creció, y la prueba que la sostenía se cayó por eso. Preguntarle al piso es lo que
        // impide que la próxima vez la prueba mienta en vez de romperse (greenhouse decisions/0247).
        $instalados = [];

        foreach (array_keys(Capabilities::knownOptIns()) as $indice => $paquete) {
            $instalados[] = $this->paquete($paquete, 'cap-' . $indice, 'puerto.' . $indice);
        }

        $conTodo = Capabilities::answer($this->vendorCon($instalados));

        self::assertArrayNotHasKey('hint', $conTodo, 'y si no falta nada, no se pide trabajo');
    }

    /** Y contesta con el estado real de esta app, donde los seis opt-in están puestos. */
    public function testItAnswersWithTheRealStateOfThisApp(): void
    {
        $handler = (new CapabilityOperations())->operations()[0]->handler;
        self::assertIsCallable($handler);

        /** @var array<string, mixed> $r */
        $r = $handler([]);

        self::assertTrue($r['ok'] ?? false);
        self::assertNotEmpty($r['installed'] ?? []);
        self::assertArrayHasKey('agent.sessions', $r['ports'] ?? []);
    }

    /**
     * Instalar de verdad: el comando corre y la respuesta dice que se desbloqueo.
     *
     * El runner inyectado es la unica forma honesta de probar esto sin instalar nada — y sin el, la
     * mitad que importa de `capabilities:enable` no la ejercitaria ninguna prueba.
     */
    public function testInstallingRunsTheCommandAndSaysWhatItUnlocked(): void
    {
        $v = $this->vendorCon([]);   // nada puesto: milpa/agent esta disponible
        $corrio = null;

        $r = Capabilities::install('milpa/agent', $v, static function (string $cmd) use (&$corrio): array {
            $corrio = $cmd;

            return [0, ['ok']];
        });

        self::assertSame('composer require milpa/agent', $corrio, 'corrió el comando exacto');
        self::assertSame('composer require milpa/agent', $r['command']);
        // Y NO dice `ok` — porque el vendor de la prueba no cambió, así que la capacidad no apareció.
        // Ver el caso de abajo: el código de salida de composer es una afirmación de composer sobre
        // sí mismo, no la prueba de que la capacidad esté.
        self::assertFalse($r['ok'], 'el comando salió bien y la capacidad no llegó');
    }

    /**
     * UN CERO DE COMPOSER NO ES LA PRUEBA DE QUE LA CAPACIDAD LLEGÓ.
     *
     * El código de salida es una afirmación del subproceso sobre sí mismo; que la capacidad exista se
     * comprueba leyendo el disco después. Sin esta distinción, `capabilities:enable` devolvería un
     * éxito con `unlocked: []` —un campo siempre vacío, la clase de defecto que este repositorio lleva
     * una semana cazando— y quien preguntara «¿ya puedo?» recibiría un sí que nadie verificó.
     */
    public function testACleanExitCodeIsNotProofTheCapabilityArrived(): void
    {
        $r = Capabilities::install(
            'milpa/agent',
            $this->vendorCon([]),           // el vendor NO cambia: nada se instaló de verdad
            static fn (string $c): array => [0, ['Nothing to install or update']],
        );

        self::assertFalse($r['ok']);
        self::assertStringContainsString('no apareció', $r['error']);
        self::assertStringContainsString('milpa/agent', $r['error']);
        self::assertSame('composer require milpa/agent', $r['command'], 'con el comando que corrió, para poder repetirlo a mano');
        self::assertArrayNotHasKey('unlocked', $r, 'y sin una lista vacía que parezca un resultado');
    }

    /**
     * Cuando SÍ aparece, lo dice con lo que desbloqueó — leído del disco DESPUÉS, no del comando.
     *
     * El runner es quien «instala»: escribe el `installed.json` como lo dejaría composer. Es la misma
     * costura que el resto de esta clase usa —lo que una prueba no puede arreglar, lo inyecta— y aquí
     * hace exactamente lo que hace falta: separar «el comando corrió» de «la capacidad llegó».
     */
    public function testWhenTheCapabilityDoesArriveItSaysWhatItUnlocked(): void
    {
        $vendor = $this->vendorCon([]);   // nada puesto al empezar
        $prueba = $this;

        $r = Capabilities::install(
            'milpa/agent',
            $vendor,
            static function (string $c) use ($prueba): array {
                // Composer aterrizó el paquete: el vendor ahora lo declara.
                $prueba->instalarEnElVendor('milpa/agent', 'agent', ['coa chat', 'agent:sessions']);

                return [0, ['ok']];
            },
        );

        self::assertTrue($r['ok']);
        self::assertSame(['coa chat', 'agent:sessions'], $r['unlocked'], 'lo que desbloqueó, del disco');
    }

    /**
     * Deja el vendor de la prueba declarando un paquete — lo que composer habría hecho.
     *
     * @param list<string> $unlocks
     */
    public function instalarEnElVendor(string $paquete, string $id, array $unlocks): void
    {
        $this->vendorCon([
            ['name' => $paquete, 'extra' => ['milpa' => ['capability' => [
                'id' => $id,
                'title' => 'lo que sea',
                'unlocks' => $unlocks,
            ]]]],
        ]);
    }

    /**
     * Y lo que desbloqueo se lee DESPUES de instalar, no antes.
     *
     * La primera version leia la lista del catalogo de faltantes — que esta vacia a proposito, porque
     * un paquete ausente no puede declarar nada. El campo contestaba `[]` SIEMPRE: la forma exacta del
     * defecto que este repositorio lleva un mes cazando, algo declarado que nunca aterriza. Aqui el
     * runner de mentira instala de verdad en el vendor de mentira, que es la unica manera de que esta
     * prueba pueda fallar.
     */
    public function testWhatItUnlockedIsReadAfterInstallingAndNotBefore(): void
    {
        $v = $this->vendorCon([]);

        $r = Capabilities::install('milpa/agent', $v, function (string $cmd): array {
            // El paquete "llega" al vendor, que es lo que hace composer.
            $this->vendorCon([$this->paquete('milpa/agent', 'agent', 'agent.sessions')]);

            return [0, []];
        });

        self::assertTrue($r['ok']);
        self::assertNotSame([], $r['unlocked'], 'un campo que siempre contesta vacio no informa de nada');
        self::assertSame(['algo'], $r['unlocked']);
    }

    /**
     * Y si composer se niega, se devuelve LO QUE DIJO.
     *
     * Un resumen convertiria un problema con arreglo —un conflicto de version, sin red— en «no
     * funciono», que es donde se acaban las opciones de quien lo lee.
     */
    public function testWhenComposerRefusesItsOwnWordsComeBack(): void
    {
        $r = Capabilities::install('milpa/agent', $this->vendorCon([]), static fn (string $cmd): array => [
            1,
            ['Your requirements could not be resolved', 'Problem 1'],
        ]);

        self::assertFalse($r['ok']);
        self::assertStringContainsString('could not be resolved', (string) $r['error']);
    }

    /** Pedir algo ya puesto no es un error: es «ya esta». */
    public function testAskingForSomethingAlreadyInstalledIsNotAnError(): void
    {
        $v = $this->vendorCon([$this->paquete('milpa/agent', 'agent', 'agent.sessions')]);

        $r = Capabilities::install('milpa/agent', $v, static fn (string $c): array => [0, []]);

        self::assertTrue($r['ok']);
        self::assertStringContainsString('already installed', (string) $r['hint']);
    }

    /** Y por su id tambien, no solo por el nombre del paquete. */
    public function testItAlsoAnswersByCapabilityId(): void
    {
        $v = $this->vendorCon([$this->paquete('milpa/agent', 'agent', 'agent.sessions')]);

        self::assertTrue(Capabilities::install('agent', $v, static fn (string $c): array => [0, []])['ok']);
    }

    /** Sin nombre no adivina, y un nombre desconocido vuelve con las respuestas validas. */
    public function testItRefusesAnEmptyOrUnknownNameUsefully(): void
    {
        $v = $this->vendorCon([]);

        self::assertFalse(Capabilities::install('  ', $v)['ok']);

        $r = Capabilities::install('milpa/teleport', $v);
        self::assertFalse($r['ok']);
        self::assertContains('milpa/agent', $r['available']);
    }

    /**
     * The panel is on the floor, because it is station 2 of what a human actually does.
     *
     * A newborn house that cannot reach the network still has to be able to say the panel exists.
     * It could not: the floor listed six names and `milpa/admin` was not one of them, so a person
     * read nine capabilities with no reason to suspect the thing they came for was among the
     * missing (greenhouse decisions/0247).
     */
    public function testTheFloorKnowsThePanelAndTheAgentsRoom(): void
    {
        $floor = Capabilities::knownOptIns();

        self::assertArrayHasKey('milpa/admin', $floor);
        self::assertArrayHasKey('milpa/agent-workspace', $floor);
        self::assertArrayHasKey('milpa/filtered-queries', $floor);
        self::assertArrayHasKey('milpa/openapi', $floor);
        self::assertArrayHasKey('milpa/phpstan-rules', $floor);
        self::assertArrayHasKey('milpa/psr14-bridge', $floor);
        self::assertArrayHasKey('milpa/state-machine', $floor);
        self::assertArrayHasKey('milpa/telemetry', $floor);
        self::assertArrayHasKey('milpa/testing', $floor);
        self::assertArrayHasKey('milpa/web-search', $floor);
    }

    /**
     * An abandoned package stays off the floor: an invitation into a dead end is worse than silence.
     *
     * `milpa/desktop-app` declares itself a capability AND declares `abandoned: milpa/agent-workspace`.
     * Counting packages that declare a capability, it belongs; reading what they say about
     * themselves, it does not — and the second reading is the one the floor owes a stranger.
     */
    public function testAnAbandonedPackageIsNotInvited(): void
    {
        self::assertArrayNotHasKey('milpa/desktop-app', Capabilities::knownOptIns());
    }

    /**
     * The floor still only says name and what-for. It invites; it does not authorize.
     *
     * Growing this list must never become a way to widen what an app may do without the gate:
     * `capabilities:enable --sign` is still the only way in.
     */
    public function testTheFloorInvitesAndDoesNotAuthorize(): void
    {
        foreach (Capabilities::knownOptIns() as $package => $whatFor) {
            self::assertMatchesRegularExpression('#^milpa/[a-z0-9-]+$#', $package);
            self::assertIsString($whatFor);
            self::assertNotSame('', trim($whatFor), $package . ' is invited with no reason given');
        }
    }

    /**
     * Every invitation can be accepted by the name the catalogue prints.
     *
     * The floor and its ids are one fact in two lists, and they drifted apart the day the floor
     * grew: three capabilities were invited by name with no id, so the house offered the panel and
     * could not resolve `capabilities:enable admin` for it (greenhouse decisions/0247).
     */
    public function testEveryInvitationOnTheFloorCanBeNamed(): void
    {
        $withoutAnId = array_diff(array_keys(Capabilities::knownOptIns()), array_keys(Capabilities::knownIds()));

        self::assertSame([], array_values($withoutAnId), 'an invitation nobody can accept by name is worse than none');
    }

    /**
     * Installing must not pin the house out of the next minor of what it just installed.
     *
     * `composer require milpa/data` writes `^0.3.1`, which on a 0.x package means `>=0.3.1 <0.4.0` —
     * a MINOR ceiling. This family cuts minors constantly, so a house that installed a capability
     * stopped receiving every one that followed, silently: nothing fails, composer simply never
     * offers the combination (greenhouse decisions/0252).
     */
    public function testInstallingWidensTheCaretComposerWroteForAFamilyPackage(): void
    {
        $root = sys_get_temp_dir() . '/milpa-widen-' . bin2hex(random_bytes(6));
        mkdir($root, 0o775, true);
        file_put_contents($root . '/composer.json', (string) json_encode([
            'require' => [
                'php' => '>=8.3',
                'milpa/data' => '^0.3.1',
                // A CARET ON A 0.x, from a stranger. This is the only shape where the first-party
                // guard is what protects it — with `^2.1.0` the version pattern already refuses, so
                // the assertion would pass while proving nothing.
                'acme/thing' => '^0.4.2',
                'milpa/agent' => '>=0.4 <1.0',
            ],
        ], \JSON_PRETTY_PRINT));

        $widen = new \ReflectionMethod(Capabilities::class, 'widenFirstPartyPin');
        $widen->setAccessible(true);
        self::assertSame('>=0.3.1 <1.0', $widen->invoke(null, 'milpa/data', $root));

        /** @var array{require: array<string, string>} $after */
        $after = json_decode((string) file_get_contents($root . '/composer.json'), true);

        self::assertSame('>=0.3.1 <1.0', $after['require']['milpa/data'], 'the family package is reachable again');
        // A THIRD PARTY IS LEFT ALONE. Widening is an assertion — «I still work with every minor
        // above this» — and this house may make it about its own family, not about somebody else's.
        self::assertSame('^0.4.2', $after['require']['acme/thing'], "a stranger's range is not this house's to widen");
        // A RANGE SOMEBODY CHOSE ON PURPOSE is left exactly as they chose it.
        self::assertSame('>=0.4 <1.0', $after['require']['milpa/agent']);
        self::assertNull($widen->invoke(null, 'acme/thing', $root));

        array_map('unlink', (array) glob($root . '/*'));
        rmdir($root);
    }

    /**
     * 🚨 THE ANSWER DECLARES EVERY KEY IT GIVES, and this is what keeps that true.
     *
     * The annotation named five keys and the method returned seven: `source` — the provenance of the
     * offer list, with its date and whether an offline floor is showing through — and `complete` were
     * both missing. A consumer that trusted the type never read the provenance this method goes to the
     * trouble of computing; one that read it anyway had to guard against a key static analysis swore
     * did not exist, and that guard silently turned it into '' (greenhouse decisions/0266).
     *
     * An under-declared contract is the mirror of the defects this house usually finds: not a surface
     * claiming more than it knows, but an authority offering less than it has.
     */
    public function testTheAnswerReturnsEveryKeyItsTypeDeclares(): void
    {
        $answer = Capabilities::answer();

        foreach (['ok', 'installed', 'available', 'ports', 'source', 'complete'] as $key) {
            self::assertArrayHasKey($key, $answer, 'the declared key «' . $key . '» is actually returned');
        }
        self::assertIsString($answer['source']);
        self::assertIsBool($answer['complete']);
    }

    /**
     * Dev-only capabilities (`milpa/testing`, `milpa/phpstan-rules`, or any index entry marking `"dev": true`)
     * install with `composer require --dev` so production `--no-dev` builds stay zero-cost (greenhouse evidence/1297).
     */
    public function testDevOnlyCapabilitiesUseComposerRequireDevAndWidenRequireDevPin(): void
    {
        $v = $this->vendorCon([]);
        $dry = Capabilities::install('testing', $v, dryRun: true);
        self::assertTrue($dry['ok']);
        self::assertSame('composer require --dev milpa/testing', $dry['command']);

        $dryRules = Capabilities::install('phpstan-rules', $v, dryRun: true);
        self::assertTrue($dryRules['ok']);
        self::assertSame('composer require --dev milpa/phpstan-rules', $dryRules['command']);

        $index = [
            'derived_at' => '2026-12-15',
            'capabilities' => [
                'acme/dev-checker' => [
                    'id' => 'dev-checker',
                    'title' => 'Dev checker',
                    'unlocks' => [],
                    'version' => '0.1.0',
                    'dev' => true,
                ],
            ],
        ];
        $dryThirdParty = Capabilities::install('dev-checker', $v, dryRun: true, index: $index);
        self::assertTrue($dryThirdParty['ok']);
        self::assertSame('composer require --dev acme/dev-checker', $dryThirdParty['command']);

        $root = sys_get_temp_dir() . '/milpa-cap-devpin-' . bin2hex(random_bytes(4));
        mkdir($root, 0o775, true);
        $this->extras[] = $root;
        file_put_contents($root . '/composer.json', (string) json_encode([
            'require' => ['php' => '>=8.3'],
            'require-dev' => ['milpa/testing' => '^0.1.0'],
        ], \JSON_PRETTY_PRINT));

        $widen = new \ReflectionMethod(Capabilities::class, 'widenFirstPartyPin');
        self::assertSame('>=0.1.0 <1.0', $widen->invoke(null, 'milpa/testing', $root));

        /** @var array{'require-dev': array<string, string>} $after */
        $after = json_decode((string) file_get_contents($root . '/composer.json'), true);
        self::assertSame('>=0.1.0 <1.0', $after['require-dev']['milpa/testing']);
    }

    /**
     * Widening a first-party 0.x pin after `composer require` MUST keep `composer.lock`'s
     * `content-hash` synchronized so `composer validate --strict` stays green without touching
     * any locked package entry.
     */
    public function testWideningFirstPartyPinSynchronizesComposerLockContentHash(): void
    {
        $root = sys_get_temp_dir() . '/milpa-cap-lockhash-' . bin2hex(random_bytes(4));
        mkdir($root, 0o775, true);
        $this->extras[] = $root;

        $manifest = [
            'name' => 'demo/app',
            'description' => 'Content hash sync probe.',
            'license' => 'Apache-2.0',
            'require' => [
                'php' => '>=8.3',
                'milpa/sql' => '^0.2.0',
            ],
            'config' => [
                'platform' => ['php' => '8.3.0'],
            ],
        ];
        file_put_contents($root . '/composer.json', json_encode($manifest, \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES) . "\n");

        $beforeHash = \Milpa\AppRuntime\Support\CapabilityComposerManifest::composerContentHash($manifest);

        $lockPayload = [
            '_readme' => ['test lock'],
            'content-hash' => $beforeHash,
            'packages' => [
                [
                    'name' => 'milpa/sql',
                    'version' => 'v0.2.0',
                    'require' => ['php' => '>=8.3'],
                    'type' => 'milpa-capability',
                ],
            ],
            'packages-dev' => [],
            'aliases' => [],
            'minimum-stability' => 'stable',
            'stability-flags' => [],
            'prefer-stable' => false,
            'prefer-lowest' => false,
            'platform' => ['php' => '>=8.3'],
            'platform-dev' => [],
            'plugin-api-version' => '2.6.0',
        ];
        file_put_contents($root . '/composer.lock', json_encode($lockPayload, \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES) . "\n");

        self::assertSame('>=0.2.0 <1.0', \Milpa\AppRuntime\Support\CapabilityComposerManifest::widenFirstPartyPin('milpa/sql', $root));

        /** @var array<string, mixed> $updatedManifest */
        $updatedManifest = json_decode((string) file_get_contents($root . '/composer.json'), true, 512, \JSON_THROW_ON_ERROR);
        /** @var array<string, mixed> $updatedLock */
        $updatedLock = json_decode((string) file_get_contents($root . '/composer.lock'), true, 512, \JSON_THROW_ON_ERROR);

        $expectedHash = \Milpa\AppRuntime\Support\CapabilityComposerManifest::composerContentHash($updatedManifest);
        self::assertNotSame($beforeHash, $expectedHash);
        self::assertSame($expectedHash, $updatedLock['content-hash']);

        // When `composer` is available on the host, prove `composer validate --strict` passes exit 0.
        $whichOut = [];
        $whichCode = 1;
        exec('command -v composer 2>/dev/null', $whichOut, $whichCode);
        if ($whichCode === 0) {
            $validateOut = [];
            $validateCode = 1;
            exec('cd ' . escapeshellarg($root) . ' && composer validate --strict --no-interaction 2>&1', $validateOut, $validateCode);
            self::assertSame(0, $validateCode, "composer validate --strict failed:\n" . implode("\n", $validateOut));
        }
    }

    /**
     * Enabling `milpa/phpstan-rules` wires `vendor/milpa/phpstan-rules/extension.neon` into `phpstan.neon`
     * idempotently when `phpstan.neon` exists, and never invents the file or accepts unsafe paths.
     */
    public function testPhpstanExtensionWiringIsIdempotentAndFailClosed(): void
    {
        $root = sys_get_temp_dir() . '/milpa-cap-neon-' . bin2hex(random_bytes(4));
        mkdir($root, 0o775, true);
        $this->extras[] = $root;

        // No phpstan.neon on disk: never invented.
        self::assertSame([], Capabilities::registerPhpstanExtensions($root, ['vendor/milpa/phpstan-rules/extension.neon']));
        self::assertFileDoesNotExist($root . '/phpstan.neon');

        // Without existing includes: prepends includes block cleanly.
        file_put_contents($root . '/phpstan.neon', "parameters:\n    level: 6\n");
        $wired = Capabilities::registerPhpstanExtensions($root, ['vendor/milpa/phpstan-rules/extension.neon']);
        self::assertSame(['vendor/milpa/phpstan-rules/extension.neon'], $wired);
        self::assertSame(
            "includes:\n    - vendor/milpa/phpstan-rules/extension.neon\n\nparameters:\n    level: 6\n",
            file_get_contents($root . '/phpstan.neon'),
        );

        // Idempotent second call writes nothing.
        self::assertSame([], Capabilities::registerPhpstanExtensions($root, ['vendor/milpa/phpstan-rules/extension.neon']));

        // Unsafe manifest paths are ignored fail-closed.
        self::assertSame(
            ['vendor/acme/rules/ext.neon'],
            Capabilities::phpstanExtensionsFor('acme/rules', [
                'phpstan_extensions' => [
                    '../escape.neon',
                    '/etc/passwd',
                    'vendor/acme/rules/not-neon.php',
                    'vendor/acme/rules/ext.neon',
                ],
            ]),
        );

        // Existing includes block gets appended inside includes:.
        $added = Capabilities::registerPhpstanExtensions($root, ['vendor/acme/rules/ext.neon']);
        self::assertSame(['vendor/acme/rules/ext.neon'], $added);
        self::assertStringContainsString("includes:\n    - vendor/acme/rules/ext.neon\n    - vendor/milpa/phpstan-rules/extension.neon\n", (string) file_get_contents($root . '/phpstan.neon'));

        // End-to-end install wiring for milpa/phpstan-rules.
        $vBefore = $this->vendorCon([]);
        $vAfter = $this->otroVendorCon([$this->paquete('milpa/phpstan-rules', 'phpstan-rules', 'static-analysis.rules')]);
        $root2 = sys_get_temp_dir() . '/milpa-cap-neon2-' . bin2hex(random_bytes(4));
        mkdir($root2, 0o775, true);
        $this->extras[] = $root2;
        file_put_contents($root2 . '/phpstan.neon', "parameters:\n    level: 8\n");

        $ran = null;
        $out = Capabilities::install(
            'phpstan-rules',
            vendor: $vBefore,
            runner: static function (string $cmd) use (&$ran): array {
                $ran = $cmd;

                return [0, ['ok']];
            },
            vendorAfter: $vAfter,
            root: $root2,
        );
        self::assertTrue($out['ok']);
        self::assertSame('composer require --dev milpa/phpstan-rules', $ran);
        self::assertSame(['vendor/milpa/phpstan-rules/extension.neon'], $out['phpstan_extensions_wired'] ?? null);
        self::assertStringContainsString('vendor/milpa/phpstan-rules/extension.neon', (string) file_get_contents($root2 . '/phpstan.neon'));
    }

    /**
     * Production `--no-dev` houses (`vendor/composer/installed.json` with `"dev": false`) are detected
     * and propagate `COMPOSER_NO_DEV=1` into default Composer execution so enabling a production opt-in
     * does not pull dev dependencies into `vendor/`.
     */
    public function testProductionOnlyVendorDetectionAndNoDevEnvPropagation(): void
    {
        $root = sys_get_temp_dir() . '/milpa-cap-nodev-' . bin2hex(random_bytes(4));
        mkdir($root . '/vendor/composer', 0o775, true);
        $this->extras[] = $root;

        self::assertFalse(CapabilityInstallPolicy::isProductionOnlyVendor($root . '/vendor'));

        file_put_contents($root . '/vendor/composer/installed.json', json_encode(['packages' => [], 'dev' => true]));
        self::assertFalse(CapabilityInstallPolicy::isProductionOnlyVendor($root . '/vendor'));

        file_put_contents($root . '/vendor/composer/installed.json', json_encode(['packages' => [], 'dev' => false]));
        self::assertTrue(CapabilityInstallPolicy::isProductionOnlyVendor($root . '/vendor'));

        $preserved = CapabilityInstallPolicy::runComposer(
            'milpa/sql',
            'php -r "echo getenv(\'COMPOSER_NO_DEV\') ?: \'unset\';" --',
            $root,
            true,
            null,
            null,
        );
        self::assertNull($preserved['failed']);
        self::assertSame('1', trim(implode("\n", $preserved['output'])));

        $previous = getenv('COMPOSER_NO_DEV');
        putenv('COMPOSER_NO_DEV');
        try {
            $regular = CapabilityInstallPolicy::runComposer(
                'milpa/sql',
                'php -r "echo getenv(\'COMPOSER_NO_DEV\') ?: \'unset\';" --',
                $root,
                false,
                null,
                null,
            );
            self::assertNull($regular['failed']);
            self::assertSame('unset', trim(implode("\n", $regular['output'])));
        } finally {
            putenv($previous === false ? 'COMPOSER_NO_DEV' : 'COMPOSER_NO_DEV=' . $previous);
        }
    }

    /**
     * Under `COMPOSER_NO_DEV=1`, enabling a dev-only capability (`milpa/testing`) that Composer writes to
     * `require-dev` and locks in `composer.lock` (`packages-dev`) succeeds cleanly without installing into
     * `vendor/`, widens its pin with synced `content-hash`, and is byte-idempotent on repeat.
     */
    public function testDevOnlyCapabilityUnderComposerNoDevSucceedsAndIsIdempotent(): void
    {
        $root = sys_get_temp_dir() . '/milpa-cap-devlock-' . bin2hex(random_bytes(4));
        mkdir($root . '/vendor/composer', 0o775, true);
        $this->extras[] = $root;

        file_put_contents($root . '/vendor/composer/installed.json', json_encode(['packages' => [], 'dev' => false]));
        file_put_contents($root . '/composer.json', json_encode([
            'name' => 'demo/house',
            'require' => ['php' => '>=8.3'],
        ], \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES) . "\n");
        file_put_contents($root . '/composer.lock', json_encode([
            'content-hash' => 'initial',
            'packages' => [],
            'packages-dev' => [],
        ], \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES) . "\n");

        $calls = 0;
        $runner = static function (string $cmd) use ($root, &$calls): array {
            ++$calls;
            $manifest = [
                'name' => 'demo/house',
                'require' => ['php' => '>=8.3'],
                'require-dev' => ['milpa/testing' => '^0.2.0'],
            ];
            file_put_contents($root . '/composer.json', json_encode($manifest, \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES) . "\n");
            file_put_contents($root . '/composer.lock', json_encode([
                'content-hash' => CapabilityComposerManifest::composerContentHash($manifest),
                'packages' => [],
                'packages-dev' => [[
                    'name' => 'milpa/testing',
                    'version' => 'v0.2.0',
                    'extra' => [
                        'milpa' => [
                            'capability' => [
                                'id' => 'testing',
                                'title' => 'Testing',
                                'unlocks' => ['test-harness'],
                            ],
                        ],
                    ],
                ]],
            ], \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES) . "\n");

            return [0, ['locked ' . $cmd]];
        };

        $previous = getenv('COMPOSER_NO_DEV');
        putenv('COMPOSER_NO_DEV=1');
        try {
            $first = Capabilities::install(
                'milpa/testing',
                vendor: $root . '/vendor',
                runner: $runner,
                vendorAfter: $root . '/vendor',
                root: $root,
            );
            self::assertTrue($first['ok']);
            self::assertTrue($first['dev_only'] ?? false);
            self::assertFalse($first['installed_in_vendor'] ?? true);
            self::assertSame('>=0.2.0 <1.0', $first['pinned'] ?? null);
            self::assertSame(['test-harness'], $first['unlocked'] ?? null);
            self::assertSame(1, $calls);

            $manifestBytes = (string) file_get_contents($root . '/composer.json');
            $lockBytes = (string) file_get_contents($root . '/composer.lock');
            /** @var array<string, mixed> $decodedManifest */
            $decodedManifest = json_decode($manifestBytes, true, 512, \JSON_THROW_ON_ERROR);
            /** @var array<string, mixed> $decodedLock */
            $decodedLock = json_decode($lockBytes, true, 512, \JSON_THROW_ON_ERROR);
            self::assertSame(
                CapabilityComposerManifest::composerContentHash($decodedManifest),
                $decodedLock['content-hash'],
            );

            $second = Capabilities::install(
                'milpa/testing',
                vendor: $root . '/vendor',
                runner: $runner,
                vendorAfter: $root . '/vendor',
                root: $root,
            );
            self::assertTrue($second['ok']);
            self::assertTrue($second['dev_only'] ?? false);
            self::assertFalse($second['installed_in_vendor'] ?? true);
            self::assertSame(1, $calls, 'repeat enable under COMPOSER_NO_DEV=1 does not re-run composer');
            self::assertSame($manifestBytes, file_get_contents($root . '/composer.json'));
            self::assertSame($lockBytes, file_get_contents($root . '/composer.lock'));
        } finally {
            putenv($previous === false ? 'COMPOSER_NO_DEV' : 'COMPOSER_NO_DEV=' . $previous);
        }
    }

    /**
     * When Composer exits 0 without delivering capability metadata in `vendor/`, `Capabilities::install()`
     * refuses AND restores `composer.json` and `composer.lock` byte-for-byte.
     */
    public function testUndeliveredCapabilityRestoresManifestsAtomically(): void
    {
        $root = sys_get_temp_dir() . '/milpa-cap-rollback-' . bin2hex(random_bytes(4));
        mkdir($root . '/vendor/composer', 0o775, true);
        $this->extras[] = $root;

        file_put_contents($root . '/vendor/composer/installed.json', json_encode(['packages' => [], 'dev' => false]));
        $originalManifest = "{\"name\":\"demo/house\",\"require\":{\"php\":\">=8.3\"}}\n";
        $originalLock = "{\"content-hash\":\"orig\",\"packages\":[],\"packages-dev\":[]}\n";
        file_put_contents($root . '/composer.json', $originalManifest);
        file_put_contents($root . '/composer.lock', $originalLock);

        $out = Capabilities::install(
            'milpa/sql',
            vendor: $root . '/vendor',
            runner: static function (string $cmd) use ($root): array {
                file_put_contents($root . '/composer.json', "{\"mutated\":true}\n");
                file_put_contents($root . '/composer.lock', "{\"mutated\":true}\n");

                return [0, ['pretended ' . $cmd]];
            },
            vendorAfter: $root . '/vendor',
            root: $root,
        );

        self::assertFalse($out['ok']);
        self::assertSame($originalManifest, file_get_contents($root . '/composer.json'));
        self::assertSame($originalLock, file_get_contents($root . '/composer.lock'));
    }

    /**
     * Covers every refusal-hint branch, missing-manifest guard, and null-snapshot unlink in {@see CapabilityInstallPolicy}.
     */
    public function testInstallPolicyCoversRefusalHintsMissingFilesAndNullRestore(): void
    {
        $root = sys_get_temp_dir() . '/milpa-cap-policy-' . bin2hex(random_bytes(4));
        mkdir($root, 0o775, true);
        $this->extras[] = $root;

        self::assertNull(CapabilityInstallPolicy::lockedDevCapability($root, 'milpa/testing'));
        file_put_contents($root . '/composer.json', json_encode(['require-dev' => ['milpa/testing' => '^0.1']]));
        self::assertNull(CapabilityInstallPolicy::lockedDevCapability($root, 'milpa/testing'));
        file_put_contents($root . '/composer.lock', json_encode(['packages-dev' => [['name' => 'other/pkg']]]));
        self::assertNull(CapabilityInstallPolicy::lockedDevCapability($root, 'milpa/testing'));

        $snap = CapabilityInstallPolicy::snapshotManifests($root . '/fresh');
        mkdir($root . '/fresh', 0o775, true);
        file_put_contents($root . '/fresh/composer.json', '{}');
        CapabilityInstallPolicy::restoreManifests($root . '/fresh', $snap);
        self::assertFileDoesNotExist($root . '/fresh/composer.json');

        $unconfined = CapabilityInstallPolicy::composerRefusalResponse('milpa/sql', 'composer require milpa/sql', 'no bwrap', ['unconfined_accepted' => null]);
        self::assertStringContainsString('--accept-unconfined', (string) $unconfined['hint']);

        $noBoot = CapabilityInstallPolicy::composerRefusalResponse('milpa/sql', 'composer require milpa/sql', 'boom', ['house_boots' => true]);
        self::assertStringContainsString('does not boot', (string) $noBoot['hint']);

        $generic = CapabilityInstallPolicy::composerRefusalResponse('milpa/sql', 'composer require milpa/sql', 'refused', []);
        self::assertStringContainsString('nothing was installed', (string) $generic['hint']);
    }
}
