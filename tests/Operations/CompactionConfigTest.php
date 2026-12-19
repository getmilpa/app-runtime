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

namespace Milpa\AppRuntime\Tests\Operations;

use Milpa\AppRuntime\Config\AgentKeys;
use Milpa\AppRuntime\Operations\AgentOperations;
use Milpa\Container\DIContainer;
use Milpa\Interfaces\Di\DIContainerInterface;
use Milpa\Runtime\Config;
use PHPUnit\Framework\TestCase;

/**
 * The compaction the app declares is the compaction the app reads.
 *
 * `AgentKeys` declares `agent.compaction` as `array{maxTurns?: int, keepLast?: int}`, and `coa config`
 * prints exactly that to whoever is configuring the app. The bridge that builds the `Compactor` read
 * `keepRecent` instead — the name of the LIBRARY's constructor parameter, which is legitimate where it
 * lives and wrong here.
 *
 * It was not cosmetic. `Compactor::shouldCompact()` requires `maxTurns > keepRecent`, so a key nobody
 * could set left it at its default of 12, and anyone lowering `maxTurns` below that SILENTLY DISABLED
 * COMPACTION. Measured on cattle (greenhouse `evidence/0218`): with the declared key, zero compactions
 * in fourteen turns; with the read key, four. Nothing fails and nothing warns — the window just grows
 * until the provider refuses it, which is the mid-session death this code exists to prevent.
 *
 * `decisions/0038`: the public name wins, because changing it to match the implementation would let
 * the bug legislate. And BOTH are not accepted — two spellings for one decision end up being two
 * contracts (`evidence/0141`), and here it would invent the second key while fixing the first.
 *
 * @internal
 */
final class CompactionConfigTest extends TestCase
{
    /** The declared key is the one the bridge honours. */
    public function testTheDeclaredKeyIsTheOneThatConfiguresCompaction(): void
    {
        $compactor = $this->compactorFor(['maxTurns' => 6, 'keepLast' => 2]);

        self::assertSame(6, $this->readInt($compactor, 'maxTurns'));
        self::assertSame(2, $this->readInt($compactor, 'keepRecent'), 'keepLast configures what the Compactor calls keepRecent');
    }

    /**
     * AND THE GUARD THAT MADE IT DANGEROUS holds with the declared key.
     *
     * `maxTurns > keepRecent` is what decides whether compaction can ever fire. With the bridge broken
     * this comparison silently answered 6 > 12 = false.
     */
    public function testALoweredCeilingCanStillCompact(): void
    {
        $compactor = $this->compactorFor(['maxTurns' => 6, 'keepLast' => 2]);

        self::assertGreaterThan(
            $this->readInt($compactor, 'keepRecent'),
            $this->readInt($compactor, 'maxTurns'),
            'a lowered maxTurns must still leave room to compact, or compaction is off and says nothing',
        );
    }

    /** An unset key keeps the defaults rather than inventing a number. */
    public function testWithoutConfigurationTheDefaultsStand(): void
    {
        $compactor = $this->compactorFor(null);

        self::assertSame(40, $this->readInt($compactor, 'maxTurns'));
        self::assertSame(12, $this->readInt($compactor, 'keepRecent'));
    }

    public function testEachResolutionUsesTheCurrentTypedServiceOrTheDefaults(): void
    {
        $container = $this->createMock(DIContainerInterface::class);
        $container->expects(self::exactly(3))->method('has')->with(Config::class)->willReturn(false, true, true);
        $container->expects(self::exactly(2))->method('get')->with(Config::class)->willReturn(
            new Config(['agent' => ['compaction' => ['keepLast' => 3]]]),
            new \stdClass(),
        );
        $operations = new AgentOperations($container);
        $method = new \ReflectionMethod($operations, 'compactor');

        foreach ([12, 3, 12] as $keep) {
            self::assertSame($keep, $this->readInt($method->invoke($operations), 'keepRecent'));
        }
    }

    /** The declaration this test is defending actually says `keepLast`. */
    public function testTheDeclarationStillNamesKeepLast(): void
    {
        $declarado = (string) \json_encode(AgentKeys::todas()['agent.compaction'] ?? []);

        self::assertStringContainsString('keepLast', $declarado);
        self::assertStringNotContainsString('keepRecent', $declarado, 'the config contract has one name, not two');
    }

    /** @param array<string, mixed>|null $ajustes */
    private function compactorFor(?array $ajustes): object
    {
        $container = new DIContainer();
        $container->registerService(Config::class, new Config(
            $ajustes === null ? [] : ['agent' => ['compaction' => $ajustes]],
        ));
        $operations = new AgentOperations($container);

        return (new \ReflectionMethod($operations, 'compactor'))->invoke($operations);
    }

    private function readInt(object $compactor, string $prop): int
    {
        return (int) (new \ReflectionProperty($compactor, $prop))->getValue($compactor);
    }
}
