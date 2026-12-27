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

namespace Milpa\AppRuntime\Tests\Framework;

use Composer\Autoload\ClassLoader;
use Milpa\AppRuntime\Framework\HttpTemplates;
use Milpa\AppRuntime\Tests\Fixtures\PassesItOn;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** What the files of a house say of its service, before anybody sends it a request: what leaves it without one, and what it has and does not use. */
final class AHouseSaysWhatItsHttpFilesCostTest extends TestCase
{
    private const string PLUGIN_063 = '<?php foreach (Operations::declared($this->container, $declarados, $root) as $operacion) {}';

    private const string PLUGIN_064 = '<?php // It was Operations::declared($c, $d, $root) before.
foreach (Operations::declaredForNames($this->container, $declarados, $root, $names) as $operacion) {}';

    private string $root;

    private ?ClassLoader $loader = null;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/milpa-service-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/config', 0o755, true);
    }

    protected function tearDown(): void
    {
        $this->loader?->unregister();
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    private function put(string $path, string $bytes): void
    {
        is_dir(\dirname($this->root . '/' . $path)) || mkdir(\dirname($this->root . '/' . $path), 0o777, true);
        file_put_contents($this->root . '/' . $path, $bytes);
    }

    /** From here on this process is one of that house: it loads classes with the autoloader of its `vendor/`. */
    private function isTheHouseOfThisProcess(): void
    {
        is_dir($this->root . '/vendor') || mkdir($this->root . '/vendor');
        $this->loader = new ClassLoader($this->root . '/vendor');
        $this->loader->register();
    }

    /** @return iterable<string, array{string}> */
    public static function whatServes(): iterable
    {
        yield 'no such key' => ['return ["expose" => []];'];
        yield 'none' => ['return ["middleware" => []];'];
        yield 'null, which the front controller reads as none' => ['return ["middleware" => null];'];
        yield 'the name of one' => ['return ["middleware" => [\\' . PassesItOn::class . '::class]];'];
        yield 'one that is built, under a key' => ['return ["middleware" => ["mine" => new \\' . PassesItOn::class . '()]];'];
        yield 'a file that gives back no array' => ['return 1;'];
    }

    #[DataProvider('whatServes')]
    public function testAListTheFrontControllerTakesIsNoIssue(string $config): void
    {
        $this->isTheHouseOfThisProcess();
        self::assertSame([], HttpTemplates::serviceIssues($this->root), 'control: with no file at all');

        $this->put('config/http.php', '<?php ' . $config);

        self::assertSame([], HttpTemplates::serviceIssues($this->root));
    }

    /** @return iterable<string, array{string, string}> what is wrong in whatever tree it is read, and how it is said */
    public static function whatServesNowhere(): iterable
    {
        yield 'a name that is not in a list' => ['return ["middleware" => \\' . PassesItOn::class . '::class];', "declares 'middleware' as string and not as a list"];
        yield 'a number' => ['return ["middleware" => [\\' . PassesItOn::class . '::class, 7]];', "'middleware'[1] is int"];
        yield 'an empty name' => ['return ["middleware" => ["mine" => ""]];', "'middleware'[mine] is an empty string"];
        yield 'an object that is no middleware' => ['return ["middleware" => [new \stdClass()]];', "'middleware'[0] is stdClass"];
        yield 'a class that is no middleware' => ['return ["middleware" => [\ArrayObject::class]];', "'middleware'[0] names ArrayObject, which does not implement Psr\\Http\\Server\\MiddlewareInterface"];
        yield 'the interface itself' => ['return ["middleware" => [\Psr\Http\Server\MiddlewareInterface::class]];', "'middleware'[0] names Psr\\Http\\Server\\MiddlewareInterface, which is no class"];
        yield 'a file PHP cannot read' => ['return ["middleware" => [;', 'cannot be read (ParseError: '];
    }

    #[DataProvider('whatServesNowhere')]
    public function testAListTheFrontControllerRefusesLeavesTheHouseWithoutService(string $config, string $said): void
    {
        $this->put('config/http.php', '<?php ' . $config);

        foreach (['a tree with no vendor' => false, 'the house of this process' => true] as $which => $own) {
            $own && $this->isTheHouseOfThisProcess();
            $issues = HttpTemplates::serviceIssues($this->root);

            self::assertCount(1, $issues, $which);
            self::assertSame(['http_middleware_invalid', 'unavailable', 'config/http.php'], [$issues[0]['code'], $issues[0]['severity'], $issues[0]['file']]);
            self::assertStringStartsWith('config/http.php ', $issues[0]['message']);
            self::assertStringContainsString($said, $issues[0]['message']);
            self::assertStringEndsWith(': every request fails', $issues[0]['message']);
            self::assertStringContainsString('config/http.php', $issues[0]['action']);
            self::assertStringNotContainsString($this->root, $issues[0]['message']);
        }
    }

    /** @return iterable<string, array{string, string}> what only the autoloader of the house can tell */
    public static function whatOnlyTheHouseKnows(): iterable
    {
        yield 'a name' => ['return ["middleware" => [App\Http\Nobody::class]];', "'middleware'[0] names App\\Http\\Nobody, which is no class this house can load"];
        yield 'one that is built' => ['return ["middleware" => [new App\Http\Nobody()]];', 'cannot be read (Error: Class "App\\Http\\Nobody" not found)'];
    }

    /** A tree with no `vendor/`, or that of another house: the class may well be there, and this process cannot ask. */
    #[DataProvider('whatOnlyTheHouseKnows')]
    public function testAClassNobodyFoundIsAnIssueOnlyWhereThisProcessLoadsTheClassesOfThatHouse(string $config, string $said): void
    {
        $this->put('config/http.php', '<?php ' . $config);
        self::assertSame([], HttpTemplates::serviceIssues($this->root), 'a tree with no vendor');
        $this->put('vendor/autoload.php', '<?php');
        self::assertSame([], HttpTemplates::serviceIssues($this->root), 'a tree whose autoloader is not the one of this process');

        $this->isTheHouseOfThisProcess();

        $issues = HttpTemplates::serviceIssues($this->root);
        self::assertCount(1, $issues);
        self::assertStringContainsString($said, $issues[0]['message']);
    }

    /** Its file is there and PHP refuses it, as it would refuse it to the first request. */
    public function testAClassWhoseFileCannotBeLoadedIsNoClassOfThisHouse(): void
    {
        $this->isTheHouseOfThisProcess();
        $this->loader?->setPsr4('Orchard\\Gate\\', $this->root . '/gate');
        $this->put('gate/Broken.php', '<?php namespace Orchard\Gate; final class Broken implements \Nobody\WroteThis {}');
        $this->put('config/http.php', '<?php return ["middleware" => [Orchard\Gate\Broken::class]];');

        $issues = HttpTemplates::serviceIssues($this->root);

        self::assertCount(1, $issues);
        self::assertStringContainsString("'middleware'[0] names Orchard\\Gate\\Broken, which is no class this house can load", $issues[0]['message']);
    }

    public function testWhatTheConfigurationPrintsIsNotPrintedHere(): void
    {
        $this->put('config/http.php', '<?php echo "noise"; return ["middleware" => 1, "expose" => ["*"]];');
        $this->expectOutputString('');

        self::assertCount(1, HttpTemplates::serviceIssues($this->root));
        self::assertTrue(HttpTemplates::adoption($this->root)[0]['wildcard']);
    }

    public function testEveryCauseIsSaidAndOfEachEntry(): void
    {
        $before = '<?php $psr17 = new Psr17Factory(); $r = (new ServerRequestCreator($psr17, $psr17, $psr17, $psr17))->fromGlobals();';
        $this->put('public/index.php', $before);
        $this->put('public/worker.php', $before);
        $this->put('config/http.php', '<?php return ["middleware" => 1];');
        $this->put('vendor/composer/installed.json', '{"packages": [{"name": "milpa/http", "version": "v0.8.2"}]}');

        self::assertSame(['public/index.php', 'public/worker.php', 'config/http.php'], array_column(HttpTemplates::serviceIssues($this->root), 'file'));
    }

    /** @return iterable<string, array{?string, string, string, ?bool, bool}> the plugin, the configuration, and what is said */
    public static function whatAHouseHasAndUses(): iterable
    {
        $all = '["expose" => ["plugins.list", "*"]]';
        $some = '["expose" => ["plugins.list"]]';
        yield 'it uses it' => [self::PLUGIN_064, $some, 'adopted', true, false];
        yield 'it has it and does not use it' => [self::PLUGIN_063, $some, 'available_not_adopted', false, false];
        yield 'it uses it, and asks for everything' => [self::PLUGIN_064, $all, 'forced_wildcard', true, true];
        yield 'it does not use it, and asks for everything' => [self::PLUGIN_063, $all, 'forced_wildcard', false, true];
        yield 'a plugin of its own' => ['<?php return [];', $some, 'custom', null, false];
        yield 'a plugin of its own, and everything' => ['<?php return [];', $all, 'custom', null, true];
        yield 'no plugin' => [null, $some, 'custom', null, false];
        yield 'what it exposes is no list' => [self::PLUGIN_064, '["expose" => "*"]', 'adopted', true, false];
        yield 'nothing exposed' => [self::PLUGIN_064, '[]', 'adopted', true, false];
    }

    #[DataProvider('whatAHouseHasAndUses')]
    public function testHavingTheSelectorIsNotUsingIt(?string $plugin, string $config, string $status, ?bool $adopted, bool $wildcard): void
    {
        $plugin === null || $this->put(HttpTemplates::OPERATIONS_PLUGIN, $plugin);
        $this->put('config/http.php', "<?php return {$config};");

        [$row] = $rows = HttpTemplates::adoption($this->root);

        self::assertCount(1, $rows);
        self::assertSame(['capability', 'available', 'adopted', 'wildcard', 'file', 'status', 'message', 'action'], array_keys($row));
        self::assertSame(['selective_http_operations', true, $adopted, $wildcard, $status], [$row['capability'], $row['available'], $row['adopted'], $row['wildcard'], $row['status']]);
        self::assertSame($status === 'forced_wildcard' ? 'config/http.php' : HttpTemplates::OPERATIONS_PLUGIN, $row['file']);
        self::assertSame(\in_array($status, ['available_not_adopted', 'forced_wildcard'], true), $row['action'] !== null, 'only what can be changed has a step');
        self::assertSame($wildcard, str_contains($row['message'], "'*'"), 'what forces the whole catalogue is named');
        self::assertSame([], HttpTemplates::serviceIssues($this->root), 'and none of it is a failure');
    }

    /** The runtime installed in the tree is the one asked, and it may be another than the one asking. */
    public function testAnInstalledRuntimeWithoutTheSelectorHasNothingToAdopt(): void
    {
        $this->put(HttpTemplates::OPERATIONS_PLUGIN, self::PLUGIN_063);
        $this->put('vendor/milpa/app-runtime/src/Support/Operations.php', '<?php final class Operations { /* function declaredForNames() came later */ public static function declared() {} }');

        $row = HttpTemplates::adoption($this->root)[0];
        self::assertSame([false, false, 'unavailable'], [$row['available'], $row['adopted'], $row['status']]);
        self::assertStringContainsString('`php bin/coa update`', (string) $row['action']);

        $this->put('vendor/milpa/app-runtime/src/Support/Operations.php', '<?php final class Operations { public static function declaredForNames() {} }');
        self::assertSame('available_not_adopted', HttpTemplates::adoption($this->root)[0]['status'], 'control');
    }

    /** `coa update` already says it, and one cause has one sentence. */
    public function testWhatIsNotAdoptedIsSaidInTheWordsOfTheWarning(): void
    {
        $this->put(HttpTemplates::OPERATIONS_PLUGIN, self::PLUGIN_063);

        $row = HttpTemplates::adoption($this->root)[0];

        self::assertSame(HttpTemplates::warnings($this->root), [$row['message'] . '. ' . $row['action']]);
    }
}
