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

namespace Milpa\AppRuntime\Tests\Agent;

use Milpa\Agent\ModelCallIntake;
use Milpa\Agent\SessionStore;
use Milpa\AppRuntime\Agent\BroadcastingEventStore;
use Milpa\AppRuntime\Agent\SessionStores;
use Milpa\AppRuntime\Agent\SurfaceBroadcaster;
use Milpa\AppRuntime\Config\MachineOverlay;
use Milpa\AppRuntime\Config\SecretOverlay;
use Milpa\AppRuntime\Operations\ConfigOperations;
use Milpa\Container\DIContainer;
use Milpa\EventStore\EventStoreInterface;
use Milpa\EventStore\FileEventStore;
use Milpa\EventStore\InMemoryEventStore;
use Milpa\Runtime\Kernel;
use Milpa\ToolRuntime\ToolRegistry;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class SessionLedgerModeTest extends TestCase
{
    private string $root;
    private string $app;
    private string $overlay;
    private string $log;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/ledger-mode-' . bin2hex(random_bytes(8));
        mkdir($this->root . '/config', 0o700, true);
        mkdir($this->root . '/.milpa', 0o700);
        $this->app = $this->root . '/config/app.php';
        $this->overlay = $this->root . MachineOverlay::RUTA;
        $this->log = $this->root . '/var/agent-sessions.jsonl';
    }

    protected function tearDown(): void
    {
        foreach ([$this->app, $this->overlay, $this->log, $this->root . SecretOverlay::RUTA] as $file) {
            @unlink($file);
        }
        foreach (['/config', '/.milpa', '/var', ''] as $directory) {
            @rmdir($this->root . $directory);
        }
    }

    /** @return iterable<string, array{?string, ?string, bool}> */
    public static function sources(): iterable
    {
        $on = self::appWith(true);
        $enable = self::overlayWith(true);
        yield 'no application file' => [null, null, false];
        yield 'absent key' => ['return [];', null, false];
        yield 'explicit application opt-in' => [$on, null, true];
        yield 'empty object preserves the opt-in' => [$on, " \n{}", true];
        yield 'a sibling leaves the choice intact' => [$on, '{"agent":{"ledger":{"other":1}}}', true];
        yield 'explicit machine opt-in' => [self::appWith(false), $enable, true];
        yield 'machine opt-in over empty settings' => ['return [];', $enable, true];
        foreach ([false, '1', 1, 0, 'true', 'false', null, [], ['enabled' => true]] as $value) {
            $label = json_encode($value, \JSON_THROW_ON_ERROR);
            yield 'application value ' . $label => [self::appWith($value), null, false];
            yield 'overlay shadows true with ' . $label => [$on, self::overlayWith($value), false];
        }
        foreach ([null, 'return true;', 'return null;', 'return [;', 'throw new \RuntimeException();'] as $i => $source) {
            yield 'invalid application with overlay ' . $i => [$source, $enable, false];
        }
        foreach (['', '{broken', '[]', '[{}]', 'null', '1', 'true', '"text"', '{"agent":null}', '{"agent":{"ledger":false}}'] as $i => $json) {
            yield 'invalid overlay over true ' . $i => [$on, $json, false];
        }
    }

    #[DataProvider('sources')]
    public function testTheVisibleModeMatchesPhysicalWrites(?string $source, ?string $overlay, bool $enabled): void
    {
        if ($source !== null) {
            file_put_contents($this->app, '<?php ' . $source);
        }
        if ($overlay !== null) {
            file_put_contents($this->overlay, $overlay);
        }
        $this->assertWrites($enabled);
    }

    public function testAnUnreadableSourceCannotAuthorizeThePilot(): void
    {
        file_put_contents($this->app, '<?php ' . self::appWith(true));
        file_put_contents($this->overlay, self::overlayWith(true));
        foreach ([$this->app, $this->overlay, $this->root . '/.milpa'] as $source) {
            $permissions = fileperms($source) & 0o777;
            chmod($source, 0o000);
            try {
                clearstatcache();
                if (is_readable($source)) {
                    self::markTestSkipped('This process can read mode-000 files.');
                }
                $this->assertWrites(false);
            } finally {
                chmod($source, $permissions);
            }
        }
    }

    public function testBrokenApplicationTextCannotLeakIntoACommandResponse(): void
    {
        file_put_contents($this->app, 'invalid configuration without an opening tag');
        file_put_contents($this->overlay, self::overlayWith(true));
        $this->expectOutputString('');
        $this->assertWrites(false);
    }

    public function testSecretSettingsDoNotSelectTheWireFormat(): void
    {
        file_put_contents($this->app, '<?php return [];');
        file_put_contents($this->root . SecretOverlay::RUTA, self::overlayWith(true));
        $this->assertWrites(false);
    }

    public function testSwitchingInOneProcessReopensTheWriterAndPreservesTheLog(): void
    {
        $container = $this->container();
        file_put_contents($this->app, '<?php ' . self::appWith(false));
        [$original, $first] = SessionStores::forAgent($container, null);
        self::assertInstanceOf(FileEventStore::class, $first);
        $original->start('s', 'keep history');
        $call = self::call();
        $original->recordModelCall('s', $call);
        $prefix = file_get_contents($this->log);
        self::assertSame($first, SessionStores::forAgent($container, null)[1]);

        file_put_contents($this->app, '<?php ' . self::appWith(true));
        [, $second] = SessionStores::forAgent($container, null);
        self::assertNotSame($first, $second);
        [$live, $bridge] = SessionStores::forAgent($container, $this->createStub(SurfaceBroadcaster::class));
        self::assertInstanceOf(BroadcastingEventStore::class, $bridge);
        $live->recordModelCall('s', $call);
        SessionStores::forPromotion($container, $this->root)->recordModelCall('s', $call);
        $mixed = file_get_contents($this->log);
        self::assertStringStartsWith($prefix, $mixed);
        self::assertSame([1, 1, 2, 2], $this->versions());
        self::assertSame('delta', $this->lastRow()['codec']['messages']['mode']);
        self::assertSame('delta', $this->lastRow()['codec']['window']['mode']);

        file_put_contents($this->overlay, self::overlayWith(false));
        [$rollback, $third] = SessionStores::forAgent($container, null);
        self::assertNotSame($second, $third);
        self::assertFalse($this->visibleMode());
        $rollback->recordModelCall('s', $call);
        self::assertStringStartsWith($mixed, file_get_contents($this->log));
        self::assertSame([1, 1, 2, 2, 1], $this->versions());
        self::assertArrayNotHasKey('codec', $this->lastRow());
        $rows = (new FileEventStore($this->log))->replay(SessionStore::PREFIX . 's');
        foreach ([$original, $live, $rollback] as $reader) {
            self::assertSame('keep history', $reader->load('s')?->goal);
            self::assertEquals($rows, $reader->stream('s'));
        }
        foreach (\array_slice($rows, 1) as $event) {
            self::assertSame($call->toPayload(), $event->payload);
        }
    }

    public function testAnOptInDoesNotReplaceASuppliedStoreOrSink(): void
    {
        file_put_contents($this->app, '<?php ' . self::appWith(true));
        $container = $this->container();
        $events = new InMemoryEventStore();
        $sessions = new SessionStore($events);
        $container->registerService(SessionStore::class, $sessions);
        $container->registerService(EventStoreInterface::class, $events);
        self::assertSame([$sessions, $events], SessionStores::forAgent($container, null));
        SessionStores::forPromotion($container, $this->root)->start('s', 'injected');
        self::assertSame('injected', $sessions->load('s')?->goal);
        self::assertFileDoesNotExist($this->log);
    }

    private function assertWrites(bool $enabled): void
    {
        self::assertSame($enabled, $this->visibleMode());
        $sessions = SessionStores::forPromotion(new DIContainer(), $this->root);
        $sessions->recordModelCall('s', self::call());
        $sessions->recordModelCall('s', self::call());
        self::assertSame([$enabled ? 2 : 1], array_values(array_unique($this->versions())));
        if ($enabled) {
            self::assertSame('delta', $this->lastRow()['codec']['messages']['mode']);
        } else {
            self::assertArrayNotHasKey('v', $this->lastRow());
            self::assertArrayNotHasKey('codec', $this->lastRow());
        }
    }

    private function visibleMode(): bool
    {
        foreach (ConfigOperations::para($this->root)->operations() as $operation) {
            if ($operation->name === 'config') {
                return ($operation->handler)([])['config']['ledger']['writeV2'];
            }
        }
        self::fail('Missing config operation.');
    }

    private static function call(): ModelCallIntake
    {
        return ModelCallIntake::fromChannelPayload(
            'https://fixture.invalid',
            ['model' => 'fixture', 'messages' => [['role' => 'user', 'content' => str_repeat('message', 256)]]],
            window: [['role' => 'user', 'content' => str_repeat('window', 256), 'class' => 'turn']],
        );
    }

    private function container(): DIContainer
    {
        $container = new DIContainer();
        $kernel = Kernel::boot([
            'root' => $this->root,
            'container' => $container,
            'toolRegistry' => new ToolRegistry(new NullLogger()),
            'plugins' => [],
        ]);
        $container->registerService(Kernel::class, $kernel);

        return $container;
    }

    private static function appWith(mixed $value): string
    {
        return 'return ' . var_export(['agent' => ['ledger' => ['writeV2' => $value]]], true) . ';';
    }

    private static function overlayWith(mixed $value): string
    {
        return json_encode(['agent' => ['ledger' => ['writeV2' => $value]]], \JSON_THROW_ON_ERROR);
    }

    /** @return list<int> */
    private function versions(): array
    {
        return array_map(static fn (string $line): int => json_decode($line, true, flags: \JSON_THROW_ON_ERROR)['v'] ?? 1, file($this->log));
    }

    /** @return array<string, mixed> */
    private function lastRow(): array
    {
        $lines = file($this->log);

        return json_decode($lines[array_key_last($lines)], true, flags: \JSON_THROW_ON_ERROR);
    }
}
