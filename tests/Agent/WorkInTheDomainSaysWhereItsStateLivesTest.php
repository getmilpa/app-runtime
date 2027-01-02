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

use App\Plugins\Prestamos\DeclaringPlugin;
use App\Plugins\Prestamos\PlainPlugin;
use Milpa\AppRuntime\Agent\HouseWork;
use Milpa\AppRuntime\Agent\TrialRunner;
use Milpa\Command\Effect\Authority;
use Milpa\Command\Effect\EffectProfile;
use Milpa\Command\Effect\Externality;
use Milpa\Command\Effect\Mutation;
use Milpa\Command\Effect\Reversibility;
use Milpa\Command\Effect\Subject;
use Milpa\Command\Operation;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Work in the domain is what an operation declares, and its state is where the house can confine it
 * (greenhouse decisions/0588, rules 2 and 3).
 *
 * An agent's work in the domain — lending a tool, recording a payment — does not go to a trial: a trial's copy is
 * born without the domain's state, so the rule answered against nothing (measured: `herramientas_agregar` said
 * `ok: true` and wrote nothing). It runs once, in the house, confined to the state it declares. WHAT is work the
 * operation says with what it already declares: its ceiling is `subject: data`, `externality: none`. WHERE its
 * state lives is, by default, the store of the entities its plugin registers; anything else the plugin names. And
 * the house does not believe the declaration: it enforces it, so the state can never be a place code or authority
 * lives.
 *
 * @guards an operation is work only by its declared ceiling — data, nothing leaving — and never when it is
 *         unclassified, asks for confirmation or is the house's own; its state is the store of its plugin's
 *         entities unless the plugin names another; the state is never under src/, config/, vendor/, .milpa/, the
 *         identity, the house's own records, nor reached through a link; a store on the network, or one the house
 *         cannot keep a pre-image of, asks a person
 *
 * @refuses lowering a control for what was not declared; a state that points at code, configuration or authority;
 *          a link that leads there
 *
 * @subject-in milpa/app-runtime
 */
final class WorkInTheDomainSaysWhereItsStateLivesTest extends TestCase
{
    private string $root;
    private string $bwrap;

