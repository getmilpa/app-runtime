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

namespace Milpa\AppRuntime\Tests\Agent;

use Milpa\Agent\AutonomyMode;
use Milpa\AppRuntime\Agent\CapabilityExercise;
use PHPUnit\Framework\Attributes\DataProvider;

/** A changed goal cannot retire an outstanding exercise of a landed capability. */
final class ObservedCapabilityDebtTest extends ClosureHistoryTestCase
{
    /** Even on a single-objective goal writing a route, an unfilled operation scaffold beside that route blocks closure. */
    public function testAnUnwholeCapabilityBesideAWrittenRouteBlocksClosure(): void
    {
        $this->store->start('s', self::SINGLE_GOAL, AutonomyMode::Auto);
        $this->trial('make', ['what' => 'operation', 'plugin' => 'Rentals', 'name' => 'BookProperty'], [self::OP_FILE => 'added']);
        $seq = $this->promote([self::OP_FILE, 'src/Plugins/Rentals/Rentals.php'], $this->wholeOperations(), [$this->served('/ping')]);

        $closure = $this->verdict();

        self::assertFalse($closure['verified']);
        self::assertStringContainsString(
            "the house observed «Rentals» declaring 1 operation, 1 of them still the scaffold «make» landed (seq {$seq}): rentals:book — fill it with implement",
            implode('; ', $closure['reasons']),
        );

        // Negative control: filling that operation scaffold clears the block and lets GET /ping close.
        $this->trial('implement', ['plugin' => 'Rentals', 'class' => 'BookProperty'], [self::OP_FILE => 'modified']);
        $this->promote([self::OP_FILE], $this->wholeOperations(), [$this->served('/ping')]);

        self::assertTrue($this->verdict()['verified'], implode('; ', $this->verdict()['reasons']));
    }

    /** A capability previously seen throwing still holds closure when a written route is served after a change. */
    public function testACapabilityThatThrewBesideAWrittenRouteRemainsOwed(): void
    {
        $this->store->start('s', self::SINGLE_GOAL, AutonomyMode::Auto);
        $first = $this->promotePingAndRentals($this->wholeOperations());
        CapabilityExercise::record($this->events, 's', ['subject' => 'Rentals', 'seq' => $first], [
            'exercised' => 'threw',
            'operations' => 1,
            'calls' => 1,
            'answered' => 0,
            'refused' => 0,
            'threw' => 1,
            'thrown' => [['operation' => 'rentals:book', 'class' => 'RuntimeException', 'kind' => 'app', 'line' => 'broken booking']],
        ]);

        $whileThrew = $this->verdict();
        self::assertFalse($whileThrew['verified']);
        self::assertStringContainsString('«rentals:book» threw RuntimeException: broken booking', $whileThrew['reasons'][0]);

        $this->promotePingAndRentals($this->wholeOperations());
        $owed = $this->verdict();
        self::assertFalse($owed['verified']);
        self::assertStringContainsString('it does not close on what it last saw throw', $owed['reasons'][0]);
        self::assertTrue($owed['houseOwes']['holdsAlone'] ?? false);

        // Recovery through CapabilityExercise::atTheEnd pays what was owed and restores closure.
        $recovered = CapabilityExercise::atTheEnd(
            $this->events,
            's',
            fn (): array => $this->verdict(),
            static fn (): array => ['exercised' => 'ran', 'operations' => 1, 'calls' => 1, 'answered' => 1, 'refused' => 0, 'threw' => 0, 'thrown' => []],
        );
        self::assertTrue($recovered['verified'], implode('; ', $recovered['reasons']));
    }

