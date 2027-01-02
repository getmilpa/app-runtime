<?php

/**
 * This file is part of milpa/app-runtime.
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
use Milpa\AppRuntime\Web\PasskeyPlugin;
use Milpa\Console\Rendering\JsonCliRenderer;
use Milpa\Console\Rendering\PlainTextCliRenderer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CapabilityWiringTest extends TestCase
{
    private const string DB = 'Milpa\\Sql\\Operations\\DbOperations';
    private const array SQL = ['id' => 'sql', 'operations' => [self::DB], 'unlocks' => ['db:status', 'db:migrate', 'db:rollback']];
    private string $root;
    private string $vendor;
    private string|false $prefix;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/milpa-wiring-' . bin2hex(random_bytes(8));
        $this->vendor = $this->root . '/vendor';
        mkdir($this->vendor . '/composer', 0o700, true);
        $this->prefix = getenv(Capabilities::CLI_PREFIX_ENV);
        putenv(Capabilities::CLI_PREFIX_ENV);
    }

    protected function tearDown(): void
    {
        putenv(Capabilities::CLI_PREFIX_ENV . ($this->prefix === false ? '' : '=' . $this->prefix));
        foreach (['config/operations.php', 'config/plugins.php', 'config/app.php', 'phpstan.neon', 'vendor/composer/installed.json'] as $file) {
            if (is_file($this->root . '/' . $file)) {
                unlink($this->root . '/' . $file);
            }
        }
        if (is_dir($this->root . '/config')) {
            rmdir($this->root . '/config');
        }
        rmdir($this->vendor . '/composer');
        rmdir($this->vendor);
        rmdir($this->root);
    }

    public function testInstallationAndDeclarationAreIndependentAndTheManifestKeepsItsPromise(): void
    {
        $this->install(['milpa/sql' => self::SQL, 'example/pure' => ['id' => 'pure']]);
        putenv(Capabilities::CLI_PREFIX_ENV . '=docker compose exec app');
        $command = 'docker compose exec app php bin/coa capabilities:enable milpa/sql --sign';

        $answer = Capabilities::answer($this->vendor);
        self::assertSame(Capabilities::state($this->vendor)['installed'], $answer['installed']);
        [$sql, $pure] = $answer['installed'];
        self::assertWired($pure);
        self::assertFalse($sql['wired']);
        self::assertSame([self::DB], $sql['unwired']);
        self::assertSame($command, $sql['enable_command']);
        self::assertSame(self::SQL['unlocks'], $sql['unlocks']);
        self::assertNotContains('milpa/sql', array_column($answer['available'], 'package'));
        $hint = $answer['hint'] ?? self::fail('Missing guidance for an installed package');
        self::assertStringContainsString('enable_command', $hint);
        self::assertStringContainsString('without running Composer', $hint);
        self::assertStringContainsString('available', $hint);
        self::assertDirectoryDoesNotExist($this->root . '/config');

        $json = json_decode((new JsonCliRenderer())->present($answer)[0], true, flags: \JSON_THROW_ON_ERROR);
        self::assertSame($answer, $json['result']);
        $plain = implode("\n", (new PlainTextCliRenderer())->present($answer));
        self::assertStringContainsString('wired: no', $plain);
        self::assertStringContainsString('enable_command: ' . $command, $plain);

        mkdir($this->root . '/config');
        file_put_contents($this->root . '/config/operations.php', '<?php return [\\' . self::DB . '::class];');
        $wired = Capabilities::answer($this->vendor);
        self::assertWired($wired['installed'][1]);
        self::assertSame($sql['unlocks'], $wired['installed'][1]['unlocks']);
        $availableHint = $wired['hint'] ?? self::fail('Missing guidance for available packages');
        self::assertSame(Capabilities::hintFor($answer['available']), $availableHint);
        self::assertStringNotContainsString('enable_command', $availableHint);
    }

    public function testPluginAndOptionalAnalysisExtensionFollowTheSameDeclarationOrderAsEnable(): void
    {
        $extension = 'vendor/example/extra/extension.neon';
        $manifest = ['id' => 'extra', 'plugins' => [PasskeyPlugin::class], 'phpstan_extensions' => [$extension]];
        $this->install(['example/extra' => $manifest]);
        self::assertSame([PasskeyPlugin::class], $this->first()['unwired']);

        file_put_contents($this->root . '/phpstan.neon', "includes:\n");
        $expected = Capabilities::unwired($this->root, $manifest, 'example/extra');
        self::assertSame([PasskeyPlugin::class, $extension], $expected);
        self::assertSame($expected, $this->first()['unwired']);
        mkdir($this->root . '/config');
        file_put_contents($this->root . '/config/plugins.php', '<?php return [\\' . PasskeyPlugin::class . '::class];');
        self::assertSame([$extension], $this->first()['unwired']);
        file_put_contents($this->root . '/phpstan.neon', "includes:\n    - " . $extension . "\n");
        self::assertWired($this->first());
    }

    public function testIdentityNeedsTheRelyingPartyEvenAfterThePluginIsDeclared(): void
    {
        $this->install(['milpa/auth' => ['id' => 'identity']]);
        mkdir($this->root . '/config');
        $config = $this->root . '/config/app.php';
        file_put_contents($config, '<?php return [];');
        self::assertSame([PasskeyPlugin::class, 'passkey.rpId'], $this->first()['unwired']);
        file_put_contents($this->root . '/config/plugins.php', '<?php return [\\' . PasskeyPlugin::class . '::class];');
        file_put_contents($config, "<?php return ['passkey' => ['rpId' => 'localhost']];");
        self::assertSame(['passkey.origins'], $this->first()['unwired']);
        file_put_contents($config, "<?php return ['passkey' => ['rpId' => 'localhost', 'origins' => ['http://localhost:8000']]];");
        self::assertWired($this->first());
    }

    public function testGuidanceCanStandAloneWhenNothingRemainsToInstall(): void
    {
        $this->install(['milpa/sql' => self::SQL] + array_fill_keys(array_keys(Capabilities::knownOptIns()), ['id' => 'pure']));
        $answer = Capabilities::answer($this->vendor);
        self::assertSame([], $answer['available']);
        $hint = $answer['hint'] ?? self::fail('Missing guidance for an installed package');
        self::assertStringContainsString('enable_command', $hint);
        self::assertStringNotContainsString('available', $hint);
        self::assertNull(Capabilities::hintFor([], [['wired' => true]]));
        self::assertNull(Capabilities::hintFor([]));
    }

    public function testOnlyTheInstalledSchemaDeclaresTheNewFields(): void
    {
        $ops = array_column((new CapabilityOperations())->operations(), 'outputSchema', 'name');
        $properties = $ops['capabilities']['properties'] ?? self::fail('Missing capabilities schema');
        $installed = $properties['installed']['items'];
        $fields = $installed['properties'];
        self::assertArrayHasKey('wired', $fields);
        self::assertSame('boolean', $fields['wired']['type']);
        self::assertSame('array', $fields['unwired']['type']);
        self::assertSame('string', $fields['unwired']['items']['type']);
        self::assertSame('string', $fields['enable_command']['type']);
        self::assertContains('wired', $installed['required']);
        self::assertNotContains('unwired', $installed['required']);
        self::assertNotContains('enable_command', $installed['required']);
        foreach (['wired', 'unwired', 'enable_command'] as $key) {
            self::assertArrayNotHasKey($key, $properties['available']['items']['properties']);
        }

        $this->install(['milpa/sql' => self::SQL, 'example/pure' => ['id' => 'pure']]);
        foreach (Capabilities::answer($this->vendor)['installed'] as $row) {
            self::assertSame([], array_diff_key($row, $fields));
            self::assertSame([], array_diff($installed['required'], array_keys($row)));
        }
    }

    public function testMalformedPackageNamesCannotBecomeShellInstructions(): void
    {
        $this->install(['example/bad name' => self::SQL]);
        $row = $this->first();
        self::assertFalse($row['wired']);
        self::assertSame([self::DB], $row['unwired']);
        self::assertArrayNotHasKey('enable_command', $row);
    }

    /** @return iterable<string, array{string}> */
    public static function declarations(): iterable
    {
        $db = self::DB;
        $escaped = addslashes($db);
        yield 'fully qualified' => ["return [\\{$db}::class];"];
        yield 'qualified with trivia' => ["return [{$db} /* provider */ :: CLASS, ];"];
        yield 'short imported name' => ["use {$db}; return [DbOperations::class];"];
        yield 'alias in long array' => ["use \\{$db} as Store; return array(Store::class);"];
        yield 'multiple imports' => ["use Other\\Thing, {$db} as Store; return [Thing::class, Store::class];"];
        yield 'group name' => ['use Milpa\Sql\Operations\{DbOperations, Other as O}; return [O::class, DbOperations::class];'];
        yield 'group alias' => ['use Milpa\Sql\Operations\{Other, DbOperations as Store,}; return [store::class];'];
        yield 'namespace alias' => ['use Milpa\Sql\Operations as Ops; return [Ops\DbOperations::class];'];
        yield 'local namespace' => ['namespace Milpa\Sql\Operations; return [DbOperations::class];'];
        yield 'single quotes' => ["return ['{$db}'];"];
        yield 'escaped backslashes' => ["return ['{$escaped}'];"];
        yield 'double quotes' => ["return [\"{$escaped}\"];"];
        yield 'leading separator' => ["return array('\\\\{$escaped}');"];
        yield 'group import with functions' => ['use Milpa\Sql\Operations\{function noop, DbOperations as Store, const FLAG}; return [Store::class];'];
        yield 'import with comments' => ["use /* one */ {$db} as /* two */ Store; return [Store::class];"];
        yield 'closing tag' => ["return [{$db}::class] ?>"];
        yield 'between other expressions' => ["return [helper(1, 2), {$db}::class, ['nested']];"];
    }

    #[DataProvider('declarations')]
    public function testDeclarationsAreRecognizedWithoutRewritingTheFile(string $statement): void
    {
        $this->install(['milpa/sql' => self::SQL]);
        mkdir($this->root . '/config');
        $file = $this->root . '/config/operations.php';
        $source = "<?php\ndeclare(strict_types=1);\n{$statement}\n";
        file_put_contents($file, $source);

        self::assertWired($this->first());
        self::assertSame([], Capabilities::registerOperations($this->root, [self::DB]));
        self::assertSame($source, file_get_contents($file));
    }

    /** @return iterable<string, array{string}> */
    public static function mentions(): iterable
    {
        $db = self::DB;
        yield 'line comment' => ["return [\n    // \\{$db}::class,\n];"];
        yield 'hash comment' => ["return [# {$db}::class\n];"];
        yield 'block comment' => ["return [/* {$db}::class */];"];
        yield 'doc comment' => ["/** @return list<{$db}> */ return [];"];
        yield 'unused import' => ["use {$db}; return [];"];
        yield 'unused alias' => ["use {$db} as Store; return [DbOperations::class];"];
        yield 'different class' => ["return [{$db}Extra::class];"];
        yield 'different literal' => ["return ['{$db}Extra'];"];
        yield 'literal containing PHP' => ["return ['{$db}::class'];"];
        yield 'different namespace' => ["namespace Other; return [{$db}::class];"];
        yield 'shadowed prefix' => ["use Example\\Other as Milpa; return [{$db}::class];"];
        yield 'constant import' => ["use const {$db}; return [DbOperations::class];"];
        yield 'function import' => ["use function {$db}; return [DbOperations::class];"];
        yield 'literal namespace separator twice' => ["return ['\\\\\\\\{$db}'];"];
        yield 'quoted delimiters' => ['return ["$a]{$b},{$c}", nested(' . $db . '::class)];'];
        yield 'unrelated closure' => ["\$other = function () { return [{$db}::class]; }; return [];"];
        yield 'unused expression' => ["\$earlier = [{$db}::class]; return [];"];
        yield 'nested array' => ["return [[{$db}::class]];"];
        yield 'function argument' => ["return [helper(1, {$db}::class)];"];
        yield 'other function return' => ["function fixture() { return [{$db}::class]; } return [];"];
        yield 'key' => ["return [{$db}::class => 'Another'];"];
        yield 'conditional expression' => ["return [false ? {$db}::class : 'Another'];"];
        yield 'concatenation' => ["return ['{$db}' . 'Extra'];"];
    }

    #[DataProvider('mentions')]
    public function testMentionsNeverSuppressTheRepair(string $statement): void
    {
        $this->install(['milpa/sql' => self::SQL]);
        mkdir($this->root . '/config');
        $file = $this->root . '/config/operations.php';
        $source = "<?php\n{$statement}\n";
        file_put_contents($file, $source);

        $missing = $this->first();
        self::assertFalse($missing['wired']);
        self::assertSame([self::DB], $missing['unwired']);
        self::assertSame('php bin/coa capabilities:enable milpa/sql --sign', $missing['enable_command']);
        self::assertSame([self::DB], Capabilities::registerOperations($this->root, [self::DB, '\\' . self::DB]));
        $updated = (string) file_get_contents($file);
        self::assertSame(substr_count($source, self::DB) + 1, substr_count($updated, self::DB));
        self::assertNotEmpty(\PhpToken::tokenize($updated, \TOKEN_PARSE));
        self::assertWired($this->first());
        self::assertSame([], Capabilities::registerOperations($this->root, [self::DB]));
    }

    public function testListInsertionUsesTheReturnedCloseAndPreservesTrailingComments(): void
    {
        mkdir($this->root . '/config');
        $file = $this->root . '/config/operations.php';
        foreach (['[' => ']', 'array(' => ')'] as $open => $close) {
            $prefix = "<?php\nreturn {$open}\n    Existing::class";
            $comment = " // keep this comment\n";
            $suffix = "{$close} ;\n// ];\n";
            file_put_contents($file, $prefix . $comment . $suffix);
            self::assertSame([self::DB], Capabilities::registerOperations($this->root, [self::DB]));
            self::assertSame($prefix . ',' . $comment . '    \\' . self::DB . "::class,\n" . $suffix, file_get_contents($file));
        }
    }

    public function testBrokenOrComputedListsStayUnwiredAndAreNeverExecutedOrEdited(): void
    {
        $this->install(['milpa/sql' => self::SQL]);
        mkdir($this->root . '/config');
        $file = $this->root . '/config/operations.php';
        $db = self::DB;
        foreach ([
            "return [{$db}::class, ???];",
            "\$entries = [{$db}::class]; return \$entries;",
            "return first([{$db}::class]);",
            "return [{$db}::class] + [];",
            "return []; // {$db}\nthis is broken",
            "if (false) return [{$db}::class]; return [];",
            "if (true) { return []; } return [{$db}::class];",
            "return [{$db}::class,,];",
            "return [{$db}::class][0];",
            "use {$db} ?>",
        ] as $statement) {
            $source = "<?php throw new RuntimeException('never execute'); {$statement}\n";
            file_put_contents($file, $source);
            self::assertSame([self::DB], $this->first()['unwired']);
            self::assertSame([], Capabilities::registerOperations($this->root, [self::DB]));
            self::assertSame($source, file_get_contents($file));
        }
    }

    public function testClassStringsAreComparedAfterDecodingSeparatorsAndEscapes(): void
    {
        mkdir($this->root . '/config');
        $file = $this->root . '/config/operations.php';
        $class = 'Acme\tools\Provider';
        $manifest = ['operations' => ['\\' . $class]];
        file_put_contents($file, '<?php return ["Acme\tools\Provider"];');
        self::assertSame($manifest['operations'], Capabilities::unwired($this->root, $manifest));
        file_put_contents($file, '<?php return ["Acme\\\\tools\\\\Provider"];');
        self::assertSame([], Capabilities::unwired($this->root, $manifest));
        self::assertSame([], Capabilities::registerOperations($this->root, [$class]));
    }

    public function testPluginsShareTheDeclarationReaderAndTheWriterWithoutExecutingTheList(): void
    {
        $this->install(['example/plugin' => ['id' => 'plug', 'plugins' => [PasskeyPlugin::class]]]);
        mkdir($this->root . '/config');
        $file = $this->root . '/config/plugins.php';
        $plugin = PasskeyPlugin::class;
        $prefix = "<?php use {$plugin} as Door;\nthrow new RuntimeException('do not execute');\n";
        file_put_contents($file, $prefix . "return [/* {$plugin}::class */];");
        self::assertSame([$plugin], $this->first()['unwired']);
        self::assertSame([$plugin], Capabilities::registerPlugins($this->root, [$plugin]));
        self::assertWired($this->first());
        file_put_contents($file, $prefix . 'return array(Door::class);');
        self::assertWired($this->first());
        self::assertSame([], Capabilities::registerPlugins($this->root, [$plugin]));
    }

    /** @return iterable<string, array{string, bool}> */
    public static function extensions(): iterable
    {
        $path = 'vendor/example/rules/extension.neon';
        yield 'commented include' => ["includes:\n    # - {$path}\n", false];
        yield 'inline comment' => ["includes:\n    - unrelated.neon # - {$path}\n", false];
        yield 'header comment' => ["includes: # {$path}\n    - unrelated.neon\n", false];
        yield 'name collision' => ["includes:\n    - {$path}.dist\n", false];
        yield 'unrelated list' => ["parameters:\n    paths:\n        - {$path}\n", false];
        yield 'outside includes' => ["includes:\n    - a.neon\nparameters:\n    paths:\n        - {$path}\n", false];
        yield 'bare' => ["includes:\n    - {$path}  # selected\n", true];
        yield 'single quoted' => ["includes: # rules\n  - '{$path}' # selected\n", true];
        yield 'double quoted' => ["includes:\r\n\t- \"{$path}\" # selected\r\n", true];
        yield 'relative' => ["includes:\n    - ./{$path}", true];
        yield 'commented entry and tabs' => ["includes: # keep\r\n\t# - {$path}\r\n\t- other.neon\r\n", false];
        yield 'double quoted hash' => ["includes:\n  - \"other#{$path}\" # {$path}\n", false];
        yield 'flow entry' => ["includes: ['a,b', \"{$path}\"] # enabled\n", true];
        yield 'commented header' => ["# includes:\n#     - {$path}\n", false];
    }

    #[DataProvider('extensions')]
    public function testExtensionWiringUsesOnlyActiveIncludes(string $source, bool $wired): void
    {
        $path = 'vendor/example/rules/extension.neon';
        $file = $this->root . '/phpstan.neon';
        file_put_contents($file, $source);
        $this->install(['example/rules' => ['id' => 'rules', 'phpstan_extensions' => [$path]]]);
        self::assertSame($wired, $this->first()['wired']);
        self::assertSame($wired ? [] : [$path], Capabilities::registerPhpstanExtensions($this->root, [$path]));
        $updated = (string) file_get_contents($file);
        self::assertSame(1, preg_match_all('/^includes:/m', $updated));
        if ($wired) {
            self::assertSame($source, $updated);
        } elseif (str_starts_with($source, 'includes:')) {
            $entry = match (true) {
                str_contains($source, "\t") => "\t- {$path}\r\n",
                str_contains($source, "\n  - ") => "  - {$path}\n",
                default => "    - {$path}\n",
            };
            self::assertStringContainsString($entry, $updated);
            self::assertSame($source, preg_replace('/^' . preg_quote($entry, '/') . '/m', '', $updated, 1));
        } else {
            self::assertSame("includes:\n    - {$path}\n\n" . $source, $updated);
        }
        self::assertWired($this->first());
        self::assertSame([], Capabilities::registerPhpstanExtensions($this->root, [$path]));
        self::assertSame($updated, file_get_contents($file));
    }

    public function testInlineIncludesKeepTheirShapeAndComments(): void
    {
        $path = 'vendor/example/rules/extension.neon';
        $file = $this->root . '/phpstan.neon';
        foreach (['' => '', "'other#file.neon'" => ', '] as $other => $separator) {
            file_put_contents($file, "includes: [{$other}] # {$path}\n");
            self::assertSame([$path], Capabilities::registerPhpstanExtensions($this->root, [$path]));
            self::assertSame("includes: [{$path}{$separator}{$other}] # {$path}\n", file_get_contents($file));
            self::assertSame([], Capabilities::registerPhpstanExtensions($this->root, [$path]));
        }
    }

    public function testHashInsideAQuotedIncludeIsPartOfThePath(): void
    {
        $path = 'vendor/example/rules/with#hash.neon';
        $file = $this->root . '/phpstan.neon';
        file_put_contents($file, "includes:\n  - other.neon # {$path}\n");
        self::assertSame([$path], Capabilities::registerPhpstanExtensions($this->root, [$path]));
        self::assertSame("includes:\n  - '{$path}'\n  - other.neon # {$path}\n", file_get_contents($file));
        self::assertSame([], Capabilities::registerPhpstanExtensions($this->root, [$path]));
        self::assertSame([], Capabilities::unwired($this->root, ['phpstan_extensions' => [$path]], 'example/rules'));
    }

    public function testCapabilitiesAnswerOrdersCompactDiscoveryAndUnwiredEntriesWithinBoundedWindow(): void
    {
        $longBriefing = str_repeat('Detailed operational guidance for a wired capability. ', 60);
        $this->install([
            'alpha/wired' => ['id' => 'alpha', 'title' => 'Alpha wired', 'briefing' => $longBriefing],
            'beta/unwired' => ['id' => 'beta', 'title' => 'Beta unwired', 'operations' => [self::DB]],
            'gamma/wired' => ['id' => 'gamma', 'title' => 'Gamma wired', 'briefing' => $longBriefing],
            'delta/wired' => ['id' => 'delta', 'title' => 'Delta wired', 'briefing' => $longBriefing],
            'zeta/unwired' => ['id' => 'zeta', 'title' => 'Zeta unwired', 'operations' => [self::DB]],
        ]);

        $answer = Capabilities::answer($this->vendor);
        $keys = array_keys($answer);

        // Compact discovery and metadata come first; verbose `installed` comes last.
        self::assertSame('ok', $keys[0]);
        self::assertSame('hint', $keys[1]);
        self::assertSame('available', $keys[2]);
        self::assertSame('ports', $keys[3]);
        self::assertSame('source', $keys[4]);
        self::assertSame('complete', $keys[5]);
        self::assertSame('installed', $keys[array_key_last($keys)]);

        // Inside `installed`, unwired packages come first (alphabetical), followed by wired (alphabetical).
        self::assertSame(
            ['beta/unwired', 'zeta/unwired', 'alpha/wired', 'delta/wired', 'gamma/wired'],
            array_column($answer['installed'], 'package'),
        );
        self::assertSame([false, false, true, true, true], array_column($answer['installed'], 'wired'));

        // All high-signal sections and unwired packages appear within an 8,000-byte projection window even with >12 KB total JSON.
        $json = json_encode($answer, \JSON_THROW_ON_ERROR);
        self::assertGreaterThan(12000, \strlen($json));
        $window = substr($json, 0, 8000);
        foreach (['"hint":', '"available":', '"ports":', '"source":', '"verified":', '"beta\/unwired"', '"zeta\/unwired"'] as $needle) {
            self::assertStringContainsString($needle, $window, "Expected {$needle} inside first 8,000 bytes");
        }
    }

    /** @param array<string, array<string, mixed>> $contracts */
    private function install(array $contracts): void
    {
        $packages = [];
        foreach ($contracts as $name => $contract) {
            $packages[] = ['name' => $name, 'extra' => ['milpa' => ['capability' => $contract]]];
        }
        file_put_contents($this->vendor . '/composer/installed.json', json_encode(['packages' => $packages], \JSON_THROW_ON_ERROR));
    }

    /** @return array<string, mixed> */
    private function first(): array
    {
        $row = Capabilities::state($this->vendor)['installed'][0];
        self::assertArrayHasKey('wired', $row);

        return $row;
    }

    /** @param array<string, mixed> $row */
    private static function assertWired(array $row): void
    {
        self::assertArrayHasKey('wired', $row);
        self::assertTrue($row['wired']);
        self::assertArrayNotHasKey('unwired', $row);
        self::assertArrayNotHasKey('enable_command', $row);
    }
}