    public static function setUpBeforeClass(): void
    {
        require_once \dirname(__DIR__) . '/Fixtures/work-plugins.php';
    }

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/milpa-work-state-' . bin2hex(random_bytes(6));
        $this->bwrap = $this->root . '-bwrap';
        file_put_contents($this->bwrap, "#!/bin/sh\nwhile [ \"$1\" != \"--\" ] && [ $# -gt 0 ]; do shift; done\nshift\nexec \"$@\"\n");
        chmod($this->bwrap, 0o755);
        mkdir($this->root . '/src/Plugins/Prestamos/Entities', 0o755, true);
        mkdir($this->root . '/var', 0o755, true);
        mkdir($this->root . '/config', 0o755, true);
        file_put_contents($this->root . '/src/Plugins/Prestamos/Entities/Herramienta.php', '<?php // entity');
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->root));
        @unlink($this->bwrap);
    }

    public function testAnOperationIsWorkByWhatItDeclares(): void
    {
        self::assertTrue(HouseWork::declaresWork(self::operation('herramientas.agregar')));
        self::assertTrue(HouseWork::declaresWork(self::operation('herramientas.prestar', reversibility: Reversibility::Guaranteed)));
    }

    #[DataProvider('notWork')]
    public function testEverythingElseIsNotWork(Operation $operation): void
    {
        self::assertFalse(HouseWork::declaresWork($operation));
        self::assertNull($this->work()->planFor($operation), 'and it is planned as it always was');
    }

    /** @return iterable<string, array{0: Operation}> */
    public static function notWork(): iterable
    {
        yield 'unclassified: no profile is not harmless' => [new Operation(name: 'herramientas.agregar', description: 'x', handler: static fn (): array => [], mutating: true)];
        yield 'it writes code' => [self::operation('herramientas.agregar', subject: Subject::Executable)];
        yield 'it writes configuration' => [self::operation('herramientas.agregar', subject: Subject::Configuration)];
        yield 'its subject is unknown' => [self::operation('herramientas.agregar', subject: Subject::Unknown)];
        yield 'something leaves the house' => [self::operation('herramientas.agregar', externality: Externality::ThirdParty)];
        yield 'its externality is unknown' => [self::operation('herramientas.agregar', externality: Externality::Unknown)];
        yield 'it only reads' => [new Operation(name: 'herramientas.listar', description: 'x', handler: static fn (): array => [], effects: EffectProfile::readOnly())];
        yield 'it says it does not mutate, under a profile that writes data' => [new Operation(name: 'herramientas.agregar', description: 'x', handler: static fn (): array => [], mutating: false, effects: new EffectProfile(
            Mutation::Persistent,
            Externality::None,
            Reversibility::ManualRecovery,
            Authority::WriteAsUser,
            subject: Subject::Data,
        ))];
        yield 'it asks for confirmation itself' => [self::operation('herramientas.agregar', requiresConfirmation: true)];
        yield 'it is the house\'s own' => [self::operation('session:close')];
        yield 'it is the promotion' => [self::operation('sandbox:promote')];
    }

    public function testTheStateIsTheStoreOfTheEntitiesItsPluginRegisters(): void
    {
        file_put_contents($this->root . '/src/Plugins/Prestamos/Entities/Socio.php', '<?php // entity');

        $plan = $this->work()->planFor(self::operation('herramientas.agregar'));

        self::assertNotNull($plan);
        self::assertSame(['var/herramientas.json', 'var/socios.json'], $plan->state);
        self::assertSame('entities', $plan->source);
        self::assertNull($plan->refused);
        self::assertNull($plan->asks, 'a file the house can keep a pre-image of: nobody is asked');
        self::assertTrue($plan->confined);
    }

    public function testTheHousesStorageBlockSaysWhereThoseEntitiesLive(): void
    {
        mkdir($this->root . '/var/data', 0o755, true);

        $file = $this->work(storage: ['driver' => 'file', 'path' => $this->root . '/var/data/todo.json'])->planFor(self::operation('herramientas.agregar'));
        self::assertSame(['var/data/todo.json'], $file?->state);

        // SQLite keeps a journal beside its database: it is confined by the directory it has to itself.
        $sqlite = $this->work(storage: ['driver' => 'sqlite', 'path' => $this->root . '/var/data/app.db'])->planFor(self::operation('herramientas.agregar'));
        self::assertSame(['var/data'], $sqlite?->state);
        self::assertNull($sqlite->asks);
        self::assertTrue($sqlite->confined);
    }

    public function testAStoreOutsideTheHouseIsNotStateTheHouseCanName(): void
    {
        self::assertNull(
            $this->work(storage: ['driver' => 'file', 'path' => '/var/data/todo.json'])->planFor(self::operation('herramientas.agregar')),
            'the house does not open what is outside itself to a handler: it is rehearsed, as before',
        );
        self::assertNull($this->work(storage: ['driver' => 'file', 'path' => rtrim($this->root, '/') . '/'])->planFor(self::operation('herramientas.agregar')));
        self::assertNull($this->work(storage: ['driver' => 'file'])->planFor(self::operation('herramientas.agregar')), 'a block that names no path');
        self::assertNull($this->work(storage: 'file')->planFor(self::operation('herramientas.agregar')), 'a block that is not one');
        self::assertNull($this->work(storage: ['driver' => 'redis', 'path' => 'var/data/x'])->planFor(self::operation('herramientas.agregar')), 'a driver the house does not know how to confine');
        self::assertSame(['var/rel.json'], $this->work(storage: ['driver' => 'file', 'path' => 'var/rel.json'])->planFor(self::operation('herramientas.agregar'))?->state, 'a relative path is the house\'s');
    }

    public function testTheFirstPluginThatProvidesAnOperationIsItsPlugin(): void
    {
        mkdir($this->root . '/var/taller', 0o755, true);
        $work = new HouseWork($this->root, [new PlainPlugin(), new DeclaringPlugin(['herramientas.agregar' => ['var/taller/otro.json']])], null, new TrialRunner(bwrap: $this->bwrap));

        self::assertSame(['var/herramientas.json'], $work->planFor(self::operation('herramientas.agregar'))?->state);
    }

    public function testThePluginsAreAskedForOnlyWhenACallDeclaresWork(): void
    {
        $asked = 0;
        $work = new HouseWork($this->root, static function () use (&$asked): array {
            ++$asked;

            return [new PlainPlugin()];
        }, null, new TrialRunner(bwrap: $this->bwrap));

        $work->planFor(self::operation('herramientas.agregar', subject: Subject::Executable));
        self::assertSame(0, $asked);
        $work->planFor(self::operation('herramientas.agregar'));
        $work->planFor(self::operation('herramientas.prestar'));
        self::assertSame(1, $asked, 'once');
    }

    public function testAFailedPluginLookupDoesNotCacheAnEmptyCatalogue(): void
    {
        $attempts = 0;
        $work = new HouseWork($this->root, static function () use (&$attempts): array {
            if (++$attempts === 1) {
                throw new \RuntimeException('unavailable');
            }

            return [new PlainPlugin()];
        }, null, new TrialRunner(bwrap: $this->bwrap));

        $operation = self::operation('herramientas.agregar');
        try {
            $work->planFor($operation);
            self::fail('The initial lookup should have failed.');
        } catch (\RuntimeException $error) {
            self::assertSame('unavailable', $error->getMessage());
        }

        self::assertSame(['var/herramientas.json'], $work->planFor($operation)?->state);
        self::assertSame(2, $attempts);
    }

    public function testADatabaseThatSharesItsDirectoryWithTheHouseCannotBeConfinedAndAsksAPerson(): void
    {
        $plan = $this->work(storage: ['driver' => 'sqlite', 'path' => $this->root . '/var/app.db'])->planFor(self::operation('herramientas.agregar'));

        self::assertNotNull($plan);
        self::assertFalse($plan->confined, 'var/ holds the house\'s own records: it is never opened to a handler');
        self::assertStringContainsString('a directory of its own', (string) $plan->asks);
    }

    public function testAStoreOnTheNetworkDoesNotFitAndAsksAPerson(): void
    {
        $plan = $this->work(storage: ['driver' => 'mysql', 'dsn' => 'mysql:host=10.0.0.5;dbname=app'])->planFor(self::operation('herramientas.agregar'));

        self::assertNotNull($plan);
        self::assertFalse($plan->confined);
        self::assertSame([], $plan->state);
        self::assertStringContainsString('network', (string) $plan->asks);
    }

    public function testAPluginNamesTheStateItKeepsElsewhere(): void
    {
        mkdir($this->root . '/var/taller', 0o755, true);
        $plugin = new DeclaringPlugin(['herramientas.agregar' => ['var/taller/inventario.json']]);

        $declared = $this->work($plugin)->planFor(self::operation('herramientas.agregar'));
        self::assertSame(['var/taller/inventario.json'], $declared?->state);
        self::assertSame('declared', $declared->source);

        $other = $this->work($plugin)->planFor(self::operation('herramientas.prestar'));
        self::assertSame(['var/herramientas.json'], $other?->state, 'an operation it does not name keeps the default');
    }

    #[DataProvider('notAPlaceForState')]
    public function testTheStateIsNeverWhereCodeOrAuthorityLives(string $path): void
    {
        $plan = $this->work(new DeclaringPlugin(['herramientas.agregar' => [$path]]))->planFor(self::operation('herramientas.agregar'));

        self::assertNotNull($plan, 'it is still work: it is refused, not rehearsed');
        self::assertNotNull($plan->refused, $path);
        self::assertStringContainsString($path === '' ? 'relative' : trim($path, '/'), $plan->refused);
        self::assertFalse($plan->confined);
        self::assertSame([], $plan->state);
    }

    /** @return iterable<string, array{0: string}> */
    public static function notAPlaceForState(): iterable
    {
        foreach ([
            'config/plugins.php', 'config/app.php', 'config', 'src/Plugins/Prestamos/Prestamos.php', 'src', 'vendor/autoload.php', 'vendor/milpa/datos.json', 'public/datos.json',
            '.milpa/decisions/x.md', 'storage/identity/enrollments.json', 'storage/identity/applied-trials.json', 'storage/identity',
            'var/agent-sessions.jsonl', 'var/trials/w1/copy/x.json', 'var/trials', 'var/work/a/pre/x', 'var/passkey/credentials.json',
            'var/agent/state.json', 'var/agent-runs/run.json', 'var/exercises/e1/x.json', 'var/boot-candidates/b1/x.json',
            'var/Agent/state.json', 'var/Passkey/credentials.json', 'var/Agent-Runs/lease.json', 'var/Work/pre.json',
            'var/Trials/w1/copy.json', 'var/Exercises/e1/x.json', 'var/Boot-Candidates/b1/x.json', 'CONFIG/app.json', 'VAR', 'var/.ENV.local',
            'var', 'storage', 'public/index.php', 'bin/coa', 'tests/x.json', 'composer.json', 'composer.lock', '.env', '.env.local', 'milpa.lock',
            'storage/plugins.json', 'resources/x.json', '.git/config', '.GIT/x.json', 'packages/x/.git', 'storage/datos/.git/commondir', 'node_modules/x/data.json', 'var/datos\\x.json',
            'var/hook.php', 'var/data/Clase.PHP', '.', '', '/etc/passwd', '../outside.json', 'var/../config/app.php', 'var//x.json', "var/x\0.json",
        ] as $path) {
            yield ($path === '' ? '(empty)' : $path) => [$path];
        }
    }

    public function testEachRefusalSaysWhatIsWrongWithThePath(): void
    {
        self::assertSame('a state is a path relative to the house', HouseWork::notAPlaceForState($this->root, '/etc/passwd'));
        self::assertSame('a state is a path relative to the house, with no traversal', HouseWork::notAPlaceForState($this->root, 'var/../config/app.php'));
        self::assertSame('nothing under config/ is state', HouseWork::notAPlaceForState($this->root, 'config/app.json'));
        self::assertNull(HouseWork::notAPlaceForState($this->root, 'var/herramientas.json'));
        self::assertNull(HouseWork::notAPlaceForState($this->root, 'var/data'), 'a directory of its own');
        self::assertNull(HouseWork::notAPlaceForState($this->root, 'storage/datos/app.db'));
        self::assertNull(HouseWork::notAPlaceForState($this->root, 'storage/.github/app.db'), 'a name that only begins like .git');
    }

    public function testADirectoryTooLargeForThePreImageAsksAPersonToo(): void
    {
        mkdir($this->root . '/var/data/deep', 0o755, true);
        file_put_contents($this->root . '/var/data/deep/app.db', str_repeat('x', HouseWork::PRE_IMAGE_LIMIT + 1));

        $plan = $this->work(storage: ['driver' => 'sqlite', 'path' => $this->root . '/var/data/app.db'])->planFor(self::operation('herramientas.agregar'));

        self::assertSame(['var/data'], $plan?->state);
        self::assertStringContainsString('pre-image', (string) $plan->asks);
        self::assertSame(HouseWork::PRE_IMAGE_LIMIT + 1, HouseWork::size($this->root, ['var/data', 'var/nunca.json']));
    }

    public function testALinkIsNeverFollowedToState(): void
    {
        symlink($this->root . '/config', $this->root . '/var/enlace');
        file_put_contents($this->root . '/config/plugins.php', '<?php return [];');
        symlink($this->root . '/config/plugins.php', $this->root . '/var/datos.json');
        mkdir($this->root . '/var/real', 0o755, true);
        symlink($this->root . '/var/real', $this->root . '/var/atajo');

        foreach (['var/enlace/datos.json', 'var/datos.json', 'var/enlace', 'var/atajo/datos.json'] as $path) {
            $plan = $this->work(new DeclaringPlugin(['herramientas.agregar' => [$path]]))->planFor(self::operation('herramientas.agregar'));
            self::assertNotNull($plan?->refused, $path);
            self::assertStringContainsString('link', $plan->refused);
        }
    }

    public function testADeclarationThatIsNotAListOfPathsIsRefused(): void
    {
        foreach ([['herramientas.agregar' => 'var/x.json'], ['herramientas.agregar' => [['var/x.json']]], ['herramientas.agregar' => []], ['herramientas.agregar' => [7]], ['herramientas.agregar' => ['el' => 'var/x.json']]] as $declaration) {
            $plan = $this->work(new DeclaringPlugin($declaration))->planFor(self::operation('herramientas.agregar'));
            self::assertNotNull($plan?->refused, json_encode($declaration) ?: '');
        }
    }

    public function testWorkWithNowhereToKeepStateIsNotWork(): void
    {
        unlink($this->root . '/src/Plugins/Prestamos/Entities/Herramienta.php');

        self::assertNull($this->work()->planFor(self::operation('herramientas.agregar')), 'no entities and nothing declared: it is rehearsed, and a rehearsal is not evidence of the house');
        self::assertNull($this->work(storage: ['driver' => 'memory'])->planFor(self::operation('herramientas.agregar')));
    }

    public function testAnOperationNoPluginOfTheHouseProvidesIsNotWork(): void
    {
        self::assertNull($this->work()->planFor(self::operation('otros.agregar')));
    }

    public function testWithoutASandboxTheCallAsksAPerson(): void
    {
        $plan = $this->work(runner: new TrialRunner(bwrap: '/nonexistent/bwrap'))->planFor(self::operation('herramientas.agregar'));

        self::assertNotNull($plan);
        self::assertFalse($plan->confined);
        self::assertStringContainsString('cannot confine', (string) $plan->asks);
        self::assertSame(['var/herramientas.json'], $plan->state, 'where the state is is still known and said');
    }

    public function testInAutoOnlyWhatTheHouseCanUndoRunsWithoutAsking(): void
    {
        file_put_contents($this->root . '/var/herramientas.json', str_repeat('x', HouseWork::PRE_IMAGE_LIMIT + 1));

        $big = $this->work()->planFor(self::operation('herramientas.agregar'));
        self::assertTrue($big?->confined, 'it is still confined');
        self::assertStringContainsString('pre-image', (string) $big->asks);

        $guaranteed = $this->work()->planFor(self::operation('herramientas.agregar', reversibility: Reversibility::Guaranteed));
        self::assertNull($guaranteed?->asks, 'the operation guarantees its own way back');
        self::assertFalse($guaranteed->preImage, 'and the house keeps no pre-image it has no room for');
        self::assertTrue($guaranteed->confined);

        file_put_contents($this->root . '/var/herramientas.json', '[]');
        self::assertNull($this->work()->planFor(self::operation('herramientas.agregar'))?->asks);
    }

    public function testDiscoversCustomVarJsonStoresFromPluginClassWithoutExecutingIt(): void
    {
        file_put_contents($this->root . '/src/Plugins/Prestamos/Prestamos.php', <<<'PHP'
<?php
declare(strict_types=1);
namespace App\Plugins\Prestamos;
throw new \RuntimeException('plugin class must never be executed during store discovery');
// ['path' => 'var/from_comment.json']
/** ['path' => "var/from_docblock.json"] */
final class Prestamos
{
    private string $root = '';
    public function boot(): void
    {
        $root = (new \Milpa\Runtime\Support\RootResolver())->resolve();
        $a = ['path' => (new \Milpa\Runtime\Support\RootResolver())->resolve() . '/var/training_sessions.json'];
        $b = ['path' => 'var/custom_items.json'];
        $c = ["path" => "var/nested/workout_logs.json"];
        $d = ['path' => "{$root}/var/interp_store.json"];
        $e = ['path' => "$this->root/var/prop_interp.json"];
        $f = ['path' => __DIR__ . '/../../../var/dir_relative.json'];
        $g = ['path' => \dirname(__DIR__, 3) . '/var/dirname_store.json'];
        $h = new FileRepository('var/repo_short.json');
        $i = new \Milpa\Data\FileRepository($root . '/var/repo_fqcn.json');
        $j = new Data\FileRepository(entityClass: 'Item', file: 'var/repo_named.json');
        $dupDefault = ['path' => $root . '/var/herramientas.json'];
        $dupCustom = ['path' => 'var/training_sessions.json'];
    }
}
PHP);

        $plan = $this->work()->planFor(self::operation('herramientas.agregar'));

        self::assertNotNull($plan);
        self::assertNull($plan->refused);
        self::assertSame([
            'var/custom_items.json',
            'var/dir_relative.json',
            'var/dirname_store.json',
            'var/herramientas.json',
            'var/interp_store.json',
            'var/nested/workout_logs.json',
            'var/prop_interp.json',
            'var/repo_fqcn.json',
            'var/repo_named.json',
            'var/repo_short.json',
            'var/training_sessions.json',
        ], $plan->state);
        self::assertSame('entities', $plan->source);
        self::assertTrue($plan->confined);
    }

    public function testCustomStoreDiscoveryRejectsNonStoreLiteralsRuntimeFilesSecretsSymlinksAndUnsafePathsFailClosed(): void
    {
        file_put_contents($this->root . '/config/app.json', '{}');
        symlink($this->root . '/config/app.json', $this->root . '/var/symlink_store.json');
        symlink($this->root . '/config', $this->root . '/var/linkdir');

        file_put_contents($this->root . '/src/Plugins/Prestamos/Prestamos.php', <<<'PHP'
<?php
declare(strict_types=1);
namespace App\Plugins\Prestamos;
final class Prestamos
{
    public function boot(): void
    {
        $root = '/house';
        // Non-store-declaration positions must never grant write access.
        file_get_contents('var/socios.json');
        $err = new \RuntimeException('var/otros.json');
        $err2 = new \RuntimeException('var/live-nonces.json');
        $ignored = ['other' => 'var/not_a_path_key.json'];
        $badDirname = ['path' => dirname(__DIR__, 2) . '/var/wrong_depth2.json'];
        $badDirname4 = ['path' => dirname(__DIR__, 4) . '/var/wrong_depth4.json'];
        $badDir = ['path' => __DIR__ . '/../../var/wrong_rel.json'];
        $badInterp = ['path' => "/tmp{$root}/var/prefixed_interp.json"];
        $entries = [
            ['path' => 'var/training_sessions.json'],
            ['path' => 'var/live-nonces.json'],
            ['path' => 'var/Live-Nonces.json'],
            ['path' => 'var/screen-review/item.json'],
            ['path' => 'var/Screen-Review/item.json'],
            ['path' => 'var/screen-drafts/draft.json'],
            ['path' => 'var/seeds/blog.json'],
            ['path' => 'var/layout-state.json'],
            ['path' => 'var/presentation-overrides.json'],
            ['path' => 'var/screens.json'],
            ['path' => 'var/auth.json'],
            ['path' => 'var/x/auth.json'],
            ['path' => 'var/symlink_store.json'],
            ['path' => 'var/linkdir/escaped.json'],
            ['path' => '../outside.json'],
            ['path' => 'var/../config/app.json'],
            ['path' => 'var/sub/../../config/app.json'],
            ['path' => 'config/app.json'],
            ['path' => 'src/Plugins/Prestamos/data.json'],
            ['path' => '.env'],
            ['path' => 'var/.env.json'],
            ['path' => 'var/.ENV.json'],
            ['path' => 'var/.git/config.json'],
            ['path' => 'var/agent/state.json'],
            ['path' => 'var/Agent/state.json'],
            ['path' => 'var/Passkey/credentials.json'],
            ['path' => 'var/agent-runs/lease.json'],
            ['path' => 'var/Agent-Runs/lease.json'],
            ['path' => 'var/trials/w1/copy.json'],
            ['path' => 'var/work/pre.json'],
            ['path' => 'var/passkey/credentials.json'],
            ['path' => 'var/exercises/e1/data.json'],
            ['path' => 'var/boot-candidates/b1/data.json'],
            ['path' => 'var/agent-sessions.jsonl'],
            ['path' => '/var/absolute_only.json'],
            ['path' => '/etc/passwd.json'],
            ['path' => '/tmp' . '/var/concat_from_literal.json'],
            ['path' => "var/null_escape\0.json"],
            ['path' => "var/hex_null\x00.json"],
            ['path' => 'var\\backslash.json'],
            ['path' => 'var/sub\\backslash.json'],
            ['path' => $root . '/var/agent/concat_agent.json'],
            ['path' => $root . '/var/../config/concat_trav.json'],
        ];
    }
}
PHP);

        $plan = $this->work()->planFor(self::operation('herramientas.agregar'));

        self::assertNotNull($plan);
        self::assertNull($plan->refused);
        self::assertSame(
            ['var/herramientas.json', 'var/training_sessions.json'],
            $plan->state,
            'only the default entity store and validated store-declared var/*.json path survive fail-closed filtering',
        );
    }

    public function testZeroEntityPluginReadingAnotherStoreDoesNotAutoMountItAndScreenEntityStillDerivesItsStore(): void
    {
        unlink($this->root . '/src/Plugins/Prestamos/Entities/Herramienta.php');
        file_put_contents($this->root . '/src/Plugins/Prestamos/Prestamos.php', <<<'PHP'
<?php
declare(strict_types=1);
namespace App\Plugins\Prestamos;
final class Prestamos
{
    public function read(): string { return (string) file_get_contents('var/catalogo.json'); }
}
PHP);
        self::assertNull($this->work()->planFor(self::operation('herramientas.agregar')));

        file_put_contents($this->root . '/src/Plugins/Prestamos/Entities/Screen.php', '<?php // entity');
        $plan = $this->work()->planFor(self::operation('herramientas.agregar'));
        self::assertSame(['var/screens.json'], $plan?->state, 'entity named Screen still derives var/screens.json');
    }

    public function testCustomStoreDiscoveryIgnoresExternalInternalSymlinkedAndOversizedPluginFiles(): void
    {
        $outside = $this->root . '/outside-plugin.php';
        file_put_contents($outside, "<?php\n\$p = ['path' => 'var/from_symlink_plugin.json'];\n");
        symlink($outside, $this->root . '/src/Plugins/Prestamos/Prestamos.php');
        self::assertSame(['var/herramientas.json'], $this->work()->planFor(self::operation('herramientas.agregar'))?->state);

        // Internal symlink inside the same plugin directory must also be rejected by is_link().
        unlink($this->root . '/src/Plugins/Prestamos/Prestamos.php');
        file_put_contents($this->root . '/src/Plugins/Prestamos/Real.php', "<?php\n\$p = ['path' => 'var/from_internal_symlink.json'];\n");
        symlink($this->root . '/src/Plugins/Prestamos/Real.php', $this->root . '/src/Plugins/Prestamos/Prestamos.php');
        self::assertSame(['var/herramientas.json'], $this->work()->planFor(self::operation('herramientas.agregar'))?->state);

        // Oversized plugin file (> 512 KiB) is skipped fail-closed.
        unlink($this->root . '/src/Plugins/Prestamos/Prestamos.php');
        file_put_contents($this->root . '/src/Plugins/Prestamos/Prestamos.php', "<?php\n\$p = ['path' => 'var/oversized.json'];\n// " . str_repeat('a', 525_000));
        self::assertSame(['var/herramientas.json'], $this->work()->planFor(self::operation('herramientas.agregar'))?->state);
    }

    public function testDiscoversPluginDeclaredSqliteStoreDirectoriesWithoutExecutingPluginClass(): void
    {
        file_put_contents($this->root . '/src/Plugins/Prestamos/Prestamos.php', <<<'PHP'
<?php
declare(strict_types=1);
namespace App\Plugins\Prestamos;
throw new \RuntimeException('plugin class must never be executed during sqlite store discovery');
// ['dsn' => 'sqlite:var/from_comment/app.sqlite']
final class Prestamos
{
    private string $root = '';
    public function boot(): void
    {
        $root = (new \Milpa\Runtime\Support\RootResolver())->resolve();
        $a = ['driver' => 'sqlite', 'path' => $root . '/var/db/app.sqlite'];
        $b = ['path' => 'var/db/second.sqlite3'];
        $c = ['dsn' => 'sqlite:' . $root . '/var/dsn_concat/app.sqlite'];
        $d = ['dsn' => 'sqlite:' . ($root . '/var/dsn_paren/app.db')];
        $e = ['dsn' => 'sqlite:var/dsn_rel/app.SQLITE'];
        $f = ['dsn' => "sqlite:{$root}/var/dsn_interp/app.sqlite"];
        $g = ['dsn' => "sqlite:$this->root/var/dsn_prop/app.sqlite3"];
        $h = ['dsn' => 'sqlite:' . __DIR__ . '/../../../var/dsn_dir/app.db'];
        $i = ['dsn' => 'sqlite:' . \dirname(__DIR__, 3) . '/var/dsn_dirname/app.sqlite'];
        $j = new SqliteRepository($root . '/var/repo_pos/app.sqlite', \stdClass::class);
        $k = new \Milpa\Data\SqliteRepository(entityClass: \stdClass::class, dbPath: $root . '/var/repo_dbpath/app.sqlite');
        $l = new Custom\SqliteRepository(entityClass: \stdClass::class, path: 'var/repo_path/app.db');
        $m = new Custom\SqliteRepository(entityClass: \stdClass::class, dsn: 'sqlite:' . $root . '/var/repo_dsn/app.sqlite3');
        $n = new Custom\SqliteRepository(entityClass: \stdClass::class, file: 'var/repo_file/app.sqlite');
    }
}
PHP);

        $plan = $this->work()->planFor(self::operation('herramientas.agregar'));

        self::assertNotNull($plan);
        self::assertNull($plan->refused);
        self::assertNull($plan->asks);
        self::assertTrue($plan->confined);
        self::assertSame([
            'var/db',
            'var/dsn_concat',
            'var/dsn_dir',
            'var/dsn_dirname',
            'var/dsn_interp',
            'var/dsn_paren',
            'var/dsn_prop',
            'var/dsn_rel',
            'var/herramientas.json',
            'var/repo_dbpath',
            'var/repo_dsn',
            'var/repo_file',
            'var/repo_path',
            'var/repo_pos',
        ], $plan->state);

        // Zero-entity plugin declaring only a dedicated SQLite store still resolves cleanly to its directory.
        unlink($this->root . '/src/Plugins/Prestamos/Entities/Herramienta.php');
        file_put_contents($this->root . '/src/Plugins/Prestamos/Prestamos.php', "<?php\n\$r = new \\Milpa\\Data\\SqliteRepository(dbPath: \$root . '/var/db/only.sqlite', entityClass: \\stdClass::class);\n");
        $onlySqlite = $this->work()->planFor(self::operation('herramientas.agregar'));
        self::assertNotNull($onlySqlite);
        self::assertNull($onlySqlite->refused);
        self::assertNull($onlySqlite->asks);
        self::assertTrue($onlySqlite->confined);
        self::assertSame(['var/db'], $onlySqlite->state);
    }

    public function testPluginDeclaredBareVarSqliteDatabaseNeverMountsVarAndAsksAPerson(): void
    {
        foreach ([
            "['driver' => 'sqlite', 'path' => \$root . '/var/app.sqlite']",
            "['dsn' => 'sqlite:' . \$root . '/var/app.sqlite']",
            "new \\Milpa\\Data\\SqliteRepository(\$root . '/var/app.db', \\stdClass::class)",
        ] as $declaration) {
            file_put_contents($this->root . '/src/Plugins/Prestamos/Prestamos.php', "<?php\n\$cfg = {$declaration};\n");
            $plan = $this->work()->planFor(self::operation('herramientas.agregar'));

            self::assertNotNull($plan, $declaration);
            self::assertFalse($plan->confined, "bare var/ SQLite must never mount var/ writable: {$declaration}");
            self::assertSame([], $plan->state, $declaration);
            self::assertStringContainsString('a directory of its own', (string) $plan->asks, $declaration);
        }
    }

    public function testSqliteStoreDiscoveryRejectsUnsafePathsSymlinksWrongPositionsAndBadParentDirsFailClosed(): void
    {
        mkdir($this->root . '/var/safe', 0o755, true);
        file_put_contents($this->root . '/config/secret.sqlite', '');
        symlink($this->root . '/config', $this->root . '/var/linkdb');
        symlink($this->root . '/config/secret.sqlite', $this->root . '/var/safe/linkfile.sqlite');
        file_put_contents($this->root . '/var/regular_file', 'not a directory');
        $longExpr = '$a' . str_repeat(' . $b', 40) . " . '/var/too_long/app.sqlite'";

        file_put_contents($this->root . '/src/Plugins/Prestamos/Prestamos.php', <<<PHP
<?php
declare(strict_types=1);
namespace App\Plugins\Prestamos;
final class Prestamos
{
    public function boot(): void
    {
        \$root = '/house';
        // Non-store positions must never grant write access.
        file_get_contents('var/db/other.sqlite');
        \$err = new \RuntimeException('var/db/other.sqlite');
        \$ignored = ['other' => 'var/db/not_path.sqlite'];
        // Wrong repository/position kinds.
        \$wrong1 = new FileRepository('var/wrong_file_repo/app.sqlite');
        \$wrong2 = new SqliteRepository('var/wrong_sqlite_repo/app.json');
        \$wrong3 = ['dsn' => 'sqlite:var/wrong_dsn_ext/app.json'];
        \$wrong4 = ['dsn' => 'var/missing_prefix/app.sqlite'];
        \$wrong5 = ['dsn' => 'mysql:host=127.0.0.1;dbname=var/mysql/app.sqlite'];
        \$wrong6 = ['dsn' => 'sqlite::memory:'];
        \$wrong7 = ['dsn' => "sqlite:/tmp{\$root}/var/prefixed/app.sqlite"];
        \$wrong8 = ['dsn' => 'sqlite:' . '/tmp' . '/var/litconcat/app.sqlite'];
        \$wrong9 = ['dsn' => 'sqlite:' . dirname(__DIR__, 2) . '/var/baddepth/app.sqlite'];
        \$wrong10 = ['dsn' => 'sqlite:' . __DIR__ . '/../../var/baddir/app.sqlite'];
        \$wrong11 = ['path' => 'sqlite:var/dsn_in_path/app.sqlite'];
        \$tooLong = ['path' => {$longExpr}];
        \$entries = [
            ['path' => 'var/db/valid.sqlite'],
            ['path' => 'var/agent/app.sqlite'],
            ['path' => 'var/Agent/app.sqlite'],
            ['path' => 'var/work/app.sqlite'],
            ['path' => 'var/Work/app.sqlite'],
            ['path' => 'var/trials/w1/app.sqlite'],
            ['path' => 'var/passkey/app.sqlite'],
            ['path' => 'var/agent-runs/app.sqlite'],
            ['path' => 'var/exercises/app.sqlite'],
            ['path' => 'var/boot-candidates/app.sqlite'],
            ['path' => 'var/screen-review/a.sqlite'],
            ['path' => 'var/Screen-Review/a.sqlite'],
            ['path' => 'var/screen-drafts/a.sqlite'],
            ['path' => 'var/seeds/a.sqlite'],
            ['path' => 'var/db.php/app.sqlite'],
            ['path' => 'var/live-nonces.json/app.sqlite'],
            ['path' => 'var/auth.json/app.sqlite'],
            ['path' => 'var/regular_file/app.sqlite'],
            ['path' => 'var/linkdb/app.sqlite'],
            ['path' => 'var/safe/linkfile.sqlite'],
            ['path' => 'var/.env/app.sqlite'],
            ['path' => 'var/.git/app.sqlite'],
            ['path' => 'var/db/.hidden.sqlite'],
            ['path' => 'storage/db/app.sqlite'],
            ['path' => 'config/app.sqlite'],
            ['path' => '../outside/app.sqlite'],
            ['path' => 'var/../config/app.sqlite'],
            ['path' => '/var/db/abs.sqlite'],
        ];
    }
}
PHP);

        $plan = $this->work()->planFor(self::operation('herramientas.agregar'));

        self::assertNotNull($plan);
        self::assertNull($plan->refused);
        self::assertNull($plan->asks);
        self::assertSame(['var/db', 'var/herramientas.json'], $plan->state);
        self::assertSame(['var/db'], $plan->directories);
    }

    public function testArrayDriverScopeConstrainsPathExpressionsWithoutLeakingAcrossSiblingOrNestedArrays(): void
    {
        // Exact 64 significant tokens (accepted) vs 65 significant tokens (rejected).
        $expr64 = 'foo($a)' . str_repeat(' . $b', 29) . " . '/var/tok64/app.sqlite'";
        $expr65 = '$a' . str_repeat(' . $b', 31) . " . '/var/tok65/app.sqlite'";

        file_put_contents($this->root . '/src/Plugins/Prestamos/Prestamos.php', <<<PHP
<?php
declare(strict_types=1);
namespace App\Plugins\Prestamos;
final class Prestamos
{
    public function boot(): void
    {
        \$root = '/house';
        \$cfgDriver = 'sqlite';
        // driver => file must never treat .sqlite/.db paths as SQLite or trigger bare-var asks.
        \$fileBare = ['driver' => 'file', 'path' => \$root . '/var/app.sqlite'];
        \$fileAfter = ['path' => \$root . '/var/app_after.sqlite', 'driver' => 'FILE'];
        \$fileDb = ['driver' => 'file', 'path' => \$root . '/var/files/notes.db'];
        \$fileLong = array('driver' => 'file', 'path' => \$root . '/var/long_files/notes.db');
        \$fileDsn = ['driver' => 'file', 'dsn' => 'sqlite:' . \$root . '/var/file_dsn/app.sqlite'];
        \$fileJson = ['driver' => 'file', 'path' => \$root . '/var/valid_file.json'];
        // Other non-file/non-sqlite drivers must not be auto-mounted.
        \$mysql = ['driver' => 'mysql', 'path' => \$root . '/var/mysql_dir/app.sqlite'];
        \$memory = ['driver' => 'memory', 'path' => 'var/mem_ignored.json'];
        // driver => sqlite is SQLite-only (ignores .json).
        \$sqliteJson = ['driver' => 'sqlite', 'path' => 'var/sqlite_not_json.json'];
        // Last duplicate driver key wins.
        \$dupLastFile = ['driver' => 'sqlite', 'path' => 'var/last_wins_file/app.db', 'driver' => 'file'];
        // Sibling and nested arrays must not cross-contaminate driver scope.
        \$siblings = [
            ['driver' => 'file', 'path' => 'var/sibling_file/notes.db'],
            ['driver' => 'sqlite', 'path' => 'var/sibling_sqlite/app.sqlite'],
        ];
        \$outerFileInnerBare = [
            'driver' => 'file',
            'nested' => ['path' => 'var/nested_inner/app.sqlite'],
        ];
        \$outerBareInnerFile = [
            'meta' => ['driver' => 'file'],
            'path' => 'var/nested_outer/app.sqlite',
        ];
        \$dynamicDriver = ['driver' => \$cfgDriver, 'path' => 'var/dynamic_dir/app.sqlite'];
        \$dottedDir = ['driver' => 'sqlite', 'path' => \$root . '/var/db.v1/app.sqlite'];
        \$boundary64 = ['path' => {$expr64}];
        \$boundary65 = ['path' => {$expr65}];
    }
}
PHP);

        $plan = $this->work()->planFor(self::operation('herramientas.agregar'));

        self::assertNotNull($plan);
        self::assertNull($plan->refused);
        self::assertNull($plan->asks, 'file driver with var/app.sqlite must never trigger bare-var SQLite asks');
        self::assertTrue($plan->confined);
        self::assertSame([
            'var/db.v1',
            'var/dynamic_dir',
            'var/herramientas.json',
            'var/nested_inner',
            'var/nested_outer',
            'var/sibling_sqlite',
            'var/tok64',
            'var/valid_file.json',
        ], $plan->state);
        self::assertSame([
            'var/db.v1',
            'var/dynamic_dir',
            'var/nested_inner',
            'var/nested_outer',
            'var/sibling_sqlite',
            'var/tok64',
        ], $plan->directories);
    }

    public function testPhpAttributesAndInterpolatedBracesPreserveArrayDriverScopeAndNamedArguments(): void
    {
        file_put_contents($this->root . '/src/Plugins/Prestamos/Prestamos.php', <<<'PHP'
<?php
declare(strict_types=1);
namespace App\Plugins\Prestamos;
final class Prestamos
{
    public function boot(): void
    {
        $root = '/house';
        // Nested file outer + sqlite inner with attribute before path (driver before path).
        $nestedBefore = [
            'driver' => 'file',
            'backup' => [
                'driver' => 'sqlite',
                'map' => static fn (#[\SensitiveParameter] string $v): string => trim($v),
                'path' => $root . '/var/attr_main/main.sqlite',
            ],
        ];
        // Nested file outer + sqlite inner with interpolated path before attribute and driver after path.
        $nestedAfter = [
            'driver' => 'file',
            'backup' => [
                'path' => "{$root}/var/attr_interp/main.sqlite",
                'map' => static fn (#[\SensitiveParameter] #[\CustomAttr([1, 2], label: "{$root}")] string $v): string => trim($v),
                'driver' => 'sqlite',
            ],
        ];
        // Flat driver => file arrays containing attributes must keep file scope (no bare-var asks, no var/files mount).
        $flatFileBare = [
            'driver' => 'file',
            'map' => static fn (#[\SensitiveParameter] string $v): string => trim($v),
            'path' => $root . '/var/app.sqlite',
        ];
        $flatFileDirAfter = [
            'path' => $root . '/var/files/notes.db',
            'map' => static fn (#[\SensitiveParameter] string $v): string => trim($v),
            'driver' => 'file',
        ];
        // Named SqliteRepository argument following a closure parameter carrying an attribute.
        $repoWithAttr = new \Milpa\Data\SqliteRepository(
            entityClass: static fn (#[\SensitiveParameter] string $v): string => $v,
            dbPath: $root . '/var/attr_repo/app.sqlite',
        );
    }
}
PHP);

        $plan = $this->work()->planFor(self::operation('herramientas.agregar'));

        self::assertNotNull($plan);
        self::assertNull($plan->refused);
        self::assertNull($plan->asks, 'attributes inside file-driver array must not drop driver scope and trigger bare-var asks');
        self::assertTrue($plan->confined);
        self::assertSame([
            'var/attr_interp',
            'var/attr_main',
            'var/attr_repo',
            'var/herramientas.json',
        ], $plan->state);
        self::assertSame([
            'var/attr_interp',
            'var/attr_main',
            'var/attr_repo',
        ], $plan->directories);
    }

    /** The house's work layer over a fixture plugin that provides the two domain operations. */
    private function work(?object $plugin = null, mixed $storage = null, ?TrialRunner $runner = null): HouseWork
    {
        return new HouseWork($this->root, [$plugin ?? new PlainPlugin()], $storage, $runner ?? new TrialRunner(bwrap: $this->bwrap));
    }

    public static function operation(
        string $name,
        Subject $subject = Subject::Data,
        Externality $externality = Externality::None,
        Reversibility $reversibility = Reversibility::ManualRecovery,
        bool $requiresConfirmation = false,
    ): Operation {
        return new Operation(
            name: $name,
            description: 'Domain work',
            handler: static fn (): array => ['ok' => true],
            mutating: true,
            requiresConfirmation: $requiresConfirmation,
            effects: new EffectProfile(
                Mutation::Persistent,
                $externality,
                $reversibility,
                Authority::WriteAsUser,
                subject: $subject,
                rollbackContract: $reversibility === Reversibility::Guaranteed ? 'herramientas.devolver' : null,
            ),
        );
    }
}