    /** When both an owed capability and multi-objective missing todos apply, owed stays first and holdsAlone is false. */
    public function testOwedCapabilityBesideMultiObjectiveAskOrdersOwedFirstWithHoldsAloneFalse(): void
    {
        $this->store->start('s', self::MULTI_GOAL, AutonomyMode::Auto);
        $first = $this->promotePingAndRentals($this->wholeOperations());
        CapabilityExercise::record($this->events, 's', ['subject' => 'Rentals', 'seq' => $first], [
            'exercised' => 'threw',
            'operations' => 1,
            'calls' => 1,
            'answered' => 0,
            'refused' => 0,
            'threw' => 1,
            'thrown' => [['operation' => 'rentals:book', 'class' => 'RuntimeException', 'kind' => 'app', 'line' => 'broken']],
        ]);
        $this->promotePingAndRentals($this->wholeOperations());

        $verdict = $this->verdict();
        self::assertFalse($verdict['verified']);
        self::assertFalse($verdict['houseOwes']['holdsAlone'] ?? true);
        self::assertStringContainsString('it does not close on what it last saw throw', $verdict['reasons'][0]);
        self::assertStringContainsString('lists 4 objectives', $verdict['reasons'][1] ?? '');
    }

    /** Negative control for P0: an unrelated broken plugin swept in via config/plugins.php never deadlocks a route goal. */
    public function testUnrelatedBrokenPluginInHouseDoesNotDeadlockAWrittenRouteGoal(): void
    {
        $this->store->start('s', self::SINGLE_GOAL, AutonomyMode::Auto);
        $this->trial('plugins_register', ['name' => 'Rentals'], ['config/plugins.php' => 'modified']);
        $this->store->recordToolCall('s', 'sandbox_promote', ['workspace' => 'w' . $this->trials], (string) json_encode([
            'ok' => true,
            'promoted' => ['config/plugins.php'],
            'evidence' => [
                'predicate' => 'promoted',
                'subject' => 'w' . $this->trials,
                'environment' => ['kind' => 'house'],
                'from' => ['kind' => 'trial', 'workspace' => 'w' . $this->trials],
                'paths' => ['config/plugins.php'],
            ],
            'capabilities' => [[
                'predicate' => 'declared',
                'subject' => 'LegacyTools',
                'environment' => ['kind' => 'house'],
                'operations' => [['name' => 'legacy:run', 'file' => 'src/Plugins/LegacyTools/Run.php', 'mutating' => true, 'effects' => false, 'scoped' => false]],
            ]],
        ]), mutating: true);

        $this->promotePingAndRentals($this->wholeOperations());

        self::assertTrue($this->verdict()['verified'], implode('; ', $this->verdict()['reasons']));
    }

    #[DataProvider('newGoals')]
    public function testChangingTheGoalDoesNotForgetAnOutstandingExercise(string $next, bool $alone): void
    {
        $this->store->start('s', 'Build Rentals', AutonomyMode::Auto);
        $this->store->recordTurn('s', 'user', 'Build Rentals');
        $this->trial('implement', ['plugin' => 'Rentals', 'class' => 'BookProperty'], [self::OP_FILE => 'modified']);
        $first = $this->promote([self::OP_FILE], $this->wholeOperations(), []);
        $declaration = ['subject' => 'Rentals', 'seq' => $first];
        CapabilityExercise::record($this->events, 's', $declaration, [
            'exercised' => 'threw', 'operations' => 1, 'calls' => 1, 'threw' => 1,
            'thrown' => [['operation' => 'rentals:book', 'class' => 'RuntimeException', 'kind' => 'app', 'line' => 'broken booking']],
        ]);
        self::assertFalse($this->verdict()['verified']);

        $this->store->setGoal('s', $next);
        $this->landUnrelatedPing();
        // A stale receipt cannot pay the debt.
        CapabilityExercise::record($this->events, 's', ['subject' => 'Rentals', 'seq' => $first - 1], ['exercised' => 'ran']);
        $owed = $this->verdict();
        self::assertFalse($owed['verified']);
        self::assertSame($alone, $owed['houseOwes']['holdsAlone']);
        self::assertSame($first, $owed['houseOwes']['capabilities'][0]['seq']);
        self::assertSame('Rentals', $owed['houseOwes']['capabilities'][0]['subject']);
        $attempted = [];
        $after = CapabilityExercise::atTheEnd(
            $this->events,
            's',
            fn (): array => $this->verdict(),
            static function (string $subject, int $seq) use (&$attempted): array {
                $attempted[] = [$subject, $seq];

                return ['exercised' => 'ran', 'operations' => 1, 'calls' => 1, 'answered' => 1, 'refused' => 0, 'threw' => 0];
            },
        );
        self::assertSame($alone ? [['Rentals', $first]] : [], $attempted);
        self::assertSame($alone, $after['verified']);
    }

