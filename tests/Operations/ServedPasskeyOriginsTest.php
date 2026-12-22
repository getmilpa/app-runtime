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

namespace Milpa\AppRuntime\Tests\Operations;

use Milpa\AppRuntime\Operations\AgentOperations;
use Milpa\AppRuntime\Support\AppKernel;
use Milpa\AppRuntime\Support\ChildProcess;
use Milpa\AppRuntime\Web\PasskeyPlugin;
use Milpa\Auth\WebAuthn\RelyingParty;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ServedPasskeyOriginsTest extends TestCase
{
    private const string HERE = 'http://localhost:8080';

    private string $root;
    private string|false $previous;

    protected function setUp(): void
    {
        $this->previous = getenv(PasskeyPlugin::SERVED_ORIGINS_ENV);
        putenv(PasskeyPlugin::SERVED_ORIGINS_ENV);
        $this->root = sys_get_temp_dir() . '/milpa-origins-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/config', 0o700, true);
        mkdir($this->root . '/public');
        file_put_contents($this->root . '/config/boot.php', '<?php return ["container" => new \Milpa\Container\DIContainer(), "plugins" => []];');
        file_put_contents($this->root . '/config/operations.php', '<?php return [\Milpa\AppRuntime\Operations\AgentOperations::class];');
        file_put_contents($this->root . '/config/app.php', <<<'PHP'
            <?php
            return ['passkey' => ['rpId' => 'localhost', 'origins' => ['http://localhost:8000']]];
            PHP);
    }

    protected function tearDown(): void
    {
        putenv(PasskeyPlugin::SERVED_ORIGINS_ENV . ($this->previous === false ? '' : '=' . $this->previous));
        foreach (['app', 'operations', 'boot'] as $file) {
            unlink($this->root . '/config/' . $file . '.php');
        }
        rmdir($this->root . '/config');
        rmdir($this->root . '/public');
        rmdir($this->root);
    }

    public function testTheCliAddsOnlyTheServingOriginToTheDeclaredParty(): void
    {
        self::assertFalse($this->party()->allowsOrigin(self::HERE));
        $origins = $this->dryRun();
        self::assertSame(self::HERE, $origins);
        putenv(PasskeyPlugin::SERVED_ORIGINS_ENV . '=' . $origins);
        $party = $this->party();
        self::assertTrue($party->allowsOrigin(self::HERE));
        self::assertTrue($party->allowsOrigin('http://localhost:8000'));
        self::assertFalse($party->allowsOrigin('http://localhost:8081'));
        self::assertFalse($party->allowsOrigin('https://unrelated.example'));
    }

    public function testTheCliKeepsInheritedOrderAndDeduplicatesEvenTheServingOrigin(): void
    {
        $inherited = " http://localhost:8010, \thttp://localhost:8020\nhttp://localhost:8010  ";
        putenv(PasskeyPlugin::SERVED_ORIGINS_ENV . '=' . $inherited);
        $origins = $this->dryRun();
        self::assertSame('http://localhost:8010,http://localhost:8020,' . self::HERE, $origins);
        self::assertSame($inherited, getenv(PasskeyPlugin::SERVED_ORIGINS_ENV));
        putenv(PasskeyPlugin::SERVED_ORIGINS_ENV . '=' . $origins);
        self::assertSame($origins, $this->dryRun());
        self::assertSame(['http://localhost:8000', 'http://localhost:8010', 'http://localhost:8020', self::HERE], $this->party()->allowedOrigins);
    }

    /** @return array<string, array{string}> */
    public static function invalidOrigins(): array
    {
        return ['foreign' => ['https://unrelated.example'], 'malformed' => ['http://localhost:8080/path']];
    }

    #[DataProvider('invalidOrigins')]
    public function testThePluginStillRefusesAnInvalidInheritedOrigin(string $origin): void
    {
        putenv(PasskeyPlugin::SERVED_ORIGINS_ENV . '=' . $origin);
        $origins = $this->dryRun();
        self::assertSame($origin . ',' . self::HERE, $origins);
        putenv(PasskeyPlugin::SERVED_ORIGINS_ENV . '=' . $origins);
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage(PasskeyPlugin::SERVED_ORIGINS_ENV);
        $this->party();
    }

    public function testLocalBindsUseTheExactAdvertisedOrigin(): void
    {
        $operations = new AgentOperations(AppKernel::boot($this->root)->container());
        foreach (['127.0.0.1', '0.0.0.0', '[::]', '[::1]', '::1', '::', 'LOCALhost'] as $host) {
            $response = $operations->serve(['host' => $host, 'port' => 8080, 'dry_run' => true]);
            self::assertSame(self::HERE . '/', $response['url'], $host);
            self::assertSame(self::HERE, $response['passkey_origins'], $host);
        }
        self::assertFalse(getenv(PasskeyPlugin::SERVED_ORIGINS_ENV));
    }

    public function testExternalBindsPreserveAbsenceAndTheExactInheritedBytes(): void
    {
        $operations = new AgentOperations(AppKernel::boot($this->root)->container());
        $input = ['host' => 'localhost.example', 'port' => 8080, 'dry_run' => true, 'workers' => 1];
        $response = $operations->serve($input);
        self::assertArrayHasKey('passkey_origins', $response);
        self::assertNull($response['passkey_origins']);
        self::assertStringNotContainsString('MILPA_PASSKEY_ORIGINS=', $response['command']);
        $previous = setlocale(\LC_CTYPE, '0');
        try {
            setlocale(\LC_CTYPE, 'C');
            foreach ([
                '' => "''",
                'https://a.example,  https://b.example ' => "'https://a.example,  https://b.example '",
                "café' value;" => "'café'\\'' value;'",
            ] as $value => $quoted) {
                putenv(PasskeyPlugin::SERVED_ORIGINS_ENV . '=' . $value);
                $response = $operations->serve($input);
                self::assertSame($value, $response['passkey_origins']);
                self::assertStringStartsWith('MILPA_PASSKEY_ORIGINS=' . $quoted . ' ', $response['command']);
            }
        } finally {
            if ($previous !== false) {
                setlocale(\LC_CTYPE, $previous);
            }
        }
    }

    private function dryRun(): string
    {
        $code = 'require ' . var_export(\dirname(__DIR__, 2) . '/vendor/autoload.php', true) . ';'
            . 'exit((new \Milpa\AppRuntime\Console\Application(getcwd()))->run($argv));';
        $run = ChildProcess::run([\PHP_BINARY, '-r', $code, '--', 'serve', '--port=8080', '--dry-run', '--json'], $this->root);
        self::assertNotNull($run);
        self::assertSame(0, $run['exit'], $run['stderr']);
        $result = json_decode($run['stdout'], true, 512, \JSON_THROW_ON_ERROR)['result'];
        self::assertTrue($result['ok']);
        self::assertTrue($result['dry_run']);
        self::assertSame(self::HERE . '/', $result['url']);
        self::assertNull($result['router']);
        self::assertIsInt($result['workers']);
        self::assertIsString($result['passkey_origins']);
        self::assertStringContainsString('MILPA_PASSKEY_ORIGINS=' . $result['passkey_origins'] . ' ', $result['command']);

        return $result['passkey_origins'];
    }

    private function party(): RelyingParty
    {
        $container = AppKernel::boot($this->root)->container();
        (new PasskeyPlugin($container))->boot();

        return $container->get(RelyingParty::class);
    }
}
