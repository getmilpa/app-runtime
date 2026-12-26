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
use Milpa\AppRuntime\Support\CapabilityIndex;
use Milpa\AppRuntime\Support\Operations;
use Milpa\AppRuntime\Web\PasskeyPlugin;
use Milpa\Console\Rendering\JsonCliRenderer;
use Milpa\Console\Rendering\PlainTextCliRenderer;
use Milpa\Attributes\PluginMetadata;
use Milpa\Command\Operation;
use Milpa\Container\DIContainer;
use Milpa\Eventing\EventDispatcher;
use Milpa\Http\HttpMethod;
use Milpa\Http\Routing\HandlerReference;
use Milpa\Http\Routing\Route;
use Milpa\Interfaces\Di\DIContainerInterface;
use Milpa\Interfaces\Plugin\PluginInterface;
use Milpa\Runtime\Http\RouteProviderInterface;
use Milpa\Runtime\Kernel;
use Milpa\ToolRuntime\ToolRegistry;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\NullLogger;

/**
 * The first hour (greenhouse decisions/0216): a newborn app answers «and now what?» with its own voice.
 *
 * `house:start` names only commands the app offers today and its steps change as they are taken; `routes:list`
 * attributes every route to the plugin that declared it; `serve` knows the skeleton's router when it is there
 * and refuses what it cannot serve. Each falsifier carries its positive control.
 */
