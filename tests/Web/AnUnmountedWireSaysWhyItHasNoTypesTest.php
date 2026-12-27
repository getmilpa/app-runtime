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

namespace Milpa\AppRuntime\Tests\Web;

use Milpa\AppRuntime\Web\LivePlugin;
use Milpa\AppRuntime\Web\ScreenOperations;
use Milpa\AppRuntime\Web\ScreenStore;
use Milpa\AppRuntime\Web\Unmounted;
use Milpa\Command\Operation;
use Milpa\Container\DIContainer;
use Milpa\Runtime\Config;
use Milpa\Runtime\Kernel;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * An empty list of types says whether the house has none or cannot tell (greenhouse decisions/0674).
 *
 * With `LivePlugin` in the house and no `live.secret`, `screen:types` answered `{"types":[],"unavailable":[]}`: the
 * same answer as a house whose registry is empty. `screen:declare` did say why, one call later.
 *
 * @guards the reason and the remedy of an unmounted live wire, in the one place a caller looks for types
 *
 * @refuses an empty list with no reason, and any part of a configured secret in the answer
 *
 * @subject-in milpa/app-runtime
 */
#[CoversClass(ScreenOperations::class)]
#[CoversClass(Unmounted::class)]
final class AnUnmountedWireSaysWhyItHasNoTypesTest extends TestCase
{
    private string $root = '';

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/milpa-unmounted-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/var', 0o777, true);
    }

    protected function tearDown(): void
    {
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->root);
    }

    public function testWithoutASecretTheReasonAndTheRemedyAreSaid(): void
    {
        $answer = $this->types([]);

        self::assertSame([], $answer['types']);
        self::assertSame([], $answer['unavailable']);
        self::assertFalse($answer['operational'] ?? null);
        self::assertStringContainsString('has no secret', (string) ($answer['reason'] ?? ''));
        self::assertStringContainsString('--key=live.secret', (string) ($answer['remedy'] ?? ''), 'the key to declare is named');
        self::assertStringNotContainsString('--key=live.secret', (string) $answer['reason'], 'why and what to do are two answers');
    }

    /** The control: the same house with its secret answers the types it has, and nothing else changes in the answer. */
    public function testWithASecretTheTypesAreThereAndNothingIsExplained(): void
    {
        $answer = $this->types(['secret' => str_repeat('k', 32)]);

        self::assertTrue($answer['operational'] ?? null);
        self::assertContains('data-table', array_column($answer['types'], 'name'));
        self::assertSame(['types', 'unavailable', 'operational'], array_keys($answer));
    }

    public function testNoPartOfASecretIsEverInTheAnswer(): void
    {
        // Too short to sign with, so the wire is closed WITH a value there; and long enough, so it is open.
        foreach (['FAKE-SENTINEL' => false, 'FAKE-SENTINEL-' . str_repeat('x', 40) => true] as $secret => $mounted) {
            foreach (['screen:types' => [], 'screen:declare' => ['name' => 'probe']] as $operation => $input) {
                $answer = $this->call(['secret' => $secret], $operation, $input);
                self::assertSame($mounted, $answer['operational'] ?? $answer['ok'], $operation);
                self::assertStringNotContainsString('SENTINEL', (string) json_encode($answer), $operation);
            }
        }
    }

    /** `screen:declare` keeps the sentence it always said: the reason and the remedy, joined. */
    public function testTheRefusalOfADeclarationReadsAsBefore(): void
    {
        $refused = $this->call([], 'screen:declare', ['name' => 'probe']);

        self::assertFalse($refused['ok']);
        self::assertStringStartsWith('live screen registry is not mounted: the live wire has no secret, so it stayed closed on purpose — declare one (', $refused['error']);
    }

    /** A host that gives its reason as one sentence, or none at all, is still answered for. */
    public function testAHostThatOnlyHasASentenceOrNothingToSay(): void
    {
        $asked = fn (?\Closure $because): array => $this->ask((new ScreenOperations(
            new ScreenStore($this->root . '/var/screens.json'),
            registry: static fn (): null => null,
            unmountedBecause: $because,
        ))->operations(), 'screen:types', []);

        self::assertSame(['the wire is off', null], [$asked(static fn (): string => 'the wire is off')['reason'], $asked(static fn (): string => 'the wire is off')['remedy']]);
        foreach ([null, static fn (): ?string => null] as $silent) {
            self::assertFalse($asked($silent)['operational']);
            self::assertSame('live screen registry is not mounted', $asked($silent)['reason']);
        }
    }

    /**
     * @param array<string, mixed> $live
     *
     * @return array<string, mixed>
     */
    private function types(array $live): array
    {
        return $this->call($live, 'screen:types', []);
    }

    /**
     * @param array<string, mixed> $live
     * @param array<string, mixed> $input
     *
     * @return array<string, mixed>
     */
    private function call(array $live, string $name, array $input): array
    {
        $container = new DIContainer();
        $container->registerService(Config::class, new Config(['live' => $live]));
        $kernel = (new \ReflectionClass(Kernel::class))->newInstanceWithoutConstructor();
        foreach (['root' => $this->root, 'commands' => [], 'bootedPluginNames' => [], 'plugins' => []] as $property => $value) {
            (new \ReflectionProperty(Kernel::class, $property))->setValue($kernel, $value);
        }
        $container->registerService(Kernel::class, $kernel);
        $plugin = new LivePlugin($container);
        $plugin->boot();

        return $this->ask($plugin->operations(), $name, $input);
    }

    /**
     * @param list<Operation>      $operations
     * @param array<string, mixed> $input
     *
     * @return array<string, mixed>
     */
    private function ask(array $operations, string $name, array $input): array
    {
        foreach ($operations as $operation) {
            if ($operation->name === $name) {
                return ($operation->handler)($input);
            }
        }
        self::fail("{$name} is not offered");
    }
}