    /** @return iterable<string, array{string, bool}> */
    public static function newGoals(): iterable
    {
        yield 'in words' => ['Build a ping endpoint', true];
        yield 'explicit' => ['Build GET /ping', true];
        yield 'other outstanding work' => ["+ Build GET /ping\n+ Build a report", false];
    }

    private function landUnrelatedPing(): void
    {
        $path = 'src/Plugins/Ping/Controllers/PingController.php';
        $this->trial('implement', ['plugin' => 'Ping'], [$path => 'added']);
        $this->store->recordToolCall('s', 'sandbox_promote', ['workspace' => 'w2'], (string) json_encode([
            'ok' => true, 'promoted' => [$path], 'observed' => [$this->served('/ping')],
            'evidence' => ['predicate' => 'promoted', 'from' => ['workspace' => 'w2'], 'environment' => ['kind' => 'house']],
        ]), mutating: true);
    }

    #[DataProvider('pluginLandings')]
    public function testOnlyTheLandedPluginHoldsTheRoute(string $registered, array $paths, bool $shouldClose): void
    {
        $this->store->start('s', self::SINGLE_GOAL, AutonomyMode::Auto);
        $this->trial('plugins_register', ['name' => $registered], ['config/plugins.php' => 'modified']);
        $broken = $this->wholeOperations();
        $broken[0]['effects'] = false;
        $this->promote($paths, $broken, [$this->served('/ping')]);

        $verdict = $this->verdict();
        self::assertSame($shouldClose, $verdict['verified']);
        if (!$shouldClose) {
            self::assertStringContainsString('declaring no effects', implode(' ', $verdict['reasons']));
        }
    }

    /** @return iterable<string, array{string, list<string>, bool}> */
    public static function pluginLandings(): iterable
    {
        yield 'registered Rentals' => ['Rentals', ['config/plugins.php'], false];
        yield 'qualified registration' => ['App\\Plugins\\Rentals\\Rentals', ['config/plugins.php'], false];
        yield 'rooted registration' => ['\\App\\Plugins\\Rentals\\Rentals', ['config/plugins.php'], false];
        yield 'foreign qualified registration' => ['App\\Plugins\\Other\\Other', ['config/plugins.php'], true];
        yield 'qualified registration did not land' => ['App\\Plugins\\Rentals\\Rentals', ['src/Plugins/Ping/Ping.php'], true];
        yield 'another registration observes all plugins' => ['Other', ['config/plugins.php'], true];
        yield 'source beyond recorded writers' => ['Other', ['config/plugins.php', self::OP_FILE], false];
        yield 'test beyond recorded writers' => ['Other', ['tests/Plugins/Rentals/BookTest.php'], false];
        yield 'an embedded example is not a plugin' => ['Other', ['docs/src/Plugins/Rentals/Example.php'], true];
        yield 'registration was not promoted' => ['Rentals', ['src/Plugins/Ping/Ping.php'], true];
    }

