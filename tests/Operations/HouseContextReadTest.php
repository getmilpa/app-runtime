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

namespace Milpa\AppRuntime\Tests\Operations;

use Milpa\AppRuntime\Operations\AgentOperations;
use Milpa\AppRuntime\Support\Capabilities;
use Milpa\AppRuntime\Support\EffectiveStorage;
use Milpa\AppRuntime\Support\Events;
use Milpa\AppRuntime\Support\Foundation;
use Milpa\AppRuntime\Support\HttpConfigReader;
use Milpa\AppRuntime\Support\Operations;
use Milpa\AppRuntime\Web\PasskeyPlugin;
use Milpa\Attributes\PluginMetadata;
use Milpa\Command\Operation;
use Milpa\Container\DIContainer;
use Milpa\EventStore\EventStoreInterface;
use Milpa\EventStore\FileEventStore;
use Milpa\Http\HttpMethod;
use Milpa\Http\Routing\HandlerReference;
use Milpa\Http\Routing\Route;
use Milpa\Interfaces\Di\DIContainerInterface;
use Milpa\Interfaces\Plugin\PluginInterface;
use Milpa\Runtime\Http\RouteProviderInterface;
use Milpa\Runtime\Kernel;
use Milpa\ToolRuntime\ToolRegistry;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * F-HOUSE (greenhouse decisions/0183, primitive #1): `house:context` is the ONE call in which the
 * house explains itself structurally — the aggregate a session used to spend its opening model
 * calls re-deriving.
 *
 * The laws encoded here:
 *
 * - every key is ALWAYS present — the reader never probes which sections exist;
 * - each section is TIED TO ITS ONE AUTHORITY on a booted kernel: plugins to what the kernel
 *   booted, operations to `Operations::all`, capabilities to the capability registry's own
 *   answer, routes to the table the kernel's router holds, storage to the app config bag,
 *   foundation to `Foundation::answer` — a section that drifts from its authority is red here
 *   by construction, because the expectation IS the authority's live answer;
 * - no kernel is a fail-closed verdict (`ok:false`, in words), never a guess (H-GATE-1);
 * - the operation declares the read-only profile its siblings declare, and the catalogue it
 *   sits beside stays untouched.
 */
final class HouseContextReadTest extends TestCase
{
    /** The uniform shape: EVERY key, always — in this order. */
    private const UNIFORM_KEYS = [
        'ok',
        'app',
        'plugins',
        'storage',
        'routes',
        'surfaces',
        'events',
        'operations',
        'sessionTools',
        'skills',
        'components',
        'readings',
        'http',
        'tooling',
        'proposals',
        'conventions',
        'capabilities',
    ];

    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/milpa-ar-house-' . bin2hex(random_bytes(4));
        mkdir($this->root . '/config', 0o775, true);
        file_put_contents(
            $this->root . '/config/operations.php',
            "<?php\n\nreturn [\n"
                . '    \Milpa\AppRuntime\Operations\AgentOperations::class,' . "\n"
                . '    \Milpa\AppRuntime\Operations\CapabilityOperations::class,' . "\n"
                . '    \Milpa\AppRuntime\Operations\FoundationOperations::class,' . "\n"
                . "];\n",
        );
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    /**
     * Boots a real kernel over the fixture root and returns the operations facade.
     *
     * @param list<class-string>   $plugins
     * @param array<string, mixed> $extraConfig
     */
    private function booted(bool $declaresStorage = true, array $plugins = [HouseContextRoutedPlugin::class], array $extraConfig = []): AgentOperations
    {
        $container = new DIContainer();
        // A real event store, so the session notebook exists deterministically in this fixture.
        $container->registerService(EventStoreInterface::class, new FileEventStore($this->root . '/var/events.jsonl'));
        $kernel = Kernel::boot([
            'root' => $this->root,
            'container' => $container,
            'toolRegistry' => new ToolRegistry(new NullLogger()),
            'plugins' => $plugins,
            'config' => [
                'app' => ['name' => 'context-house'],
                ...($declaresStorage ? ['storage' => ['driver' => 'file', 'path' => 'var/data/app.json']] : []),
                ...$extraConfig,
            ],
        ]);
        $container->registerService(Kernel::class, $kernel);

        return new AgentOperations($container);
    }

    private function kernelOf(AgentOperations $ops): Kernel
    {
        // The same container the facade reads from — the test asks the authority, not a copy.
        $kernel = (new \ReflectionProperty(AgentOperations::class, 'container'))->getValue($ops);
        self::assertInstanceOf(DIContainerInterface::class, $kernel);
        $kernel = $kernel->get(Kernel::class);
        self::assertInstanceOf(Kernel::class, $kernel);

        return $kernel;
    }

    /** Every key, always — and each truth-tied section EQUALS its authority's live answer. */
    public function testItAnswersEveryKeyAndEachSectionEqualsItsAuthority(): void
    {
        $ops = $this->booted();
        $kernel = $this->kernelOf($ops);

        $answer = $ops->houseContext();

        self::assertTrue($answer['ok']);
        self::assertSame(self::UNIFORM_KEYS, array_keys($answer), 'the shape is uniform: every key, always');

        // app — name from the config bag, root from the kernel, foundation from Foundation itself.
        self::assertSame('context-house', $answer['app']['name']);
        self::assertSame($kernel->root(), $answer['app']['root']);
        self::assertSame(Foundation::answer($kernel->root()), $answer['app']['foundation'], 'foundation EQUALS what Foundation answers');

        // plugins — exactly what the kernel booted, in boot order, named by their own metadata.
        self::assertSame(
            $kernel->bootedPluginNames(),
            array_column($answer['plugins'], 'name'),
            'plugin names EQUAL the kernel\'s own booted list',
        );
        self::assertSame(
            [['class' => HouseContextRoutedPlugin::class, 'name' => 'HouseContextRoutedPlugin', 'provides' => [HouseContextCapability::class]]],
            $answer['plugins'],
        );

        // storage — what EffectiveStorage folds from the config bag's own block, and nothing that could be a secret.
        self::assertSame(EffectiveStorage::of(['driver' => 'file', 'path' => 'var/data/app.json']), $answer['storage']);
        self::assertSame(['driver' => 'file', 'where' => 'var/data/app.json', 'source' => 'config', 'configuration_required' => false], $answer['storage']);

        // routes — the table the kernel's router holds: the two the fixture plugin contributed.
        self::assertSame(['count' => 2, 'paths' => ['/context', '/context/{id}']], $answer['routes']);

        // surfaces — the pages the house serves from a declaration, as Surfaces folds its screens (greenhouse
        // decisions/0579): this house mounts none, and the convention is said all the same.
        self::assertSame(['pages' => [], 'convention' => \Milpa\AppRuntime\Web\Surfaces::CONVENTION], $answer['surfaces']);

        // events — the dispatcher's own memory, as `events:catalogue` folds it (greenhouse decisions/0228):
        // the section EQUALS the compact fold, and the fold equals the catalogue's counts. The kernel's own
        // dispatches are in it, so this fixture's `kernel.booted` is there whether or not anyone declared it.
        $container = (new \ReflectionProperty(AgentOperations::class, 'container'))->getValue($ops);
        self::assertInstanceOf(DIContainerInterface::class, $container);
        self::assertSame(Events::summary($container), $answer['events'], 'events EQUAL the fold events:catalogue prints');
        self::assertTrue($answer['events']['ok']);
        self::assertContains('kernel.booted', $answer['events']['names'], 'the kernel dispatched it while booting this very fixture');

        // capabilities — the capability registry's OWN answer, verbatim.
        self::assertSame(Capabilities::answer(), $answer['capabilities'], 'capabilities EQUAL the registry\'s answer');

        // operations — count and names straight from the assembled catalogue's registry.
        $declared = array_map(
            static fn (Operation $o): string => $o->name,
            Operations::all($kernel, $kernel->root()),
        );
        self::assertSame(['count' => \count($declared), 'names' => $declared], $answer['operations'], 'operations EQUAL Operations::all');
        self::assertContains('house:context', $declared, 'the house op itself sits in the catalogue it reports');

        // sessionTools — the notebook's names: this fixture stores sessions, so the three exist.
        self::assertSame(['plan', 'todo', 'work:claim-verified', 'HouseDebt', 'HouseDebtRead'], $answer['sessionTools']);

        // http — fails closed when config/http.php is absent.
        self::assertSame(
            [
                'configPresent' => false,
                'middlewareCount' => 0,
                'middleware' => ['hasCsrf' => false, 'hasRequestScope' => false, 'hasTelemetry' => false, 'hasRateLimit' => false],
                'exposedCount' => 0,
                'exposedAll' => false,
                'openapi' => false,
                'warnings' => [],
            ],
            $answer['http'],
        );

        // conventions — the layout the generators actually write to, verbatim.
        self::assertSame(
            [
                'plugins' => 'src/Plugins/<Name>/<Name>.php',
                'entities' => 'src/Plugins/<Name>/Entities',
                'controllers' => 'src/Plugins/<Name>/Controllers',
                'config' => 'config/',
            ],
            $answer['conventions'],
        );
    }

    public function testHttpSummaryReportsExposedCountAndOpenApiAndFailsClosedOnInvalidConfig(): void
    {
        $ops = $this->booted();
        $noMiddleware = ['hasCsrf' => false, 'hasRequestScope' => false, 'hasTelemetry' => false, 'hasRateLimit' => false];

        // Missing config/http.php -> 0 / false.
        self::assertSame(
            ['configPresent' => false, 'middlewareCount' => 0, 'middleware' => $noMiddleware, 'exposedCount' => 0, 'exposedAll' => false, 'openapi' => false, 'warnings' => []],
            $ops->houseContext()['http'],
        );

        // Non-array config/http.php -> fails closed to 0 / false while still reporting configPresent: true.
        file_put_contents($this->root . '/config/http.php', "<?php\nreturn 'not-an-array';\n");
        self::assertSame(
            ['configPresent' => true, 'middlewareCount' => 0, 'middleware' => $noMiddleware, 'exposedCount' => 0, 'exposedAll' => false, 'openapi' => false, 'warnings' => []],
            $ops->houseContext()['http'],
        );

        // Explicit arrays with openapi disabled.
        file_put_contents($this->root . '/config/http.php', "<?php\nreturn ['middleware' => ['A', 'B'], 'expose' => ['demo:list', 'demo:create', 'demo:show'], 'openapi' => false];\n");
        self::assertSame(
            ['configPresent' => true, 'middlewareCount' => 2, 'middleware' => $noMiddleware, 'exposedCount' => 3, 'exposedAll' => false, 'openapi' => false, 'warnings' => []],
            $ops->houseContext()['http'],
        );

        // Path-mounted openapi => '/openapi.json' (as written by http:openapi).
        file_put_contents($this->root . '/config/http.php', "<?php\nreturn ['expose' => ['demo:list'], 'openapi' => '/openapi.json'];\n");
        self::assertSame(
            ['configPresent' => true, 'middlewareCount' => 0, 'middleware' => $noMiddleware, 'exposedCount' => 1, 'exposedAll' => false, 'openapi' => true, 'warnings' => []],
            $ops->houseContext()['http'],
        );

        // Wildcard exposure requires literal '*' (never padded ' * ').
        file_put_contents($this->root . '/config/http.php', "<?php\nreturn ['expose' => ['*'], 'openapi' => '/openapi.json'];\n");
        self::assertSame(
            ['configPresent' => true, 'middlewareCount' => 0, 'middleware' => $noMiddleware, 'exposedCount' => 0, 'exposedAll' => true, 'openapi' => true, 'warnings' => []],
            $ops->houseContext()['http'],
        );
        file_put_contents($this->root . '/config/http.php', "<?php\nreturn ['expose' => [' * '], 'openapi' => '/openapi.json'];\n");
        self::assertSame(
            ['configPresent' => true, 'middlewareCount' => 0, 'middleware' => $noMiddleware, 'exposedCount' => 0, 'exposedAll' => false, 'openapi' => false, 'warnings' => []],
            $ops->houseContext()['http'],
        );

        // Invalid openapi values (matching HttpExposureOperations::normalizeOpenApiPath()) ALL return false.
        foreach ([true, '', '/', '//', '///', '/a?x=2', '/a/{name}', '/open api.json', '/a#frag'] as $badOpenApi) {
            file_put_contents($this->root . '/config/http.php', "<?php\nreturn ['expose' => [], 'openapi' => " . var_export($badOpenApi, true) . "];\n");
            self::assertFalse(
                $ops->houseContext()['http']['openapi'],
                'Invalid openapi value ' . var_export($badOpenApi, true) . ' must report false',
            );
        }

        // Any invalid entry in `expose` fails closed across exposedCount, exposedAll, and openapi.
        foreach ([
            [['oops'], null, '', '   ', 42],
            ['*', null],
            ['demo:list', ['oops']],
        ] as $invalidExpose) {
            file_put_contents($this->root . '/config/http.php', "<?php\nreturn ['expose' => " . var_export($invalidExpose, true) . ", 'openapi' => '/api.json'];\n");
            self::assertSame(
                ['configPresent' => true, 'middlewareCount' => 0, 'middleware' => $noMiddleware, 'exposedCount' => 0, 'exposedAll' => false, 'openapi' => false, 'warnings' => []],
                $ops->houseContext()['http'],
            );
        }

        // Duplicate valid operation names deduplicate cleanly.
        file_put_contents($this->root . '/config/http.php', "<?php\nreturn ['expose' => ['demo:list', 'demo:list', 'demo:create'], 'openapi' => false];\n");
        self::assertSame(
            ['configPresent' => true, 'middlewareCount' => 0, 'middleware' => $noMiddleware, 'exposedCount' => 2, 'exposedAll' => false, 'openapi' => false, 'warnings' => []],
            $ops->houseContext()['http'],
        );

        // Noisy config/http.php echoing stdout is isolated and never leaks output.
        file_put_contents($this->root . '/config/http.php', "<?php\necho 'SHOULD_NOT_LEAK';\nreturn ['expose' => ['demo:list'], 'openapi' => '/openapi.json'];\n");
        $levelBefore = ob_get_level();
        ob_start();
        $noisy = $ops->houseContext()['http'];
        $leaked = ob_get_clean();
        self::assertSame($levelBefore, ob_get_level());
        self::assertSame('', $leaked);
        self::assertSame(
            ['configPresent' => true, 'middlewareCount' => 0, 'middleware' => $noMiddleware, 'exposedCount' => 1, 'exposedAll' => false, 'openapi' => true, 'warnings' => []],
            $noisy,
        );

        // Broken config/http.php that opens a nested output buffer and throws restores exact caller ob_get_level().
        file_put_contents($this->root . '/config/http.php', "<?php\nob_start();\necho 'NESTED_LEAK';\nthrow new \\RuntimeException('broken');\n");
        ob_start();
        echo 'caller-sentinel';
        $callerLevel = ob_get_level();
        $broken = $ops->houseContext()['http'];
        self::assertSame($callerLevel, ob_get_level());
        $callerOut = ob_get_clean();
        self::assertSame('caller-sentinel', $callerOut);
        self::assertSame(
            ['configPresent' => true, 'middlewareCount' => 0, 'middleware' => $noMiddleware, 'exposedCount' => 0, 'exposedAll' => false, 'openapi' => false, 'warnings' => []],
            $broken,
        );
    }

    public function testHttpSummaryDetectsMiddlewareFlagsSecurityWarningsAndTriggersZeroAutoloads(): void
    {
        mkdir($this->root . '/vendor/composer', 0o700, true);
        file_put_contents(
            $this->root . '/config/plugins.php',
            "<?php\nreturn [\\" . PasskeyPlugin::class . "::class];\n",
        );
        file_put_contents(
            $this->root . '/vendor/composer/installed.json',
            json_encode(['packages' => [
                ['name' => 'milpa/request-scope'],
                ['name' => 'milpa/telemetry'],
            ]], \JSON_THROW_ON_ERROR),
        );

        // Regression control: when the booted kernel does NOT include PasskeyPlugin, disk config/plugins.php
        // MUST NOT cause a false "PasskeyPlugin mounts cookie sessions" warning!
        $withoutPasskey = $this->booted(plugins: [HouseContextRoutedPlugin::class]);
        file_put_contents($this->root . '/config/http.php', "<?php\nreturn ['expose' => [], 'middleware' => []];\n");
        self::assertSame([], $withoutPasskey->houseContext()['http']['warnings']);

        // Booted kernel WITH PasskeyPlugin active:
        $ops = $this->booted(
            plugins: [HouseContextRoutedPlugin::class, PasskeyPlugin::class],
            extraConfig: ['passkey' => ['rpId' => 'localhost']],
        );

        // With 0 exposed ops: PasskeyPlugin warning fires, but request-scope/telemetry do NOT (nothing exposed yet).
        $unexposed = $ops->houseContext()['http'];
        self::assertSame(
            ["PasskeyPlugin mounts cookie sessions without CsrfMiddleware in config/http.php 'middleware'."],
            $unexposed['warnings'],
        );

        // With exposed op and empty middleware: all 3 warnings fire.
        file_put_contents($this->root . '/config/http.php', "<?php\nreturn ['expose' => ['demo:list'], 'middleware' => []];\n");
        $exposed = $ops->houseContext()['http'];
        self::assertSame([
            "PasskeyPlugin mounts cookie sessions without CsrfMiddleware in config/http.php 'middleware'.",
            "milpa/request-scope is installed without RequestScopeMiddleware in config/http.php 'middleware'.",
            "milpa/telemetry is installed without TelemetryMiddleware in config/http.php 'middleware'.",
        ], $exposed['warnings']);

        // Wiring CsrfMiddleware, RequestScopeMiddleware, TelemetryMiddleware, RateLimitMiddleware clears all warnings!
        file_put_contents($this->root . '/config/http.php', <<<'PHP'
<?php
return [
    'expose' => ['demo:list'],
    'middleware' => [
        'Milpa\\WebSecurity\\CsrfMiddleware',
        'Milpa\\RequestScope\\RequestScopeMiddleware',
        'Milpa\\Telemetry\\TelemetryMiddleware',
        'Milpa\\WebSecurity\\RateLimitMiddleware',
    ],
];
PHP);
        $wired = $ops->houseContext()['http'];
        self::assertSame(
            ['hasCsrf' => true, 'hasRequestScope' => true, 'hasTelemetry' => true, 'hasRateLimit' => true],
            $wired['middleware'],
        );
        self::assertSame([], $wired['warnings']);

        // Milpa\Auth\Http\CsrfGuard (with or without leading \) also satisfies hasCsrf.
        foreach (['Milpa\\Auth\\Http\\CsrfGuard', '\\Milpa\\Auth\\Http\\CsrfGuard'] as $csrfClass) {
            file_put_contents($this->root . '/config/http.php', "<?php\nreturn ['expose' => [], 'middleware' => [" . var_export($csrfClass, true) . "]];\n");
            $checked = $ops->houseContext()['http'];
            self::assertTrue($checked['middleware']['hasCsrf'], $csrfClass);
            self::assertSame([], $checked['warnings']);
        }

        // Precision negative controls: unknown *\\CsrfMiddleware and whitespace-padded names MUST return hasCsrf: false!
        foreach ([
            'Example\\CsrfMiddleware',
            'App\\Http\\CsrfMiddleware',
            ' Milpa\\WebSecurity\\CsrfMiddleware ',
            'Milpa\\WebSecurity\\CsrfMiddleware ',
        ] as $untrustedOrPadded) {
            $summary = HttpConfigReader::middlewareSummary([$untrustedOrPadded]);
            self::assertFalse($summary['hasCsrf'], 'Must reject untrusted or padded CSRF class: ' . var_export($untrustedOrPadded, true));
        }

        // Zero-autoload proof in a clean subprocess: inspecting config/http.php with PasskeyPlugin class-string never autoloads PasskeyPlugin.
        $autoload = \dirname(__DIR__, 2) . '/vendor/autoload.php';
        $script = <<<'PHP'
require $argv[1];
$summary = \Milpa\AppRuntime\Support\HttpConfigReader::summary($argv[2], [\Milpa\AppRuntime\Web\PasskeyPlugin::class]);
echo json_encode([
    'passkey_loaded' => class_exists(\Milpa\AppRuntime\Web\PasskeyPlugin::class, false),
    'warnings' => $summary['warnings'],
], JSON_THROW_ON_ERROR);
PHP;
        file_put_contents($this->root . '/config/http.php', "<?php\nreturn ['expose' => ['demo:list'], 'middleware' => []];\n");
        $proc = proc_open([\PHP_BINARY, '-r', $script, $autoload, $this->root], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($proc);
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        self::assertSame(0, proc_close($proc), $stderr);
        $probe = json_decode($stdout, true, 512, \JSON_THROW_ON_ERROR);
        self::assertFalse($probe['passkey_loaded']);
        self::assertCount(3, $probe['warnings']);
    }

    public function testHttpReportHandlesNonRemovableOutputBufferWithoutLooping(): void
    {
        $autoload = \dirname(__DIR__, 2) . '/vendor/autoload.php';
        file_put_contents(
            $this->root . '/config/http.php',
            "<?php\nob_start(null, 0, \\PHP_OUTPUT_HANDLER_CLEANABLE | \\PHP_OUTPUT_HANDLER_FLUSHABLE);\nthrow new \\RuntimeException('locked');\n",
        );

        $code = 'require ' . var_export($autoload, true) . ';'
            . '$m = new ReflectionMethod(Milpa\\AppRuntime\\Operations\\Agent\\HouseReport::class, "http");'
            . '$res = $m->invoke(null, ' . var_export($this->root, true) . ');'
            . 'fwrite(STDERR, json_encode($res, JSON_THROW_ON_ERROR));';

        $proc = proc_open([\PHP_BINARY, '-r', $code], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($proc);
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        $exit = proc_close($proc);

        self::assertSame(0, $exit, "subprocess failed: stdout={$stdout} stderr={$stderr}");
        self::assertSame(
            [
                'configPresent' => true,
                'middlewareCount' => 0,
                'middleware' => ['hasCsrf' => false, 'hasRequestScope' => false, 'hasTelemetry' => false, 'hasRateLimit' => false],
                'exposedCount' => 0,
                'exposedAll' => false,
                'openapi' => false,
                'warnings' => [],
            ],
            json_decode($stderr, true, 512, \JSON_THROW_ON_ERROR),
        );
    }

    public function testBoundedWindowPlacesCompactSectionsAheadOfCapabilitiesInsideFirst8000Bytes(): void
    {
        $answer = $this->booted()->houseContext();
        $json = json_encode($answer, \JSON_THROW_ON_ERROR);

        $capPos = strpos($json, '"capabilities":');
        self::assertIsInt($capPos);
        foreach (['"surfaces":', '"skills":', '"components":', '"http":', '"conventions":'] as $section) {
            $pos = strpos($json, $section);
            self::assertIsInt($pos, "Missing {$section}");
            self::assertLessThan($capPos, $pos, "{$section} must appear ahead of capabilities");
            self::assertLessThan(8000, $pos, "{$section} must fit inside the first 8,000 bytes");
        }
        $conventionsPos = strpos($json, '"conventions":');
        self::assertIsInt($conventionsPos);
        self::assertLessThan(5000, $conventionsPos, 'conventions must remain well under 5,000 bytes');
        self::assertLessThan(8000, $capPos, 'capabilities opening (hint + available) should begin within the first 8,000 bytes');
    }

    /** H-GATE-1: an app with no kernel says so instead of assembling a plausible house. */
    /**
     * A house that declares no storage persists all the same, and the answer says where (greenhouse evidence/1109):
     * `driver: null` sent a resident to read `config/app.php` for what the house already knew.
     */
    public function testAHouseThatDeclaresNoStorageSaysWhereItPersistsAnyway(): void
    {
        $answer = $this->booted(declaresStorage: false)->houseContext();

        self::assertSame(['driver' => 'file', 'where' => 'var/<table>.json', 'source' => 'default', 'configuration_required' => false], $answer['storage']);
    }

    public function testTheContractSaysTheStorageAnswerIsTheEffectiveOne(): void
    {
        $operation = null;
        foreach ($this->booted()->operations() as $candidate) {
            if ($candidate->name === 'house:context') {
                $operation = $candidate;
            }
        }
        self::assertNotNull($operation);
        $described = $operation->outputSchema['properties']['storage']['description'] ?? '';

        self::assertStringContainsString('effective', $described);
        self::assertStringContainsString('configuration_required', $described);
        self::assertStringContainsString('never credentials', $described);
    }

    public function testWithoutAKernelItFailsClosedInWords(): void
    {
        $answer = (new AgentOperations(new DIContainer()))->houseContext();

        self::assertFalse($answer['ok']);
        self::assertStringContainsString('no kernel', (string) $answer['error']);
    }

    /** The operation is declared beside its siblings with the same read-only profile they carry. */
    public function testTheOperationDeclaresTheReadOnlyIdiomOfItsSiblings(): void
    {
        $declared = null;
        foreach ($this->booted()->operations() as $operation) {
            if ($operation->name === 'house:context') {
                $declared = $operation;
            }
        }

        self::assertInstanceOf(Operation::class, $declared);
        self::assertFalse($declared->mutating);
        self::assertNotNull($declared->effects);
        self::assertSame('none', $declared->effects->toArray()['mutation']);
        self::assertSame('none', $declared->effects->toArray()['externality']);
        self::assertSame('not_applicable', $declared->effects->toArray()['reversibility']);
        self::assertSame('read', $declared->effects->toArray()['authority']);
        self::assertNull($declared->effects->toArray()['rollback_contract'], 'a read names no inverse: the AXIS says it now');
        self::assertSame(['cli', 'tui', 'mcp'], $declared->surfaces);
        self::assertSame([], $declared->preconditions, 'it demands nothing to be asked');
        self::assertNotNull($declared->observableEvidence);
    }
}

/** The capability the fixture plugin provides — an id the plugins section must carry verbatim. */
interface HouseContextCapability
{
}

/** A booted plugin with metadata, a capability, and two bound routes — the sections' one fixture. */
#[PluginMetadata(
    version: '1.0.0',
    author: 'Milpa App Runtime Tests',
    site: 'https://example.test',
    name: 'HouseContextRoutedPlugin',
    type: 'Service',
    provides: [HouseContextCapability::class],
)]
final class HouseContextRoutedPlugin implements PluginInterface, RouteProviderInterface
{
    public function __construct(private readonly DIContainerInterface $container)
    {
    }

    public function boot(): void
    {
    }

    public function install(): void
    {
    }

    public function uninstall(): void
    {
    }

    public function enable(): void
    {
    }

    public function disable(): void
    {
    }

    /** @return list<Route> */
    public function routes(): array
    {
        return [
            new Route(path: '/context', methods: HttpMethod::GET, handler: HandlerReference::action(self::class)),
            new Route(path: '/context/{id}', methods: HttpMethod::GET, handler: HandlerReference::action(self::class)),
        ];
    }
}
