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

namespace Milpa\AppRuntime\Tests\Console;

use Milpa\AppRuntime\Console\McpCommand;
use Milpa\AppRuntime\Operations\FoundationOperations;
use Milpa\AppRuntime\Operations\StackOperations;
use Milpa\Container\DIContainer;
use Milpa\McpServer\JsonRpcService;
use Milpa\Plugin\Contracts\PluginRegistryInterface;
use Milpa\Plugin\Operations\PluginManagementPlugin;
use Milpa\Plugin\Registry\InMemoryPluginRegistry;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * `coa mcp` offers every operation of the house, unless somebody chose fewer: the verbs of the app's own domain, or
 * the ones named. What was not chosen is neither listed nor run, and a choice that cannot be read starts no server.
 */
final class AnMcpServerOffersWhatWasChosenTest extends TestCase
{
    use OpensAConsole;

    private const EVERYTHING = ['foundation', 'foundation_found', 'orders_list', 'shelf_change', 'shelf_read', 'shop_hours', 'stack', 'stock_count'];

    private const DOMAIN = ['orders_list', 'shelf_change', 'shelf_read', 'shop_hours', 'stock_count'];

    /** @var list<string> the tools the door was told about */
    private array $door = [];

    /** An app with one plugin, one provider of its own in `config/operations.php`, and two of the house beside it. */
    private function app(): void
    {
        $this->boots(AShopPlugin::class);
        file_put_contents($this->root . '/config/operations.php', '<?php return ' . var_export([FoundationOperations::class, OperationsOverMcp::class, StackOperations::class], true) . ';');
        OperationsOverMcp::$root = $this->root;
    }

    /**
     * Serve these requests and give back the exit, the answers by id and what a person read.
     *
     * @param list<string>               $flags
     * @param list<array<string, mixed>> $requests
     *
     * @return array{0: int, 1: array<int, array<string, mixed>>, 2: string, 3: string}
     */
    private function serve(array $flags, array $requests = [], bool $child = true): array
    {
        $requests = $requests ?: [['id' => 1, 'method' => 'tools/list']];
        file_put_contents($this->root . '/var/in', implode("\n", array_map(static fn (array $request): string => (string) json_encode(['jsonrpc' => '2.0'] + $request), $requests)) . "\n");
        $streams = [fopen($this->root . '/var/in', 'r'), fopen($this->root . '/var/out', 'w'), fopen($this->root . '/var/err', 'w')];
        self::assertContainsOnlyResource($streams);
        $door = function (array $request, array $byTool): null {
            $this->door = array_keys($byTool);

            return null;
        };
        $exit = (new McpCommand($this->house(), 'mcp — ', $door, ...$streams))->run(['coa', 'mcp', ...($child ? ['--child'] : []), ...$flags]);
        $out = (string) file_get_contents($this->root . '/var/out');
        $answers = [];
        foreach (array_filter(explode("\n", $out)) as $line) {
            $answer = json_decode($line, true);
            $answers[$answer['id']] = $answer;
        }

        return [$exit, $answers, (string) file_get_contents($this->root . '/var/err'), $out];
    }

    /**
     * The tools a server started with these flags lists.
     *
     * @param list<string> $flags
     *
     * @return list<string>
     */
    private function listed(array $flags): array
    {
        [$exit, $answers, $read] = $this->serve($flags);
        self::assertSame([0, true], [$exit, isset($answers[1]['result']['tools'])], $read);
        $tools = array_column($answers[1]['result']['tools'], 'name');
        sort($tools);

        return $tools;
    }

    public function testWithNothingChosenEveryOperationIsOffered(): void
    {
        $this->app();

        self::assertSame(self::EVERYTHING, $this->listed([]));
        self::assertSame('', file_get_contents($this->root . '/var/err'));
    }

