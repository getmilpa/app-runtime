<?php

/**
 * This file is part of milpa/app-runtime — the runtime an app composes to expose its operations.
 *
 * (c) Rodrigo Vicente - TeamX Agency — https://teamx.agency <hola@teamx.agency>
 *
 * @license Apache-2.0
 *
 * @link    https://github.com/getmilpa/app-runtime
 */

declare(strict_types=1);

namespace Milpa\AppRuntime\Tests\Operations;

use Milpa\AppRuntime\Operations\HttpExposureOperations;
use Milpa\AppRuntime\Support\BootProbe;
use Milpa\AppRuntime\Tests\Fixtures\LedgerHttpOperations;
use Milpa\AppRuntime\Tests\Fixtures\TinyHouse;
use Milpa\Container\DIContainer;
use Milpa\Plugin\Contracts\BootWitnessInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The three writers of `config/http.php` asked the container for a boot witness that no house registers,
 * and wrote without one. A signed call answered ok and left a house that neither served nor ran the
 * command that would undo it. These tests use a real house on disk and the real witness.
 */
final class HttpExposureNeverBreaksTheHouseTest extends TestCase
{
    /** Refuses to boot when `ledger:close` is exposed, or when a house that needs `ledger:status` hides it. */
    private const HTTP_PLUGIN = <<<'PHP'
        <?php
        declare(strict_types=1);
        namespace App\Plugins\OperationsHttp;
        use Milpa\OpenApi\OpenApiSourceInterface;
        #[\Milpa\Attributes\PluginMetadata(version: "0.1.0", author: "t", site: "https://example.com", name: "OperationsHttp", type: "Web")]
        final class OperationsHttp implements \Milpa\Interfaces\Plugin\PluginInterface, \Milpa\Runtime\Http\RouteProviderInterface
        {
            public function __construct(private readonly \Milpa\Interfaces\Di\DIContainerInterface $container) {}
            public function boot(): void {}
            public function install(): void {}
            public function uninstall(): void {}
            public function enable(): void {}
            public function disable(): void {}
            public function routes(): array
            {
                $root = \dirname(__DIR__, 3);
                $http = require $root . '/config/http.php';
                if (\in_array('ledger:close', $http['expose'], true)) {
                    throw new \RuntimeException('ledger:close cannot be served.');
                }
                if (is_file($root . '/config/needs-status') && !\in_array('ledger:status', $http['expose'], true)) {
                    throw new \RuntimeException('ledger:status must be served.');
                }
                if ($http['openapi'] !== false && !$this->container->has(OpenApiSourceInterface::class)) {
                    throw new \RuntimeException('No OpenAPI source is registered.');
                }

                $paths = [...$http['expose'], ...($http['openapi'] === false ? [] : ['openapi'])];

                return array_map(static fn (string $name): \Milpa\Http\Routing\Route => new \Milpa\Http\Routing\Route('/' . strtr($name, ':', '/'), \Milpa\Http\HttpMethod::GET, $name), $paths);
            }
        }
        PHP;

    private string $root;

    protected function setUp(): void
    {
        $this->root = TinyHouse::create('LateSource');
        mkdir($this->root . '/src/Plugins/OperationsHttp', 0o777, true);
        file_put_contents($this->root . '/src/Plugins/OperationsHttp/OperationsHttp.php', self::HTTP_PLUGIN);
        TinyHouse::register($this->root, 'OperationsHttp');
        file_put_contents($this->root . '/config/operations.php', '<?php return [\\' . LedgerHttpOperations::class . '::class];');
        $this->http("['ledger:status']", 'false');
    }

    protected function tearDown(): void
    {
        TinyHouse::remove($this->root);
    }

    /** @return iterable<string, array{string, array<string, mixed>, string}> */
    public static function changesThatBreakTheBoot(): iterable
    {
        yield 'http:openapi' => ['http:openapi', [], 'OpenApiSourceInterface'];
        yield 'http:expose' => ['http:expose', ['operation' => 'ledger:close'], 'ledger:close cannot be served'];
        yield 'http:unexpose' => ['http:unexpose', ['operation' => 'ledger:status'], 'ledger:status must be served'];
    }

    /** @param array<string, mixed> $input */
    #[DataProvider('changesThatBreakTheBoot')]
    public function testAChangeThatWouldBreakTheBootIsRefusedAndTheHouseKeepsBooting(string $operation, array $input, string $why): void
    {
        // Each house boots as it is. The plugin that boots after the routes binds its own OpenAPI source.
        touch($this->root . '/config/needs-status');
        $this->registerALateSource();
        self::assertNull((new BootProbe())->whyNot($this->root));
        $before = $this->bytes();

        $result = $this->call($operation, $input);

        self::assertFalse($result['ok'], json_encode($result) ?: '');
        self::assertStringContainsString($why, $result['reason']);
        self::assertStringContainsString('Nothing was written', $result['error']);
        self::assertSame(['config/http.php'], $result['unwritten']);
        self::assertSame($before, $this->bytes());
        self::assertNull((new BootProbe())->whyNot($this->root));
    }

