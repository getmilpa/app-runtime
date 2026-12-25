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

namespace Milpa\AppRuntime\Tests\Operations\Agent;

use Milpa\AppRuntime\Operations\Agent\HouseServer;
use Milpa\AppRuntime\Tests\Fixtures\AgentHouse;
use Milpa\AppRuntime\Tests\Fixtures\AgentToolsPlugin;
use Milpa\AppRuntime\Web\PasskeyPlugin;
use PHPUnit\Framework\TestCase;

/**
 * How `coa serve` becomes the server, without ever becoming it here.
 */
final class HouseServerTest extends TestCase
{
    /** @var list<AgentHouse> */
    private array $houses = [];

    protected function tearDown(): void
    {
        foreach ($this->houses as $house) {
            $house->demolish();
        }
    }

    private string $cwd = '';
    private string|false $inherited = false;

    protected function setUp(): void
    {
        $this->cwd = (string) getcwd();
        $this->inherited = getenv(HouseServer::WORKERS_ENV);
        putenv(HouseServer::WORKERS_ENV);
    }

    public function testItHandsItsProcessToTheServerFromTheRootOfTheApp(): void
    {
        $house = $this->house(files: ['public/index.php' => '<?php', 'public/router.php' => '<?php']);
        $binary = $from = null;
        $given = $inherited = [];
        [$said, $printed] = $this->serve($house, ['port' => 8099, 'workers' => 3], static function (string $php, array $arguments, array $env) use (&$binary, &$given, &$inherited, &$from): bool {
            [$binary, $given, $inherited, $from] = [$php, $arguments, $env, getcwd()];

            return false;
        });

        self::assertSame(\PHP_BINARY, $binary);
        self::assertContains('public/router.php', $given);
        self::assertSame('3', $inherited[HouseServer::WORKERS_ENV] ?? null);
        self::assertSame(getenv('PATH'), $inherited['PATH'] ?? false, 'the inherited environment goes along, because an exec replaces it');
        self::assertSame(realpath($house->root), $from);
        self::assertStringContainsString('(with public/router.php), 3 workers', $printed);
        self::assertFalse($said['ok'], 'an exec only returns when it failed');
        self::assertStringStartsWith('could not start ', $said['error']);
    }

    public function testOneWorkerTakesTheVariableOutOfTheEnvironment(): void
    {
        putenv(HouseServer::WORKERS_ENV . '=6');
        $environment = null;
        [, $printed] = $this->serve($this->house(files: ['public/index.php' => '<?php']), ['workers' => 1], static function (string $php, array $arguments, array $env) use (&$environment): void {
            $environment = $env;
        });

        self::assertIsArray($environment);
        self::assertArrayNotHasKey(HouseServer::WORKERS_ENV, $environment);
        self::assertStringContainsString(', one request at a time', $printed);
    }

    public function testTheInheritedVariableCountsOnlyWhenItIsACount(): void
    {
        $house = $this->house(files: ['public/index.php' => '<?php']);
        putenv(HouseServer::WORKERS_ENV . '=5');
        self::assertSame(5, (new HouseServer($house->access()))->serve(['dry_run' => true])['workers'] ?? null);
        self::assertSame(2, (new HouseServer($house->access()))->serve(['dry_run' => true, 'workers' => "2\n"])['workers'] ?? null, 'the input wins');
        putenv(HouseServer::WORKERS_ENV);
        self::assertSame(HouseServer::WORKERS, (new HouseServer($house->access()))->serve(['dry_run' => true])['workers'] ?? null);
    }

    public function testWhatItCannotServeIsRefusedByName(): void
    {
        $ready = $this->house(files: ['public/index.php' => '<?php']);
        $refusals = [
            'no kernel' => [$this->house(kernel: false), []],
            'no public/ directory' => [$this->house(), []],
            'dry_run must be true or false' => [$ready, ['dry_run' => 'yes']],
            'workers' => [$ready, ['workers' => 0]],
        ];
        foreach ($refusals as $why => [$house, $input]) {
            $said = (new HouseServer($house->access(), static fn (): never => throw new \LogicException('nothing was to start')))->serve($input);
            self::assertFalse($said['ok']);
            self::assertStringContainsString($why, $said['error']);
        }
    }

    public function testARehearsalShowsTheOriginsTheDoorWillVouchFor(): void
    {
        $said = (new HouseServer($this->house(files: ['public/index.php' => '<?php'])->access()))->serve(['dry_run' => true, 'port' => 8123]);

        self::assertTrue($said['ok']);
        self::assertNull($said['router']);
        self::assertSame($said['passkey_origins'] !== null, str_contains($said['command'], PasskeyPlugin::SERVED_ORIGINS_ENV));
    }

    /**
     * @param array<string, mixed> $input
     *
     * @return array{array<string, mixed>, string}
     */
    private function serve(AgentHouse $house, array $input, \Closure $become): array
    {
        ob_start();
        try {
            $said = (new HouseServer($house->access(), $become))->serve($input);
        } finally {
            $printed = (string) ob_get_clean();
            chdir($this->cwd);
            putenv(HouseServer::WORKERS_ENV . ($this->inherited === false ? '' : '=' . $this->inherited));
        }

        return [$said, $printed];
    }

    /**
     * @param array<string, mixed>  $agent
     * @param array<string, string> $files
     * @param list<class-string>    $plugins
     */
    private function house(array $agent = [], array $files = [], array $plugins = [AgentToolsPlugin::class], bool $kernel = true): AgentHouse
    {
        return $this->houses[] = new AgentHouse($agent, $plugins, $files, $kernel);
    }
}
