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
        [$pure, $sql] = $answer['installed'];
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