    /** @return iterable<string, array{0: list<string>, 1: list<string>, 2?: array<string, mixed>}> */
    public static function choices(): iterable
    {
        yield 'every one, said' => [['--profile=all'], self::EVERYTHING];
        yield 'the domain' => [['--profile=domain'], self::DOMAIN];
        yield 'one, as the terminal writes it' => [['--only=orders:list'], ['orders_list']];
        yield 'some, each in another spelling' => [['--only=orders.list,stock_count, Foundation '], ['foundation', 'orders_list', 'stock_count']];
        yield 'a tool the plugin registered by itself' => [['--only=shop_hours'], ['shop_hours']];
        yield 'some of the domain' => [['--profile=domain', '--only=stock:count'], ['stock_count']];
        yield 'the file' => [[], self::DOMAIN, ['profile' => 'domain']];
        yield 'the file, by name' => [[], ['orders_list', 'stack'], ['only' => ['orders:list', 'stack']]];
        yield 'the file, both' => [[], ['stock_count'], ['profile' => 'domain', 'only' => ['stock.count']]];
        yield 'an empty file' => [[], self::EVERYTHING, []];
        yield 'a flag over the file' => [['--profile=all'], self::EVERYTHING, ['profile' => 'domain', 'only' => ['stack']]];
        yield 'another flag over the file' => [['--only=stack'], ['stack'], ['profile' => 'domain']];
        yield 'a flag over a file nobody could read' => [['--only=stack'], ['stack'], ['profile' => 'bogus']];
    }

    /**
     * @param list<string>              $flags
     * @param list<string>              $tools
     * @param array<string, mixed>|null $file
     */
    #[DataProvider('choices')]
    public function testWhatWasChosenIsWhatIsOffered(array $flags, array $tools, ?array $file = null): void
    {
        $this->app();
        if ($file !== null) {
            file_put_contents($this->root . '/config/mcp.php', '<?php return ' . var_export($file, true) . ';');
        }

        self::assertSame($tools, $this->listed($flags));
    }

    /** The container of a house that administers its plugins. */
    public static function administered(): DIContainer
    {
        $container = self::container();
        $container->registerService(PluginRegistryInterface::class, new InMemoryPluginRegistry());

        return $container;
    }

    public function testAPluginTheFrameworkShipsIsTheHousesAndNotTheDomain(): void
    {
        $this->app();
        $plugins = [PluginManagementPlugin::class, AShopPlugin::class, AnOlderShopPlugin::class];
        file_put_contents($this->root . '/config/boot.php', '<?php return ["container" => \\' . self::class . '::administered(), "plugins" => ' . var_export($plugins, true) . '];');

        self::assertContains('plugins_list', $this->listed([]));
        $this->kernel = null;
        self::assertSame(['orders_list', 'orders_sum', 'shelf_change', 'shelf_read', 'shop_hours', 'stock_count'], $this->listed(['--profile=domain']));
    }

    public function testTheDomainIsAFractionOfWhatTheHouseSays(): void
    {
        $this->app();
        [, , , $everything] = $this->serve([]);
        $this->kernel = null;
        [, , $read, $domain] = $this->serve(['--profile=domain']);

        self::assertLessThan(\strlen($everything), \strlen($domain));
        self::assertStringNotContainsString('foundation', $domain);
        self::assertSame("mcp — 5 of 8 tools offered (profile domain)\n", $read);
    }

    public function testWhatWasNotChosenDoesNotRunEither(): void
    {
        $this->app();
        $call = static fn (int $id, string $tool): array => ['id' => $id, 'method' => 'tools/call', 'params' => ['name' => $tool, 'arguments' => []]];

        [, $answers] = $this->serve(['--only=orders:list'], [$call(1, 'orders_list'), $call(2, 'foundation'), $call(3, 'shop_hours'), $call(4, 'nobody_has_it'), ['id' => 5, 'method' => 'tools/call']]);

        self::assertStringContainsString('"ran":"orders"', $answers[1]['result']['content'][0]['text']);
        foreach ([2 => 'foundation', 3 => 'shop_hours', 4 => 'nobody_has_it'] as $id => $tool) {
            self::assertSame(JsonRpcService::unknownTool($tool, $id), $answers[$id]);
        }
        self::assertArrayHasKey('error', $answers[5]);
        self::assertSame(['orders_list'], $this->door, 'and the door of the house is told of no other');
    }