final class TheFirstHourTest extends TestCase
{
    private string $root;
    private string|false $priorOrigins;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/milpa-ar-first-hour-' . bin2hex(random_bytes(4));
        mkdir($this->root . '/config', 0o775, true);
        $this->declareOperations(['AgentOperations', 'CapabilityOperations', 'FoundationOperations']);
        // The runner's own environment must not choose the workers or origins these tests assert.
        $this->priorOrigins = getenv(PasskeyPlugin::SERVED_ORIGINS_ENV);
        putenv(PasskeyPlugin::SERVED_ORIGINS_ENV);
        putenv(AgentOperations::SERVE_WORKERS_ENV);
    }

    protected function tearDown(): void
    {
        putenv(PasskeyPlugin::SERVED_ORIGINS_ENV . ($this->priorOrigins === false ? '' : '=' . $this->priorOrigins));
        putenv(AgentOperations::SERVE_WORKERS_ENV);
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    #[Test]
    public function routes_list_attributes_every_route_to_the_plugin_that_declared_it(): void
    {
        $answer = $this->booted()->routesList();

        self::assertTrue($answer['ok']);
        self::assertSame(2, $answer['count']);
        self::assertSame(
            [['GET', '/first-hour/notes'], ['POST', '/first-hour/notes']],
            array_map(static fn (array $row): array => [$row['method'], $row['path']], $answer['routes']),
            'sorted by path then method, so two readers print the same order',
        );
        $get = $answer['routes'][0];
        self::assertSame(['method', 'path', 'name', 'handler', 'middleware', 'plugin'], array_keys($get));
        self::assertSame('first-hour.notes', $get['name']);
        self::assertSame('FirstHourRoutedPlugin::__invoke', $get['handler']);
        self::assertSame(['FirstHourGuard'], $get['middleware']);
        self::assertSame('FirstHourRoutedPlugin', $get['plugin'], 'the declarer, which the router itself has forgotten');
    }

    #[Test]
    public function routes_list_without_a_kernel_says_so(): void
    {
        $answer = (new AgentOperations(new DIContainer()))->routesList();

        self::assertFalse($answer['ok']);
        self::assertStringContainsString('no kernel', $answer['error']);
    }

    #[Test]
    public function house_start_names_only_commands_this_app_offers_today(): void
    {
        $operations = $this->booted();
        $answer = $operations->houseStart();

        self::assertTrue($answer['ok']);
        self::assertSame('first-hour-house', $answer['app']['name']);
        self::assertSame('unfounded', $answer['app']['foundation']);
        self::assertSame(2, $answer['routes']['count']);
        self::assertSame(['/first-hour/notes'], $answer['routes']['paths']);

        $offered = $this->offered($operations);
        self::assertNotSame([], $answer['next'], 'a newborn app always has a next step');
        foreach ($answer['next'] as $step) {
            self::assertSame(['step', 'command', 'why'], array_keys($step));
            self::assertSame(1, preg_match('#^php bin/coa ([a-z:]+)#', $step['command'], $m));
            self::assertContains($m[1] ?? '', $offered, sprintf('«%s» must be a command this app offers', $step['command']));
        }
        self::assertSame('php bin/coa serve', end($answer['next'])['command'], 'seeing it is always the last step');

        // THE STEPS FOLLOW THE HOUSE, read from a vendor this test writes: nothing switched on → see
        // what exists FIRST, then the generators, then the door; switched on → neither step, and the
        // answer does not even mention them.
        $bare = array_column($operations->houseStart($this->vendorWith([]))['next'], 'command');
        self::assertSame('php bin/coa capabilities:refresh --sign', $bare[0], 'a house that never looked cannot propose what it has not seen');
        // THE PANEL, IN THE FIRST MINUTE. It is station 2 of the ideal path, and this branch always
        // meant to propose it — it was unreachable in a newborn house only because `milpa/admin` was
        // missing from the offline floor (greenhouse decisions/0247).
        self::assertSame('php bin/coa capabilities:enable milpa/admin --sign', $bare[1], 'the panel is where a human meets the house');
        self::assertSame('php bin/coa capabilities:enable milpa/devtools --sign', $bare[2], 'then the generators');
        self::assertContains('php bin/coa capabilities:enable milpa/auth --sign', $bare);
        // EVERY TAUGHT COMMAND RUNS. A privileged one printed without `--sign` is refused the moment
        // somebody types it, which is worse than not offering it (greenhouse decisions/0241).
        self::assertRunsAsPrinted($bare);
        $vendor = $this->vendorWith([
            $this->package('milpa/devtools', 'devtools'),
            $this->package('milpa/auth', 'identity'),
        ]);
        $pending = array_column($operations->houseStart($vendor)['next'], 'command');
        self::assertContains('php bin/coa capabilities:enable milpa/auth --sign', $pending);
        self::assertNotContains('php bin/coa capabilities:enable milpa/devtools --sign', $pending);

        file_put_contents($this->root . '/config/plugins.php', '<?php return [\\' . PasskeyPlugin::class . '::class];');
        $grown = array_column($operations->houseStart($vendor)['next'], 'command');
        self::assertNotContains('php bin/coa capabilities:enable milpa/devtools --sign', $grown);
        self::assertNotContains('php bin/coa capabilities:enable milpa/auth --sign', $grown);
    }

    #[Test]
    public function house_start_tables_the_wiring_state_and_proposes_only_runnable_repairs(): void
    {
        $operations = $this->booted();
        $sql = $this->package('milpa/sql', 'sql');
        $sql['extra']['milpa']['capability']['operations'] = ['Milpa\\Sql\\Operations\\DbOperations'];
        $vendor = $this->vendorWith([$sql, $this->package('milpa/core', 'core')]);
        CapabilityIndex::write(['capabilities' => [
            'milpa/sql' => ['id' => 'published', 'wired' => true],
            'example/extra' => ['id' => 'extra', 'title' => 'Extra'],
        ]], '2026-01-01T00:00:00Z', $this->root);

        $answer = $operations->houseStart($vendor);
        self::assertContains('example/extra', array_column($answer['capabilities']['available'], 'package'));
        self::assertNotContains('php bin/coa capabilities:refresh --sign', array_column($answer['next'], 'command'));
        $command = 'php bin/coa capabilities:enable milpa/sql --sign';
        $repairs = array_values(array_filter($answer['next'], static fn (array $step): bool => $step['command'] === $command));
        self::assertCount(1, $repairs);
        self::assertStringContainsString('without running Composer', $repairs[0]['why']);

        $json = json_decode((new JsonCliRenderer())->present($answer)[0], true, flags: \JSON_THROW_ON_ERROR);
        self::assertSame([
            ['capability' => 'core', 'package' => 'milpa/core', 'wired' => true],
            ['capability' => 'sql', 'package' => 'milpa/sql', 'wired' => false],
        ], $json['result']['capabilities']['installed']);
        $text = implode("\n", (new PlainTextCliRenderer())->present($answer));
        self::assertMatchesRegularExpression('/installed:\n +capability +package +wired\n +core +milpa\/core +yes\n +sql +milpa\/sql +no\n +available:/', $text);
        self::assertStringContainsString($command, $text);

        $schemas = array_column($operations->operations(), 'outputSchema', 'name');
        $schema = $schemas['house:start']['properties'] ?? self::fail('Missing house:start schema');
        foreach (['installed', 'available'] as $key) {
            $items = $schema['capabilities']['properties'][$key]['items'];
            self::assertSame(array_keys($answer['capabilities'][$key][0]), array_keys($items['properties']));
            self::assertSame(array_keys($items['properties']), $items['required']);
        }
        self::assertSame('boolean', $schema['capabilities']['properties']['installed']['items']['properties']['wired']['type']);
        self::assertSame(array_keys($repairs[0]), array_keys($schema['next']['items']['properties']));

        $this->declareOperations(['AgentOperations']);
        $limited = $operations->houseStart($vendor);
        self::assertSame($answer['capabilities']['installed'], $limited['capabilities']['installed']);
        self::assertNotContains($command, array_column($limited['next'], 'command'));
    }

    #[Test]
    public function house_start_recommends_a_recipe_only_when_the_app_can_apply_one(): void
    {
        mkdir($this->root . '/recipes');
        file_put_contents($this->root . '/recipes/notes.json', '{}');

        $commands = array_column($this->booted()->houseStart()['next'], 'command');
        $apply = 'php bin/coa recipe:apply --recipe=notes --sign';
        // With the two fields the rite requires. Left as they are, they are refused as a placeholder, before a write.
        $found = 'php bin/coa foundation:found --domain="…" --objective="…" --sign';
        self::assertNotContains($apply, $commands, 'a recipe on disk is not a step when recipe:apply is not offered');
        self::assertContains($found, $commands, 'an unfounded app without a recipe to apply is told to found itself');
        self::assertRunsAsPrinted($commands);

        // POSITIVE CONTROL: the same recipe, now with recipe:apply offered AND the governed runtime switched on —
        // the step appears and displaces the founding one.
        $this->declareOperations(['AgentOperations', 'CapabilityOperations', 'FoundationOperations', 'RecipeOperations']);
        $grown = $this->vendorWith([$this->package('milpa/agent', 'agent')]);
        $commands = array_column($this->booted()->houseStart($grown)['next'], 'command');
        self::assertContains($apply, $commands);
        self::assertNotContains($found, $commands);
        self::assertRunsAsPrinted($commands);

        // Without the session store the recipe would refuse (measured on cattle, evidence/0562), so the house
        // names milpa/agent first and the recipe not yet. The gate is milpa/tool-runtime's (decisions/0225):
        // the model gateway is NOT asked for — a door a human opens needs no model on the other side.
        $bare = array_column($this->booted()->houseStart($this->vendorWith([]))['next'], 'command');
        self::assertNotContains($apply, $bare);
        self::assertContains('php bin/coa capabilities:enable milpa/agent --sign', $bare);
        self::assertNotContains('php bin/coa capabilities:enable milpa/ai-gateway', $bare, 'the door does not need the model gateway');
    }

    /**
     * Every step but the server changes this house, so every line but that one is printed signed.
     *
     * @param list<string> $commands
     */
    private static function assertRunsAsPrinted(array $commands): void
    {
        foreach (array_diff($commands, ['php bin/coa serve']) as $command) {
            self::assertStringEndsWith(' --sign', $command, sprintf('«%s» would be refused as printed', $command));
        }
    }

    #[Test]
    public function house_start_offers_serve_only_when_the_app_offers_it(): void
    {
        $commands = array_column($this->booted()->houseStart()['next'], 'command');
        self::assertContains('php bin/coa serve', $commands);

        // POSITIVE CONTROL: an app whose catalogue holds no `serve` (no AgentOperations) is not told to serve —
        // the steps are read from the catalogue, not written by hand.
        $this->declareOperations(['CapabilityOperations', 'FoundationOperations']);
        $commands = array_column($this->booted()->houseStart()['next'], 'command');
        self::assertNotContains('php bin/coa serve', $commands);
    }

    /**
     * The port and the workers keep what `$` accepted (greenhouse decisions/0624): the built-in server honours "4\n" as
     * 4, so a count with one final newline is that count, given or inherited — and two newlines are not.
     */
    #[Test]
    public function a_count_with_one_final_newline_is_that_count_given_or_inherited(): void
    {
        $operations = $this->booted();
        mkdir($this->root . '/public');

        $answer = $operations->serve(['dry_run' => true, 'port' => "8731\n", 'workers' => "4\n"]);
        self::assertTrue($answer['ok'] ?? null, (string) ($answer['error'] ?? ''));
        self::assertStringStartsWith('PHP_CLI_SERVER_WORKERS=4 ', $answer['command']);
        self::assertStringContainsString(' -S 127.0.0.1:8731 ', $answer['command']);

        $previous = getenv(AgentOperations::SERVE_WORKERS_ENV);
        putenv(AgentOperations::SERVE_WORKERS_ENV . "=4\n");
        try {
            $answer = $operations->serve(['dry_run' => true]);
            self::assertTrue($answer['ok'] ?? null, (string) ($answer['error'] ?? ''));
            self::assertStringStartsWith('PHP_CLI_SERVER_WORKERS=4 ', $answer['command']);

            putenv(AgentOperations::SERVE_WORKERS_ENV . "=4\n\n");
            self::assertFalse($operations->serve(['dry_run' => true])['ok'] ?? null);
        } finally {
            putenv($previous === false ? AgentOperations::SERVE_WORKERS_ENV : AgentOperations::SERVE_WORKERS_ENV . '=' . $previous);
        }

        self::assertFalse($operations->serve(['dry_run' => true, 'port' => "8731\n\n"])['ok'] ?? null);
    }

    #[Test]
    public function serve_builds_the_command_from_what_the_app_ships(): void
    {
        $operations = $this->booted();

        $answer = $operations->serve(['dry_run' => true]);
        self::assertArrayHasKey('ok', $answer);
        self::assertFalse($answer['ok']);
        self::assertStringContainsString('no public/', $answer['error']);

        mkdir($this->root . '/public');
        $answer = $operations->serve(['dry_run' => true]);
        self::assertArrayHasKey('ok', $answer);
        self::assertTrue($answer['ok']);
        self::assertSame('PHP_CLI_SERVER_WORKERS=8 MILPA_PASSKEY_ORIGINS=http://localhost:8000 ' . \PHP_BINARY . ' -d opcache.revalidate_freq=0 -S 127.0.0.1:8000 -t public', $answer['command']);
        self::assertSame('http://localhost:8000/', $answer['url'], 'the address the passkey door will accept');
        self::assertNull($answer['router'], 'without a router the built-in server serves files only');

        // POSITIVE CONTROL: the skeleton's router, once shipped, is part of the command.
        file_put_contents($this->root . '/public/router.php', '<?php return false;');
        $answer = $operations->serve(['dry_run' => true, 'host' => '0.0.0.0', 'port' => 8730]);
        self::assertArrayHasKey('ok', $answer);
        self::assertSame('PHP_CLI_SERVER_WORKERS=8 MILPA_PASSKEY_ORIGINS=http://localhost:8730 ' . \PHP_BINARY . ' -d opcache.revalidate_freq=0 -S 0.0.0.0:8730 -t public public/router.php', $answer['command']);
        self::assertSame('http://localhost:8730/', $answer['url'], 'bound everywhere, opened at the relying party');
        self::assertSame('public/router.php', $answer['router']);
    }

    #[Test]
    public function serve_refuses_a_host_or_port_it_cannot_bind(): void
    {
        mkdir($this->root . '/public');
        $operations = $this->booted();

        $answer = $operations->serve(['dry_run' => true, 'port' => 70000]);
        self::assertArrayHasKey('ok', $answer);
        self::assertFalse($answer['ok']);
        self::assertStringContainsString('port', $answer['error']);

        $answer = $operations->serve(['dry_run' => true, 'host' => 'a b; rm -rf /']);
        self::assertArrayHasKey('ok', $answer);
        self::assertFalse($answer['ok']);
        self::assertStringContainsString('host', $answer['error']);
    }

    #[Test]
    public function serve_refuses_a_malformed_host_port_or_dry_run_instead_of_defaulting(): void
    {
        mkdir($this->root . '/public');
        $operations = $this->booted();

        // Each malformed value would, defaulted, have run something the caller did not ask for. `port: 1`
        // keeps the dry_run cases from hanging if the refusal ever regresses: an unprivileged bind fails at once.
        $malformed = [
            'port' => [['dry_run' => true, 'port' => 'abc'], ['dry_run' => true, 'port' => 3.5], ['dry_run' => true, 'port' => true]],
            'host' => [['dry_run' => true, 'host' => 123], ['dry_run' => true, 'host' => ['127.0.0.1']]],
            'dry_run' => [['dry_run' => '1', 'port' => 1], ['dry_run' => 'true', 'port' => 1], ['dry_run' => 1, 'port' => 1]],
        ];
        foreach ($malformed as $field => $inputs) {
            foreach ($inputs as $input) {
                $answer = $operations->serve($input);
                self::assertArrayHasKey('ok', $answer, json_encode($input, \JSON_THROW_ON_ERROR));
                self::assertFalse($answer['ok'], json_encode($input, \JSON_THROW_ON_ERROR) . ' must be refused, not defaulted');
                self::assertStringContainsString($field, $answer['error']);
            }
        }

        // POSITIVE CONTROL: the same fields, well-formed — a digit string port included — are accepted; and a
        // negative string port reaches the range check with the same words as a negative int.
        $answer = $operations->serve(['dry_run' => true, 'host' => 'localhost', 'port' => '8730']);
        self::assertArrayHasKey('ok', $answer);
        self::assertTrue($answer['ok']);
        self::assertSame('PHP_CLI_SERVER_WORKERS=8 MILPA_PASSKEY_ORIGINS=http://localhost:8730 ' . \PHP_BINARY . ' -d opcache.revalidate_freq=0 -S localhost:8730 -t public', $answer['command']);
        self::assertSame($operations->serve(['dry_run' => true, 'port' => -5]), $operations->serve(['dry_run' => true, 'port' => '-5']));
    }

    #[Test]
    public function serve_passes_workers_so_one_long_request_does_not_hold_the_rest(): void
    {
        mkdir($this->root . '/public');
        $operations = $this->booted();

        $answer = $operations->serve(['dry_run' => true]);
        self::assertArrayHasKey('ok', $answer);
        self::assertSame(AgentOperations::SERVE_WORKERS, $answer['workers'], 'the measured default (greenhouse evidence/1035)');
        self::assertSame(8, AgentOperations::SERVE_WORKERS);

        $answer = $operations->serve(['dry_run' => true, 'workers' => '3']);
        self::assertArrayHasKey('ok', $answer);
        self::assertSame('PHP_CLI_SERVER_WORKERS=3 MILPA_PASSKEY_ORIGINS=http://localhost:8000 ' . \PHP_BINARY . ' -d opcache.revalidate_freq=0 -S 127.0.0.1:8000 -t public', $answer['command']);

        // `workers: 1` is the bare server — the variable is NOT passed, because php -S would only warn about it.
        $answer = $operations->serve(['dry_run' => true, 'workers' => 1]);
        self::assertArrayHasKey('ok', $answer);
        self::assertSame(1, $answer['workers']);
        self::assertSame('MILPA_PASSKEY_ORIGINS=http://localhost:8000 ' . \PHP_BINARY . ' -d opcache.revalidate_freq=0 -S 127.0.0.1:8000 -t public', $answer['command']);

        // An inherited, valid value is the caller's choice and wins over the default; the input wins over both.
        putenv('PHP_CLI_SERVER_WORKERS=4');
        $answer = $operations->serve(['dry_run' => true]);
        self::assertArrayHasKey('ok', $answer);
        self::assertSame(4, $answer['workers']);
        $answer = $operations->serve(['dry_run' => true, 'workers' => 2]);
        self::assertArrayHasKey('ok', $answer);
        self::assertSame(2, $answer['workers']);
    }

    #[Test]
    public function serve_refuses_workers_the_built_in_server_would_silently_ignore(): void
    {
        mkdir($this->root . '/public');
        $operations = $this->booted();

        foreach ([0, -2, 257, 'abc', 2.5, true, ['8']] as $workers) {
            $answer = $operations->serve(['dry_run' => true, 'workers' => $workers]);
            self::assertArrayHasKey('ok', $answer);
            self::assertFalse($answer['ok'], var_export($workers, true) . ' must be refused');
            self::assertStringContainsString('workers', $answer['error']);
        }
        // php -S answers these with «number of workers must be larger than 1» and ONE worker: refused by name.
        foreach (['1', '0', 'abc', '-3'] as $inherited) {
            putenv('PHP_CLI_SERVER_WORKERS=' . $inherited);
            $answer = $operations->serve(['dry_run' => true]);
            self::assertArrayHasKey('ok', $answer);
            self::assertFalse($answer['ok'], 'inherited ' . $inherited);
            self::assertStringContainsString('PHP_CLI_SERVER_WORKERS=' . $inherited, $answer['error']);
            // POSITIVE CONTROL: the same environment, with the caller saying how many — accepted.
            $answer = $operations->serve(['dry_run' => true, 'workers' => 1]);
            self::assertArrayHasKey('ok', $answer);
            self::assertTrue($answer['ok']);
        }
    }

    #[Test]
    public function with_workers_a_long_request_does_not_block_the_next_one(): void
    {
        if (!\function_exists('pcntl_exec') || \PHP_OS_FAMILY === 'Windows') {
            self::markTestSkipped('needs pcntl and a built-in server that forks workers (Linux, macOS)');
        }
        mkdir($this->root . '/public');
        file_put_contents($this->root . '/public/index.php', '<?php if (($_GET["slow"] ?? "") === "1") { sleep(4); } echo "first hour";');

        // THE MEASUREMENT: a 4 s request in flight, then a quick one. With workers it answers at once.
        $quick = $this->quickAnswerDuringASlowOne(['workers' => 2]);
        self::assertLessThan(2.0, $quick, 'with two workers the quick request waited for the slow one');

        // POSITIVE CONTROL: the bare server (`workers: 1`) makes the quick request wait for the slow one —
        // without it, the measurement above could not tell a worker from a lucky schedule.
        $quick = $this->quickAnswerDuringASlowOne(['workers' => 1]);
        self::assertGreaterThan(2.5, $quick, 'the bare built-in server answered two requests at once');
    }

    /**
     * Starts `serve` with $input on a free port, opens a slow request, and times a quick one; then stops it
     * the way a terminal would and checks the port — workers included — is free.
     *
     * @param array<string, mixed> $input
     */
    private function quickAnswerDuringASlowOne(array $input): float
    {
        $port = $this->freePort();
        $script = $this->root . '/serve.php';
        file_put_contents($script, '<?php require ' . var_export(\dirname(__DIR__, 2) . '/vendor/autoload.php', true) . ";\n"
            . '$container = new \Milpa\Container\DIContainer();' . "\n"
            . '$kernel = \Milpa\Runtime\Kernel::boot(["root" => ' . var_export($this->root, true) . ', "container" => $container, "toolRegistry" => new \Milpa\ToolRuntime\ToolRegistry(new \Psr\Log\NullLogger()), "plugins" => [], "config" => []]);' . "\n"
            . '$container->registerService(\Milpa\Runtime\Kernel::class, $kernel);' . "\n"
            . 'var_export((new \Milpa\AppRuntime\Operations\AgentOperations($container))->serve(' . var_export(['port' => $port] + $input, true) . '));');
        $process = proc_open([\PHP_BINARY, $script], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        try {
            self::assertSame('first hour', $this->awaitAnswer($port));
            $slow = stream_socket_client('tcp://127.0.0.1:' . $port, $errno, $errstr, 1);
            self::assertIsResource($slow, (string) $errstr);
            fwrite($slow, "GET /?slow=1 HTTP/1.0\r\nHost: localhost\r\n\r\n");
            usleep(300_000);
            $started = microtime(true);
            $body = @file_get_contents('http://127.0.0.1:' . $port . '/', false, stream_context_create(['http' => ['timeout' => 10]]));
            $elapsed = microtime(true) - $started;
            self::assertSame('first hour', $body);
            fclose($slow);

            proc_terminate($process, 15);
            $freed = false;
            for ($i = 0; $i < 50 && !$freed; $i++) {
                usleep(100_000);
                $freed = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.2) === false;
            }
            self::assertTrue($freed, 'a worker outlived the signal that stopped coa, holding the port');

            return $elapsed;
        } finally {
            proc_terminate($process, 9);
            proc_close($process);
        }
    }

    #[Test]
    public function routes_of_a_plugin_the_kernel_vetoed_are_not_listed(): void
    {
        // A `plugin.booting` listener stops the slot: the kernel never runs boot() nor mounts the routes.
        $dispatcher = new EventDispatcher(new NullLogger());
        $dispatcher->subscribe('plugin.booting', static function (string $event, array $payload): void {
            if (($payload['event']->pluginName ?? null) === 'FirstHourRoutedPlugin') {
                $payload['slot']->stop();
            }
        });
        $vetoed = $this->booted($dispatcher);
        self::assertSame([], (new \ReflectionProperty($vetoed, 'container'))->getValue($vetoed)->get(Kernel::class)->bootedPluginNames());

        self::assertSame(0, $vetoed->routesList()['count'], 'a route the kernel will 404 is not a route this app exposes');
        self::assertSame(['count' => 0, 'paths' => []], $vetoed->houseStart()['routes']);

        // POSITIVE CONTROL: the same plugin, booted — two routes, one path.
        $booted = $this->booted();
        self::assertSame(2, $booted->routesList()['count']);
        self::assertSame(['/first-hour/notes'], $booted->houseStart()['routes']['paths']);
    }

    #[Test]
    public function the_first_hour_stays_off_the_http_surface_and_serve_says_it_starts_something(): void
    {
        $byName = [];
        foreach ((new AgentOperations(new DIContainer()))->operations() as $op) {
            $byName[$op->name] = $op;
        }
        // The answers carry the app's filesystem root and its whole route table: not for a route that
        // answers without a principal under `expose: ['*']` (house:context keeps the same surfaces).
        self::assertSame(['cli', 'tui', 'mcp'], $byName['house:start']->surfaces);
        self::assertSame(['cli', 'tui', 'mcp'], $byName['routes:list']->surfaces);
        self::assertSame(['cli'], $byName['serve']->surfaces);
        self::assertTrue($byName['serve']->mutating, '`coa list` sorts by this flag: a server under «They read» is a lie');
        self::assertFalse($byName['house:start']->mutating);
        self::assertFalse($byName['routes:list']->mutating);
    }

    #[Test]
    public function serve_takes_an_ipv6_literal_only_the_way_the_built_in_server_does(): void
    {
        mkdir($this->root . '/public');
        $operations = $this->booted();

        // `php -S ::1:8000` is «Invalid address»; in brackets it binds. A bare literal is bracketed, not refused.
        foreach (['::1', '[::1]'] as $host) {
            $answer = $operations->serve(['dry_run' => true, 'host' => $host, 'port' => 8731]);
            self::assertArrayHasKey('ok', $answer);
            self::assertTrue($answer['ok'], $host);
            self::assertSame('PHP_CLI_SERVER_WORKERS=8 MILPA_PASSKEY_ORIGINS=http://localhost:8731 ' . \PHP_BINARY . ' -d opcache.revalidate_freq=0 -S [::1]:8731 -t public', $answer['command']);
            self::assertSame('http://localhost:8731/', $answer['url']);
        }
        // POSITIVE CONTROLS: what is not an address and not a name is refused by name.
        foreach (['zz::gg', '-x', '[not-v6]'] as $host) {
            $answer = $operations->serve(['dry_run' => true, 'host' => $host]);
            self::assertArrayHasKey('ok', $answer);
            self::assertFalse($answer['ok'], $host);
            self::assertStringContainsString('host', $answer['error']);
        }
    }

    #[Test]
    public function the_signal_that_stops_coa_stops_the_server(): void
    {
        if (!\function_exists('pcntl_exec')) {
            self::markTestSkipped('needs pcntl: serve hands its process to the server with pcntl_exec');
        }
        mkdir($this->root . '/public');
        putenv(PasskeyPlugin::SERVED_ORIGINS_ENV . '=http://localhost:7000');
        file_put_contents($this->root . '/public/index.php', '<?php echo "first hour ", getenv("MILPA_PASSKEY_ORIGINS");');
        $port = $this->freePort();
        $script = $this->root . '/serve.php';
        file_put_contents($script, '<?php require ' . var_export(\dirname(__DIR__, 2) . '/vendor/autoload.php', true) . ";\n"
            . '$container = new \Milpa\Container\DIContainer();' . "\n"
            . '$kernel = \Milpa\Runtime\Kernel::boot(["root" => ' . var_export($this->root, true) . ', "container" => $container, "toolRegistry" => new \Milpa\ToolRuntime\ToolRegistry(new \Psr\Log\NullLogger()), "plugins" => [], "config" => []]);' . "\n"
            . '$container->registerService(\Milpa\Runtime\Kernel::class, $kernel);' . "\n"
            . 'var_export((new \Milpa\AppRuntime\Operations\AgentOperations($container))->serve(["port" => ' . $port . ']));');
        $process = proc_open([\PHP_BINARY, $script], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        try {
            $body = $this->awaitAnswer($port);
            self::assertSame('first hour http://localhost:7000,http://localhost:' . $port, $body, 'the serving process sees both passkey origins');

            // THE MEASUREMENT: SIGTERM to the process coa started — the one the terminal, a supervisor or a
            // test harness would signal — and the port is free afterwards. With passthru it stayed taken.
            proc_terminate($process, 15);
            $freed = false;
            for ($i = 0; $i < 50 && !$freed; $i++) {
                usleep(100_000);
                $freed = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.2) === false;
            }
            self::assertTrue($freed, 'the server outlived the signal that stopped coa');
        } finally {
            proc_terminate($process, 9);
            proc_close($process);
        }
    }

    private function freePort(): int
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        self::assertIsResource($socket, (string) $errstr);
        $name = stream_socket_get_name($socket, false);
        fclose($socket);

        return (int) substr((string) $name, strrpos((string) $name, ':') + 1);
    }

    private function awaitAnswer(int $port): string
    {
        for ($i = 0; $i < 100; $i++) {
            $body = @file_get_contents('http://127.0.0.1:' . $port . '/', false, stream_context_create(['http' => ['timeout' => 1]]));
            if (\is_string($body)) {
                return $body;
            }
            usleep(100_000);
        }
        self::fail('the server never answered on port ' . $port);
    }

    /** @param list<array<string, mixed>> $packages */
    private function vendorWith(array $packages): string
    {
        $dir = $this->root . '/vendor-' . bin2hex(random_bytes(3));
        mkdir($dir . '/composer', 0o775, true);
        file_put_contents($dir . '/composer/installed.json', json_encode(['packages' => $packages], \JSON_THROW_ON_ERROR));

        return $dir;
    }

    /** @return array<string, mixed> */
    private function package(string $name, string $id): array
    {
        return ['name' => $name, 'version' => '1.0.0', 'extra' => ['milpa' => ['capability' => ['id' => $id, 'title' => $id, 'unlocks' => [], 'provides' => []]]]];
    }

    /** @param list<string> $classes */
    private function declareOperations(array $classes): void
    {
        $lines = array_map(static fn (string $c): string => '    \Milpa\AppRuntime\Operations\\' . $c . '::class,', $classes);
        file_put_contents($this->root . '/config/operations.php', "<?php\n\nreturn [\n" . implode("\n", $lines) . "\n];\n");
    }

    /** @return list<string> */
    private function offered(AgentOperations $operations): array
    {
        $kernel = (new \ReflectionProperty($operations, 'container'))->getValue($operations)->get(Kernel::class);

        return array_map(static fn (Operation $op): string => $op->name, Operations::all($kernel, $this->root));
    }

    private function booted(?EventDispatcher $dispatcher = null): AgentOperations
    {
        $container = new DIContainer();
        $kernel = Kernel::boot([
            'root' => $this->root,
            'container' => $container,
            'dispatcher' => $dispatcher ?? new EventDispatcher(new NullLogger()),
            'toolRegistry' => new ToolRegistry(new NullLogger()),
            'plugins' => [FirstHourRoutedPlugin::class],
            'config' => ['app' => ['name' => 'first-hour-house']],
        ]);
        $container->registerService(Kernel::class, $kernel);

        return new AgentOperations($container);
    }
}

/** Stands in for a middleware class in the fixture's route declaration. */
final class FirstHourGuard implements MiddlewareInterface
{
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        return $handler->handle($request);
    }
}

/** A booted plugin declaring two routes on one path — the declarer `routes:list` must remember. */
#[PluginMetadata(
    version: '1.0.0',
    author: 'Milpa App Runtime Tests',
    site: 'https://example.test',
    name: 'FirstHourRoutedPlugin',
    type: 'Service',
)]
final class FirstHourRoutedPlugin implements PluginInterface, RouteProviderInterface
{
    public function __construct(DIContainerInterface $container)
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

    public function routes(): array
    {
        return [
            new Route(path: '/first-hour/notes', methods: HttpMethod::POST, handler: HandlerReference::action(self::class)),
            new Route(path: '/first-hour/notes', methods: HttpMethod::GET, name: 'first-hour.notes', middleware: [FirstHourGuard::class], handler: HandlerReference::action(self::class)),
        ];
    }
}
