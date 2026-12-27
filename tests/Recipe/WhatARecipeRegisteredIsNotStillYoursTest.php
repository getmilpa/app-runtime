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

namespace Milpa\AppRuntime\Tests\Recipe;

use Milpa\Agent\SessionStore;
use Milpa\AppRuntime\Agent\GovernedExecutor;
use Milpa\AppRuntime\Recipe\Recipe;
use Milpa\AppRuntime\Recipe\RecipeDriver;
use Milpa\AppRuntime\Recipe\RecipeRemaining;
use Milpa\EventStore\InMemoryEventStore;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * `make` asks a person to register the plugin it wrote, and a recipe goes on to register it. What the run did is not
 * still theirs; what it did not do is said word for word.
 *
 * @subject-in milpa/app-runtime
 */
final class WhatARecipeRegisteredIsNotStillYoursTest extends TestCase
{
    /** @return iterable<string, array{string, string}> what a step said, and what is left of it once Shop is registered */
    public static function said(): iterable
    {
        $new = self::notice('Shop');
        $listed = self::advice('Shop');

        yield 'nothing else' => [$new, ''];
        yield 'the advice alone' => [$listed, ''];
        yield 'both' => ["{$new} {$listed}\n", ''];
        yield 'what comes after' => ["{$new} Its boot() builds the Item repository.", 'Its boot() builds the Item repository.'];
        yield 'what comes before' => ["Wired. {$new}", 'Wired.'];
        yield 'what is around' => ["Wired. {$new} Then run `db:migrate`.", 'Wired. Then run `db:migrate`.'];
        yield 'a paragraph between two' => ["First.\n\n{$new}\n\nSecond.", "First.\n\nSecond."];
        yield 'a header with nothing left' => [
            "Entity/repository wiring (from make:entity's own generator):\n{$new}\n\nController/route wiring:\n{$new} Its routes() lists five.",
            "Controller/route wiring:\nIts routes() lists five.",
        ];
        yield 'two headers with nothing left' => ["One:\n{$new}\n\nTwo:\n{$listed}\n", ''];
        yield 'a header whose next line is still there' => ["Wiring:\n{$new}\nAdd the route.", "Wiring:\nAdd the route."];
        yield 'a header that never had it' => ["{$new}\n\nAdd this by hand:\n\n    \$a = 1;\n        \$b = 2;", "Add this by hand:\n\n    \$a = 1;\n        \$b = 2;"];
    }

    #[DataProvider('said')]
    public function testWhatTheRunDidIsTakenOutAndTheRestStays(string $guidance, string $left): void
    {
        $other = ['operation' => 'make', 'guidance' => ' Untouched.  '];

        self::assertSame(
            [...($left === '' ? [] : [['operation' => 'make', 'guidance' => $left]]), $other],
            RecipeRemaining::filterRegistered([['operation' => 'make', 'guidance' => $guidance], $other], ['Desk', 'Shop']),
        );
    }

    /** @return iterable<string, array{string, list<string>}> what a step said, and the plugins the run registered */
    public static function stillYours(): iterable
    {
        yield 'nothing was registered' => [self::notice('Shop') . "  \n", []];
        yield 'another plugin was' => [self::notice('Shop') . ' ' . self::advice('Shop'), ['Desk']];
        yield 'one whose name starts like it' => [self::notice('Shop'), ['Sho', 'Shopping']];
        yield 'one whose name is in it' => [self::notice('Shopping') . ' ' . self::advice('Shopping'), ['Shop']];
        yield 'another case' => [self::notice('Shop') . ' ', ['shop']];
        yield 'other words' => ['Register Shop: run `plugins.register` with name=Shop.', ['Shop']];
        yield 'a name that is a pattern' => [self::notice('Shop'), ['.*', '']];
    }

    /** @param list<string> $registered */
    #[DataProvider('stillYours')]
    public function testWhatNobodyDidIsSaidWordForWord(string $guidance, array $registered): void
    {
        $remaining = [['operation' => 'make', 'guidance' => $guidance]];

        self::assertSame($remaining, RecipeRemaining::filterRegistered($remaining, $registered));
    }

    public function testARunThatRegistersThePluginDoesNotAskForItAgain(): void
    {
        self::assertSame([['operation' => 'make', 'guidance' => 'Its boot() is yours.']], $this->remaining('Shop', ['ok' => true]));
        self::assertSame([['operation' => 'make', 'guidance' => 'Its boot() is yours.']], $this->remaining('App\\Plugins\\Shop\\Shop', ['ok' => true]));
    }

    /** The control: registering another one, or being told no, leaves the notice as it was. */
    public function testARunThatDoesNotRegisterItStillAsks(): void
    {
        $asked = [['operation' => 'make', 'guidance' => self::notice('Shop') . ' Its boot() is yours.']];

        self::assertSame($asked, $this->remaining('Desk', ['ok' => true]));
        self::assertSame($asked, $this->remaining('Shop', ['ok' => 'yes']));
        self::assertSame($asked, $this->remaining('Shop', 'registered'));
        self::assertSame($asked, $this->remaining(null, ['ok' => true]));
        self::assertSame($asked, $this->remaining('Shop', ['ok' => true], 'plugins.verify'));
    }

    /** @return list<array{operation: string, guidance: string}>|null */
    private function remaining(?string $name, mixed $answer, string $operation = 'plugins.register'): ?array
    {
        $executor = new class ($answer, self::notice('Shop')) implements GovernedExecutor {
            public function __construct(private readonly mixed $answer, private readonly string $notice)
            {
            }

            public function callTool(string $operation, array $arguments): mixed
            {
                return $operation === 'make' ? ['ok' => true, 'guidance' => $this->notice . ' Its boot() is yours.'] : $this->answer;
            }
        };
        $result = (new RecipeDriver())->apply(
            Recipe::fromArray('demo', ['work' => [['op' => 'make', 'args' => ['what' => 'crud']], ['op' => $operation, 'args' => array_filter(['name' => $name])]]]),
            $executor,
            new SessionStore(new InMemoryEventStore()),
            'recipe:demo',
            static fn (): array => ['verdict' => 'founded', 'domain' => 'demo'],
            static fn (): array => [],
        );
        self::assertTrue($result['applied'], (string) json_encode($result));

        return $result['remaining'] ?? null;
    }

    /** What the generators of `make` say, word for word. */
    private static function notice(string $plugin): string
    {
        return "New plugin — register it so the kernel boots it: run `plugins.register` with name={$plugin} (it lists {$plugin}::class in config/plugins.php).";
    }

    /** What its postcondition says. */
    private static function advice(string $plugin): string
    {
        return "plugin not yet listed in config/plugins.php — register it with `plugins.register` name={$plugin} (make leaves this activation to you)";
    }
}
