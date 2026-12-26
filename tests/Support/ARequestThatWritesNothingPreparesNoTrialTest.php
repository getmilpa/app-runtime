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

namespace Milpa\AppRuntime\Tests\Support;

use Milpa\AppRuntime\Agent\TrialRunner;
use Milpa\AppRuntime\Support\BootProbe;
use Milpa\AppRuntime\Support\HouseBootWitness;
use Milpa\AppRuntime\Support\HouseOpenApiSource;
use Milpa\AppRuntime\Support\PhpBinary;
use Milpa\AppRuntime\Tests\Fixtures\EmptyOpenApiSource;
use Milpa\AppRuntime\Tests\Fixtures\TinyHouse;
use Milpa\Plugin\Operations\PluginManagementPlugin;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A GET that only reads pays for nothing that belongs to a write (greenhouse evidence/1325, 1326).
 *
 * Every entry point builds the plugin operations, and with them the witness of their writes. The witness used to
 * look for the PHP of a child process on each of those requests, for a trial none of them ran. Each case runs in a
 * process of its own, because which classes a request loaded cannot be read where the suite already loaded them.
 */
final class ARequestThatWritesNothingPreparesNoTrialTest extends TestCase
{
    /** What the witness needs only once it is asked something. */
    private const TRIAL = [BootProbe::class, TrialRunner::class, PhpBinary::class];

    private string $root;

    protected function setUp(): void
    {
        $this->root = TinyHouse::create('Front', 'Good');
        file_put_contents($this->root . '/src/Plugins/Front/Front.php', <<<'PHP'
            <?php
            declare(strict_types=1);
            namespace App\Plugins\Front;
            #[\Milpa\Attributes\PluginMetadata(version: '0.1.0', author: 't', site: 'https://example.com', name: 'OperationsHttp', type: 'Web')]
            final class Front implements \Milpa\Interfaces\Plugin\PluginInterface, \Milpa\Runtime\Http\RouteProviderInterface
            {
                public function __construct(private readonly \Milpa\Interfaces\Di\DIContainerInterface $container) {}
                public function boot(): void { $this->container->registerService(self::class, $this); }
                public function install(): void {}
                public function uninstall(): void {}
                public function enable(): void {}
                public function disable(): void {}
                public function hello(): \Nyholm\Psr7\Response { return new \Nyholm\Psr7\Response(200, [], 'hello'); }
                public function document(): \Nyholm\Psr7\Response
                {
                    $source = $this->container->get(\Milpa\OpenApi\OpenApiSourceInterface::class);

                    return new \Nyholm\Psr7\Response(200, [], implode(',', array_column($source->operations(), 'name')));
                }
                public function routes(): array
                {
                    $file = \dirname(__DIR__, 3) . '/config/http.php';
                    $http = is_file($file) ? require $file : [];
                    $routes = [\Milpa\Http\Routing\Route::get('/', [self::class, 'hello'])];
                    if (($http['openapi'] ?? false) !== false) {
                        if (!$this->container->has('Milpa\OpenApi\OpenApiSourceInterface')) {
                            throw new \RuntimeException('No OpenAPI source is registered.');
                        }
                        $routes[] = \Milpa\Http\Routing\Route::get($http['openapi'], [self::class, 'document']);
                    }

                    return $routes;
                }
            }
            PHP);
        $this->declares(PluginManagementPlugin::class, 'App\Plugins\Front\Front');
    }

    protected function tearDown(): void
    {
        TinyHouse::remove($this->root);
    }

    private function declares(string ...$plugins): void
    {
        file_put_contents($this->root . '/config/plugins.php', "<?php\n\ndeclare(strict_types=1);\n\nreturn [\n    " . implode("::class,\n    ", $plugins) . "::class,\n];\n");
    }

    /** @return array<string, mixed> what the fresh process said */
    private function request(string ...$steps): array
    {
        $command = [\PHP_BINARY, \dirname(__DIR__) . '/Fixtures/fresh-request-runner.php', $this->root, ...$steps];
        exec(implode(' ', array_map(escapeshellarg(...), $command)) . ' 2>&1', $lines, $exit);
        $said = json_decode((string) end($lines), true);
        self::assertIsArray($said, implode("\n", $lines));
        self::assertSame(0, $exit);

        return $said;
    }

    public function testAReadLoadsNothingOfATrial(): void
    {
        $said = $this->request();

        self::assertSame([200, 'hello'], $said['get'] ?? $said);
        self::assertSame([], $said['after_get']);
    }

    /** The control of the case above: the same process, asked to write, loads all three and the instrument sees them. */
    public function testTheFirstWriteOfTheProcessIsWitnessedAsAlways(): void
    {
        $before = file_get_contents($this->root . '/config/plugins.php');
        mkdir($this->root . '/src/Plugins/Bad');
        file_put_contents($this->root . '/src/Plugins/Bad/Bad.php', TinyHouse::pluginSource('Bad', broken: true));

        $said = $this->request('register:Bad');

        self::assertSame([], $said['after_get'] ?? $said);
        self::assertSame(self::TRIAL, $said['at_the_end']);
        self::assertFalse($said['steps'][0]['ok']);
        self::assertStringContainsString('abstract method', $said['steps'][0]['reason'], 'a fresh PHP process booted the copy and said why not');
        self::assertSame(['config/plugins.php'], $said['steps'][0]['unwritten']);
        self::assertSame($before, file_get_contents($this->root . '/config/plugins.php'));

        $good = $this->request('register:Good');
        self::assertTrue($good['steps'][0]['ok'], (string) json_encode($good));
        self::assertTrue($good['steps'][0]['house_boots']);
        self::assertStringContainsString('Good::class', (string) file_get_contents($this->root . '/config/plugins.php'));
    }