    /** @return iterable<string, array{string, array<string, mixed>, list<string>, string|false}> */
    public static function changesThatBoot(): iterable
    {
        yield 'mount' => ['http:openapi', [], ['ledger:status'], '/openapi.json'];
        yield 'unexpose' => ['http:unexpose', ['operation' => 'ledger:status'], [], false];
    }

    /**
     * @param array<string, mixed> $input
     * @param list<string>         $expose
     */
    #[DataProvider('changesThatBoot')]
    public function testAChangeThatBootsIsWrittenAndSaysTheHouseBoots(string $operation, array $input, array $expose, string|false $openapi): void
    {
        $result = $this->call($operation, $input);

        self::assertTrue($result['ok'], json_encode($result) ?: '');
        self::assertTrue($result['house_boots']);
        self::assertSame(['expose' => $expose, 'openapi' => $openapi], require $this->root . '/config/http.php');
        // The route that a removal takes away is not a route lost for lack of a secret.
        self::assertArrayNotHasKey('mounted_less_without_their_secret', $result);
    }

    /** @return iterable<string, array{string, array<string, mixed>, array<string, mixed>}> */
    public static function changesToPreview(): iterable
    {
        yield 'mount' => ['http:openapi', [], ['would_mount' => '/openapi.json']];
        yield 'mount elsewhere' => ['http:openapi', ['path' => '/docs.json'], ['would_mount' => '/docs.json']];
        yield 'unexpose' => ['http:unexpose', ['operation' => 'ledger:status'], ['would_expose' => []]];
        yield 'expose' => ['http:expose', ['operation' => 'ledger:late'], ['would_expose' => ['ledger:status', 'ledger:late']]];
        yield 'batch expose' => ['http:expose', ['operations' => ['ledger:late']], ['operations' => ['ledger:late'], 'would_expose' => ['ledger:status', 'ledger:late']]];
        yield 'batch unexpose' => ['http:unexpose', ['operations' => ['ledger:status']], ['operations' => ['ledger:status'], 'would_expose' => []]];
    }

    /**
     * The lines a preview names are the lines the same call then writes, and until then not a byte moves.
     *
     * @param array<string, mixed> $input
     * @param array<string, mixed> $holds
     */
    #[DataProvider('changesToPreview')]
    public function testADryRunNamesTheExactChangeAndWritesNothing(string $operation, array $input, array $holds): void
    {
        $before = $this->bytes();
        $modified = filemtime($this->root . '/config/http.php');

        $preview = $this->call($operation, $input + ['dry_run' => true]);

        self::assertTrue($preview['ok'], json_encode($preview) ?: '');
        self::assertTrue($preview['dry_run']);
        self::assertTrue($preview['would_boot'], 'a copy of the house booted with it');
        self::assertSame($holds, array_intersect_key($preview, $holds));
        self::assertArrayNotHasKey('exposed', $preview, 'nothing is exposed yet, and the answer does not say so');
        self::assertSame($before, $this->bytes());
        clearstatcache();
        self::assertSame($modified, filemtime($this->root . '/config/http.php'));

        self::assertTrue($this->call($operation, $input + ['dry_run' => false])['ok']);
        ['line' => $line, 'removes' => $removes, 'adds' => $adds] = $preview['would_write']['config/http.php'];
        $lines = explode("\n", $before);
        self::assertSame($removes, array_splice($lines, $line - 1, \count($removes), $adds));
        self::assertSame($this->bytes(), implode("\n", $lines));
        self::assertNotSame($before, $this->bytes());
    }

    /** @param array<string, mixed> $input */
    #[DataProvider('changesThatBreakTheBoot')]
    public function testADryRunOfAChangeThatWouldBreakTheBootIsRefusedLikeTheChange(string $operation, array $input, string $why): void
    {
        touch($this->root . '/config/needs-status');
        $this->registerALateSource();
        $before = $this->bytes();

        $preview = $this->call($operation, $input + ['dry_run' => true]);

        self::assertFalse($preview['ok'], json_encode($preview) ?: '');
        self::assertStringContainsString($why, $preview['reason']);
        self::assertSame($preview, $this->call($operation, $input));
        self::assertSame($before, $this->bytes());
    }

    public function testAWitnessRegisteredByTheHostIsAskedAboutAPreviewAndIsGivenNothingToWrite(): void
    {
        $container = new DIContainer();
        $container->registerService(BootWitnessInterface::class, $witness = new class () implements BootWitnessInterface {
            /** @var list<string> */
            public array $asked = [];

            public function writeIfItBoots(array $writes, callable $commit, bool $recovery = false, array $deletes = []): array
            {
                $this->asked = array_keys($writes);
                $commit();

                return ['refused' => null, 'said' => ['judged_by' => 'host']];
            }
        });
        $before = $this->bytes();

        $preview = $this->call('http:unexpose', ['operation' => 'ledger:status', 'dry_run' => true], $container);

        self::assertSame([true, 'host', ['config/http.php']], [$preview['ok'], $preview['judged_by'], $witness->asked]);
        self::assertSame($before, $this->bytes());
    }