    public function testTheServerOfEveryOperationAnswersAnUnknownToolLikeOneThatHidesSome(): void
    {
        $this->app();

        [, $answers] = $this->serve([], [['id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'nobody_has_it', 'arguments' => []]]]);

        self::assertSame(JsonRpcService::unknownTool('nobody_has_it', 1), $answers[1]);
    }

    /** @return iterable<string, array{0: list<string>, 1: string, 2?: string}> */
    public static function whatCannotBeRead(): iterable
    {
        yield 'a profile that does not exist' => [['--profile=invalid'], '«invalid» is no profile of an MCP server: say `all` or `domain`.'];
        yield 'a profile left blank' => [['--profile='], '«» is no profile of an MCP server: say `all` or `domain`.'];
        yield 'a profile with no value' => [['--profile', 'domain'], '`--profile` takes its value after an equals sign: --profile=domain.'];
        yield 'names with no value' => [['--only'], '`--only` takes its value after an equals sign: --only=orders:list,stock:count.'];
        yield 'no name at all' => [['--only='], '`only` names no operation. Leave it out to offer all of them.'];
        yield 'a blank name' => [['--only=stack,,orders:list'], '`only` has a blank name in it.'];
        yield 'a name of spaces' => [['--only=stack, ,orders:list'], '`only` has a blank name in it.'];
        yield 'a flag with other dashes' => [['-_only=stack'], '`-_only=stack` is no flag of `mcp`: it takes --profile= and --only=.'];
        yield 'the same flag twice' => [['--profile=domain', '--profile=all'], '`--profile` was given twice, and only one can be obeyed.'];
        yield 'a flag nobody reads' => [['--profil=domain'], '`--profil=domain` is no flag of `mcp`: it takes --profile= and --only=.'];
        yield 'a file with another profile' => [[], 'config/mcp.php: «bogus» is no profile of an MCP server: say `all` or `domain`.', "['profile' => 'bogus']"];
        yield 'a file with a profile that is no text' => [[], 'config/mcp.php: `profile` is a text, `all` or `domain`.', "['profile' => ['domain']]"];
        yield 'a file that names nothing' => [[], 'config/mcp.php: `only` names no operation. Leave it out to offer all of them.', "['only' => []]"];
        yield 'a file whose names are no list' => [[], 'config/mcp.php: `only` is a list of names of operations.', "['only' => 'stack']"];
        yield 'a file with a name that is no text' => [[], 'config/mcp.php: `only` is a list of names of operations.', "['only' => [7]]"];
        yield 'a file with a key nobody reads' => [[], 'config/mcp.php: `profil` is not read: it takes `profile` and `only`.', "['profil' => 'domain']"];
        yield 'a file that gives no array' => [[], 'config/mcp.php: it has to return an array.', '7'];
    }

    /** @param list<string> $flags */
    #[DataProvider('whatCannotBeRead')]
    public function testAChoiceThatCannotBeReadStartsNoServer(array $flags, string $why, ?string $file = null): void
    {
        $this->app();
        $this->child();
        if ($file !== null) {
            file_put_contents($this->root . '/config/mcp.php', '<?php return ' . $file . ';');
        }

        foreach ([false, true] as $child) {
            self::assertSame([1, [], "✗ {$why} Nothing was served.\n", ''], $this->serve($flags, child: $child));
        }
        self::assertSame([], $this->started(), 'and no child was started to find it out');
    }

    /** @return iterable<string, array{0: list<string>, 1: string}> */
    public static function whatNobodyOffers(): iterable
    {
        yield 'a name nobody has' => [['--only=stack,orders:burn'], '`only` names «orders:burn», and this app has no operation called that.'];
        yield 'a verb of the house, in the domain' => [['--profile=domain', '--only=stack'], '`only` names «stack», which is no operation of the profile `domain`.'];
        yield 'a verb for the terminal alone' => [['--only=orders:print'], '`only` names «orders:print», which is not offered over MCP.'];
    }

    /** @param list<string> $flags */
    #[DataProvider('whatNobodyOffers')]
    public function testANameNobodyOffersIsSaidAndNothingIsServed(array $flags, string $why): void
    {
        $this->app();

        self::assertSame([1, [], "✗ {$why} Nothing was served.\n", ''], $this->serve($flags));
    }

    public function testTheProcessWithTheKernelIsToldWhatWasChosen(): void
    {
        $this->app();
        $this->child('while (($line = fgets(STDIN)) !== false) { echo json_encode(["jsonrpc" => "2.0", "id" => json_decode($line, true)["id"], "result" => []]), "\n"; }');

        $this->serve(['--profile=domain', '--only=orders:list'], child: false);

        self::assertSame([['mcp', '--child', '--profile=domain', '--only=orders:list']], $this->started());
        self::assertNull($this->kernel, 'and the one the client started still holds no kernel');
    }
}