    public function testAProbeThatCouldNotBePreparedWritesNothingAndTheNextWriteAsksAgain(): void
    {
        $said = $this->request('probe-fails-once', 'register:Good', 'register:Good', 'register:Good');

        self::assertSame(['threw' => 'vendor/ is being replaced'], $said['steps'][0] ?? $said);
        self::assertTrue($said['steps'][1]['ok'], (string) json_encode($said));
        self::assertNotSame('already declared — nothing to do', $said['steps'][1]['hint'] ?? null, 'the first attempt left the list as it was, so the second one is the write');
        self::assertSame('already declared — nothing to do', $said['steps'][2]['hint'], 'the control: this is what it would have said');
        self::assertTrue($said['steps'][1]['house_boots']);
    }

    /** One process serves many houses and many requests: what one witness prepared is not what another one uses. */
    public function testAWitnessKeepsItsOwnProbe(): void
    {
        $deaf = new HouseBootWitness($this->root, new BootProbe(php: ''));
        $other = TinyHouse::create('Good');
        try {
            $write = static fn (HouseBootWitness $witness, string $root): array => $witness->writeIfItBoots(
                ['config/plugins.php' => TinyHouse::pluginsFile('Good')],
                static fn () => TinyHouse::register($root, 'Good'),
            );
            $first = new HouseBootWitness($other);
            self::assertTrue($write($first, $other)['said']['house_boots']);
            $asked = new \ReflectionMethod(HouseBootWitness::class, 'probe');
            self::assertSame($asked->invoke($first), $asked->invoke($first), 'what it prepared is kept: the next write does not look for PHP again');

            $refused = $write($deaf, $this->root);
            self::assertStringContainsString('no PHP', (string) $refused['refused'], 'the probe given is the one asked, before and after another witness prepared its own');
            self::assertSame(['config/plugins.php'], $refused['said']['unwritten']);

            self::assertTrue($write($first, $other)['said']['house_boots'], 'and the same witness, in a later request, still answers for its own house');
            self::assertTrue($write(new HouseBootWitness($this->root), $this->root)['said']['house_boots'], 'a refusal of one request does not outlive it');
        } finally {
            TinyHouse::remove($other);
        }
    }

    /** @return iterable<string, array{list<string>, string, bool}> steps, `config/http.php`, whether a default is waited for */
    public static function housesWithoutAMount(): iterable
    {
        yield 'no milpa/openapi, nothing said' => [['no-openapi'], '[]', false];
        yield 'no milpa/openapi, switched off' => [['no-openapi'], "['openapi' => false]", false];
        yield 'milpa/openapi, switched off' => [[], "['openapi' => false]", true];
    }

    /** @param list<string> $steps */
    #[DataProvider('housesWithoutAMount')]
    public function testAHouseListensForTheDocumentOnlyWhenThePackageIsInstalled(array $steps, string $http, bool $listens): void
    {
        file_put_contents($this->root . '/config/http.php', '<?php return ' . $http . ';');

        $said = $this->request(...$steps);

        self::assertSame([200, 'hello'], $said['get'] ?? $said);
        self::assertSame($listens, $said['listens']);
        self::assertSame($listens ? HouseOpenApiSource::class : null, $said['source']);
    }

    /** What the listener is for: the route asks for the source before the boot ends, and nobody else registered it (evidence/1324). */
    public function testAMountedDocumentIsServedEmptyAndWithOperations(): void
    {
        file_put_contents($this->root . '/config/http.php', "<?php return ['expose' => [], 'openapi' => '/openapi.json'];");
        self::assertSame([200, ''], $this->request('openapi')['document']);

        file_put_contents($this->root . '/config/http.php', "<?php return ['expose' => ['plugins.list'], 'openapi' => '/openapi.json'];");
        self::assertSame([200, 'plugins.list'], $this->request('openapi')['document']);
    }

    public function testAMountWithoutThePackageStillRefusesToBoot(): void
    {
        file_put_contents($this->root . '/config/http.php', "<?php return ['openapi' => '/openapi.json'];");

        self::assertSame('No OpenAPI source is registered.', $this->request('no-openapi')['did_not_boot'] ?? null);
    }

    public function testASourceOfTheHouseIsTheOneServed(): void
    {
        file_put_contents($this->root . '/config/http.php', "<?php return ['expose' => ['plugins.list'], 'openapi' => '/openapi.json'];");
        $boot = (string) file_get_contents($this->root . '/config/boot.php');
        file_put_contents($this->root . '/config/boot.php', str_replace('return [', '$c->registerService(\Milpa\OpenApi\OpenApiSourceInterface::class, new \\' . EmptyOpenApiSource::class . '()); return [', $boot));

        $said = $this->request('openapi');

        self::assertSame(EmptyOpenApiSource::class, $said['source'] ?? $said);
        self::assertSame([200, ''], $said['document']);
    }

    /** The witness boots the copy through the same defaults, so a mount it lets through is one the house serves. */
    public function testTheWitnessLetsAMountInAndTheHouseServesIt(): void
    {
        $http = "<?php return ['expose' => ['plugins.list'], 'openapi' => '/openapi.json'];";

        $boot = (new HouseBootWitness($this->root))->writeIfItBoots(['config/http.php' => $http], fn () => file_put_contents($this->root . '/config/http.php', $http));

        self::assertNull($boot['refused']);
        self::assertTrue($boot['said']['house_boots']);
        self::assertSame([200, 'plugins.list'], $this->request('openapi')['document']);
    }
}