    /** @param array<string, mixed> $input */
    #[DataProvider('changesOnABrokenHouse')]
    public function testADryRunOnABrokenHouseSaysWhatTheChangeWouldAndWritesNothing(string $operation, array $input, bool $written): void
    {
        $this->http("['ledger:status']", "'/openapi.json'");
        TinyHouse::plugin($this->root, 'Broken');
        file_put_contents($this->root . '/src/Plugins/Broken/Broken.php', TinyHouse::pluginSource('Broken', broken: true));
        TinyHouse::register($this->root, 'OperationsHttp', 'Broken');
        $before = $this->bytes();

        $preview = $this->call($operation, $input + ['dry_run' => true]);

        self::assertSame($written, $preview['ok'], json_encode($preview) ?: '');
        self::assertSame($written, isset($preview['would_write'], $preview['still_broken']));
        self::assertArrayNotHasKey('would_boot', $preview);
        self::assertSame($before, $this->bytes());
    }

    public function testAWitnessRegisteredByTheHostDecidesInsteadOfTheDefault(): void
    {
        $witness = new class () implements BootWitnessInterface {
            /** @var list<array<string, string>> */
            public array $asked = [];

            public function writeIfItBoots(array $writes, callable $commit, bool $recovery = false, array $deletes = []): array
            {
                $this->asked[] = $writes;
                $commit();

                return ['refused' => null, 'said' => ['judged_by' => 'host', 'mounted_less_without_their_secret' => ['Other']]];
            }
        };
        $container = new DIContainer();
        $container->registerService(BootWitnessInterface::class, $witness);

        // The default would refuse this one, so a written file proves who decided.
        $result = $this->call('http:expose', ['operation' => 'ledger:close'], $container);

        self::assertTrue($result['ok']);
        self::assertSame('host', $result['judged_by']);
        self::assertSame(['Other'], $result['mounted_less_without_their_secret']);
        self::assertSame([['config/http.php' => $this->bytes()]], $witness->asked);
    }

    /** @return iterable<string, array{string, array<string, mixed>, bool}> */
    public static function changesOnABrokenHouse(): iterable
    {
        yield 'unmount' => ['http:openapi', ['enabled' => false], true];
        yield 'unexpose' => ['http:unexpose', ['operation' => 'ledger:status'], true];
        yield 'mount elsewhere' => ['http:openapi', ['path' => '/docs.json'], false];
        yield 'expose' => ['http:expose', ['operation' => 'ledger:close'], false];
    }

    /** @param array<string, mixed> $input */
    #[DataProvider('changesOnABrokenHouse')]
    public function testAHouseThatIsAlreadyBrokenCanStillCloseItsHttpSurfaceButNotWidenIt(string $operation, array $input, bool $written): void
    {
        $this->http("['ledger:status']", "'/openapi.json'");
        TinyHouse::plugin($this->root, 'Broken');
        file_put_contents($this->root . '/src/Plugins/Broken/Broken.php', TinyHouse::pluginSource('Broken', broken: true));
        TinyHouse::register($this->root, 'OperationsHttp', 'Broken');
        $before = $this->bytes();

        $result = $this->call($operation, $input);

        self::assertSame($written, $result['ok'], json_encode($result) ?: '');
        self::assertSame($written, $before !== $this->bytes());
        self::assertFalse($result['house_boots']);
        self::assertSame($written, isset($result['still_broken']));
    }

    /**
     * @param array<string, mixed> $input
     *
     * @return array<string, mixed>
     */
    private function call(string $name, array $input, ?DIContainer $container = null): array
    {
        foreach ((new HttpExposureOperations($container ?? new DIContainer(), $this->root))->operations() as $operation) {
            if ($operation->name === $name) {
                return ($operation->handler)($input);
            }
        }
        self::fail("Operation {$name} not found.");
    }

    private function registerALateSource(): void
    {
        $source = str_replace(
            'public function boot(): void {}',
            'public function boot(): void { $this->container->registerService(\Milpa\OpenApi\OpenApiSourceInterface::class, new \Milpa\AppRuntime\Tests\Fixtures\EmptyOpenApiSource()); }',
            TinyHouse::pluginSource('LateSource'),
            $count,
        );
        self::assertSame(1, $count);
        file_put_contents($this->root . '/src/Plugins/LateSource/LateSource.php', $source);
        TinyHouse::register($this->root, 'OperationsHttp', 'LateSource');
    }

    private function http(string $expose, string $openapi): void
    {
        file_put_contents($this->root . '/config/http.php', "<?php\n\nreturn [\n    'expose' => {$expose},\n    'openapi' => {$openapi},\n];\n");
    }

    private function bytes(): string
    {
        return (string) file_get_contents($this->root . '/config/http.php');
    }
}