    public function testARealExerciseOfAPreviouslyNamedPluginOutlivesTheGoalThatSelectedIt(): void
    {
        $this->store->start('s', 'Build Rentals', AutonomyMode::Auto);
        $this->store->recordTurn('s', 'user', 'Build Rentals');
        // A registry edit observes every plugin. Only Rentals is named, so only it is exercised.
        $this->trial('plugins_register', ['name' => 'Other'], ['config/plugins.php' => 'modified']);
        $seq = $this->promote(['config/plugins.php'], $this->wholeOperations(), []);
        $failed = CapabilityExercise::atTheEnd(
            $this->events,
            's',
            fn (): array => $this->verdict(),
            static function (string $subject, int $observed) use ($seq): array {
                self::assertSame(['Rentals', $seq], [$subject, $observed]);

                return ['exercised' => 'threw', 'operations' => 1, 'calls' => 1, 'threw' => 1,
                    'thrown' => [['operation' => 'rentals:book', 'class' => 'RuntimeException', 'line' => 'broken booking']]];
            },
        );
        self::assertFalse($failed['verified']);
        self::assertStringContainsString('broken booking', implode(' ', $failed['reasons']));

        $this->store->setGoal('s', 'Build a ping endpoint');
        $this->landUnrelatedPing();
        $owed = $this->verdict();
        self::assertFalse($owed['verified']);
        self::assertTrue($owed['houseOwes']['holdsAlone']);
        self::assertSame($seq, $owed['houseOwes']['capabilities'][0]['seq']);

        $paid = CapabilityExercise::atTheEnd(
            $this->events,
            's',
            fn (): array => $this->verdict(),
            static fn (): array => ['exercised' => 'ran', 'operations' => 1, 'calls' => 1, 'answered' => 1, 'refused' => 0, 'threw' => 0],
        );
        self::assertTrue($paid['verified']);
    }

    /** @param array<string, mixed> $arguments */
    #[DataProvider('directRegistrations')]
    public function testDirectRegistrationWithoutAPathReceiptUsesTheRegisteredName(string $tool, array $arguments, bool $closes): void
    {
        $this->store->start('s', self::SINGLE_GOAL, AutonomyMode::Auto);
        $this->store->recordToolCall('s', $tool, $arguments, '{"ok":true}', mutating: true);
        $broken = $this->wholeOperations();
        $broken[0]['effects'] = false;
        $this->promote(['src/Plugins/Ping/Ping.php'], $broken, [$this->served('/ping')]);

        $verdict = $this->verdict();
        self::assertSame($closes, $verdict['verified']);
        if (!$closes) {
            self::assertStringContainsString('declaring no effects', implode(' ', $verdict['reasons']));
        }
    }

    /** @return iterable<string, array{string, array<string, mixed>, bool}> */
    public static function directRegistrations(): iterable
    {
        yield 'short name' => ['plugins_register', ['name' => 'Rentals'], false];
        yield 'qualified name' => ['plugins.register', ['name' => 'App\\Plugins\\Rentals\\Rentals'], false];
        yield 'fallback' => ['plugins:register', ['plugin' => 'Rentals'], false];
        yield 'name wins' => ['plugins_register', ['name' => 'Other', 'plugin' => 'Rentals'], true];
        yield 'not a registration' => ['edit', ['name' => 'Rentals'], true];
        yield 'malformed name' => ['plugins_register', ['name' => []], true];
        yield 'no wildcard' => ['plugins_register', ['name' => '*'], true];
        yield 'line break is not part of a name' => ['plugins_register', ['name' => "App\\Plugins\\Rentals\\Rentals\n"], true];
    }

    public function testAnIncompletePromotionIsNotADirectRegistration(): void
    {
        $this->store->start('s', self::SINGLE_GOAL, AutonomyMode::Auto);
        $this->store->recordToolCall('s', 'plugins_register', ['name' => 'Rentals'], (string) json_encode([
            'ran_in_trial' => true, 'applied' => false, 'workspace' => 'w0', 'output' => ['ok' => true],
        ]), mutating: true);
        $this->store->recordToolCall('s', 'sandbox_promote', ['workspace' => 'w0'], (string) json_encode([
            'ok' => true,
            'evidence' => ['predicate' => 'promoted', 'from' => ['workspace' => 'w0'], 'environment' => ['kind' => 'house']],
        ]), mutating: true);
        $broken = $this->wholeOperations();
        $broken[0]['effects'] = false;
        $this->promote(['src/Plugins/Ping/Ping.php'], $broken, [$this->served('/ping')]);

        self::assertTrue($this->verdict()['verified'], implode(' ', $this->verdict()['reasons']));
    }
}
