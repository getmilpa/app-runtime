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

namespace Milpa\AppRuntime\Tests\Readiness;

use Milpa\AppRuntime\Operations\Conditions;
use Milpa\AppRuntime\Readiness\HouseReadiness;
use Milpa\AppRuntime\Readiness\Readiness;
use Milpa\AppRuntime\Readiness\ReadinessChecks;
use Milpa\AppRuntime\Readiness\ReadinessState;
use Milpa\Command\Effect\EffectProfile;
use Milpa\Command\Operation;
use Milpa\Container\DIContainer;
use Milpa\Interfaces\Di\DIContainerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * What an operation needs from this house is asked where the capability that needs it is brought (greenhouse
 * decisions/0674): by the name of a condition, on this machine, before anybody calls it.
 *
 * @guards the three states and what each one says is missing; one question per condition and per reading; the reason
 *         and the remedy on one line, without a secret of the house and without where the house lives
 *
 * @refuses a broken check that reads as a missing capability; a condition nobody checks that reads as missing; two
 *          checks under one name; the message, the file or the class path of what a check threw
 *
 * @subject-in milpa/app-runtime
 */
#[CoversClass(ReadinessChecks::class)]
#[CoversClass(HouseReadiness::class)]
#[CoversClass(Readiness::class)]
#[CoversClass(ReadinessState::class)]
final class ReadinessChecksTest extends TestCase
{
    private string $root = '';

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/milpa-ready-' . bin2hex(random_bytes(5));
        mkdir($this->root . '/.milpa', 0o777, true);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    public function testAnOperationIsOperativeWhenNothingItNeedsIsMissing(): void
    {
        $checks = new ReadinessChecks();
        $checks->register('water.on', static fn (): null => null);

        $house = $checks->of([self::operation('garden:wet', 'water.on'), self::operation('garden:look')], null);

        self::assertSame(['garden:wet', 'garden:look'], $house->in(ReadinessState::Operative));
        self::assertSame(['availability' => 'operativa'], $house->of('garden:wet')?->row());
        self::assertNull($house->of('garden:burn'), 'nobody declares it, so nothing is said of it');
    }

    public function testWhatIsMissingIsNamedWithItsReasonAndItsRemedy(): void
    {
        $checks = new ReadinessChecks();
        $checks->register('water.on', static fn (): array => ['reason' => 'the tap is closed', 'remedy' => 'open `tap.main`']);
        $checks->register('sun.up', static fn (): array => ['reason' => 'it is night']);

        $of = $checks->of([self::operation('garden:wet', 'water.on', 'sun.up')], null)->of('garden:wet');

        self::assertSame(['availability' => 'inoperante', 'missing' => [
            ['condition' => 'water.on', 'reason' => 'the tap is closed', 'remedy' => 'open `tap.main`'],
            ['condition' => 'sun.up', 'reason' => 'it is night', 'remedy' => null],
        ]], $of?->row());
    }

    /** What the operation judges by itself on each call — an argument, a grant — is not a fact about the house. */
    public function testAConditionNobodyChecksIsNotOneThatIsMissing(): void
    {
        $of = (new ReadinessChecks())->of([self::operation('garden:wet', 'plant-named')], null)->of('garden:wet');

        self::assertEquals(new Readiness(ReadinessState::Operative), $of);
    }

    /** @param \Closure(): mixed $check */
    #[DataProvider('broken')]
    public function testACheckThatBreaksLeavesTheStateUnknownAndSaysNothingItShouldNot(\Closure $check, string $kind): void
    {
        $checks = new ReadinessChecks();
        $checks->register('water.on', $check);

        $of = $checks->of([self::operation('garden:wet', 'water.on')], $this->root)->of('garden:wet');

        self::assertSame(ReadinessState::Unknown, $of?->state);
        self::assertSame([['condition' => 'water.on', 'reason' => "its check failed ({$kind}), so nobody here can tell", 'remedy' => null]], $of->missing);
    }

    /** @return iterable<string, array{\Closure(): mixed, string}> */
    public static function broken(): iterable
    {
        yield 'it throws, with a path and a value in what it says' => [static fn (): never => throw new \LogicException('/srv/private: FAKE-SENTINEL'), 'LogicException'];
        yield 'it throws a class that carries its file in its name' => [static fn (): never => throw new class ('x') extends \RuntimeException {}, 'RuntimeException@anonymous'];
        yield 'an error of the language' => [static fn (): int => \strlen(...[]), 'ArgumentCountError'];
        yield 'it answers something that is no answer' => [static fn (): bool => false, 'UnexpectedValueException'];
        yield 'it answers a reason that says nothing' => [static fn (): array => ['reason' => " \n"], 'UnexpectedValueException'];
        yield 'it answers bytes no log and no document can carry' => [static fn (): array => ['reason' => "r \xB1\x31"], 'UnexpectedValueException'];
        yield 'and in its remedy' => [static fn (): array => ['reason' => 'r', 'remedy' => "r \xB1\x31"], 'UnexpectedValueException'];
        yield 'it answers a remedy that is no text' => [static fn (): array => ['reason' => 'r', 'remedy' => ['a']], 'UnexpectedValueException'];
    }

    /** What is known to be missing decides, in either order, and what could not be asked is said beside it. */
    public function testWhatIsKnownToBeMissingWinsOverWhatNobodyCouldAsk(): void
    {
        $checks = new ReadinessChecks();
        $checks->register('water.on', static fn (): array => ['reason' => 'the tap is closed']);
        $checks->register('sun.up', static fn (): never => throw new \LogicException());

        $house = $checks->of([self::operation('a', 'water.on', 'sun.up'), self::operation('b', 'sun.up', 'water.on')], null);

        self::assertSame(['a', 'b'], $house->in(ReadinessState::Inoperative));
        self::assertSame(['water.on', 'sun.up'], array_column($house->of('a')->missing ?? [], 'condition'));
    }

    public function testEachConditionIsAskedOnceInAReadingAndAgainInTheNext(): void
    {
        $asked = 0;
        $checks = new ReadinessChecks();
        $checks->register('water.on', static function () use (&$asked): ?array {
            return ++$asked === 1 ? null : ['reason' => 'the tap is closed'];
        });
        $operations = [self::operation('a', 'water.on'), self::operation('b', 'water.on')];

        self::assertSame(['a', 'b'], $checks->of($operations, null)->in(ReadinessState::Operative));
        self::assertSame(['a', 'b'], $checks->of($operations, null)->in(ReadinessState::Inoperative), 'nothing is kept between two readings');
        self::assertSame(2, $asked);
    }

    /** Whoever writes a check may slip; what leaves here is one line, with no secret of the house and not where it lives. */
    public function testAReasonAndARemedyLeaveOnOneLineWithoutASecretOrTheHousesPath(): void
    {
        file_put_contents($this->root . '/.milpa/secrets.json', (string) json_encode(['live' => ['secret' => 'FAKE-SENTINEL-0123456789']]));
        $checks = new ReadinessChecks();
        $checks->register('water.on', fn (): array => [
            'reason' => "  the tap\n\tsaid FAKE-SENTINEL-0123456789 ",
            'remedy' => "write {$this->root}/config/tap.php\r\nand not FAKE-SENTINEL-0123456789",
        ]);

        $row = $checks->of([self::operation('garden:wet', 'water.on')], $this->root)->of('garden:wet')->missing[0] ?? null;

        self::assertSame(['condition' => 'water.on', 'reason' => 'the tap said [secret]', 'remedy' => 'write ./config/tap.php and not [secret]'], $row);
    }

    public function testTwoChecksUnderOneNameAreRefused(): void
    {
        $checks = new ReadinessChecks();
        $checks->register('water.on', static fn (): null => null);
        self::assertTrue($checks->knows('water.on'));
        self::assertFalse($checks->knows('sun.up'));

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('«water.on»');
        $checks->register('water.on', static fn (): null => null);
    }

    public function testAHouseHasOneSetOfChecks(): void
    {
        $container = new DIContainer();
        ReadinessChecks::in($container)->register('water.on', static fn (): null => null);

        self::assertTrue(ReadinessChecks::in($container)->knows('water.on'));
        self::assertFalse(ReadinessChecks::in(new DIContainer())->knows('water.on'));
    }

    /** The container of the family builds and keeps any class it is asked for. Not every container does. */
    public function testAContainerThatBuildsNothingByItselfHasOneSetToo(): void
    {
        $kept = [];
        $container = self::createStub(DIContainerInterface::class);
        $container->method('has')->willReturnCallback(static function (string $id) use (&$kept): bool {
            return isset($kept[$id]);
        });
        $container->method('get')->willReturnCallback(static function (string $id) use (&$kept): object {
            return $kept[$id];
        });
        $container->method('registerService')->willReturnCallback(static function (string $id, object $service) use (&$kept): void {
            $kept[$id] = $service;
        });
        ReadinessChecks::in($container)->register('water.on', static fn (): null => null);

        self::assertTrue(ReadinessChecks::in($container)->knows('water.on'));
    }

    /** Two names one spelling apart: the one that can be used is not hidden by the one that cannot. */
    public function testRenamedForASurfaceNoNameIsHiddenByAnotherOne(): void
    {
        $off = new Readiness(ReadinessState::Inoperative, [['condition' => 'c', 'reason' => 'r', 'remedy' => null]]);
        $on = new Readiness(ReadinessState::Operative);
        $spelled = static fn (string $name): string => strtr($name, ':.', '__');

        foreach ([['a:b' => $off, 'a.b' => $on, 'c:d' => $off], ['a.b' => $on, 'a:b' => $off, 'c:d' => $off]] as $states) {
            $house = (new HouseReadiness($states))->named($spelled);
            self::assertSame(['a_b'], $house->in(ReadinessState::Operative));
            self::assertSame(['c_d'], $house->in(ReadinessState::Inoperative));
        }
    }

    /** What several operations lack is said once, with who lacks it. */
    public function testACauseIsSaidOnceWithEveryOperationThatLacksIt(): void
    {
        $tap = ['condition' => 'water.on', 'reason' => 'the tap is closed', 'remedy' => 'open it'];
        $sun = ['condition' => 'sun.up', 'reason' => 'it is night', 'remedy' => null];
        $house = new HouseReadiness([
            'a' => new Readiness(ReadinessState::Inoperative, [$tap]),
            'b' => new Readiness(ReadinessState::Inoperative, [$tap, $sun]),
            'c' => new Readiness(ReadinessState::Unknown, [$sun]),
            'd' => new Readiness(ReadinessState::Operative),
        ]);

        self::assertSame([$tap + ['operations' => ['a', 'b']], $sun + ['operations' => ['b']]], $house->causes(ReadinessState::Inoperative));
        self::assertSame([$sun + ['operations' => ['c']]], $house->causes(ReadinessState::Unknown));
        self::assertSame([], $house->causes(ReadinessState::Operative));
        self::assertSame([
            'operativa' => ['d'],
            'inoperante' => [['name' => 'a', 'missing' => [$tap]], ['name' => 'b', 'missing' => [$tap, $sun]]],
            'desconocida' => [['name' => 'c', 'missing' => [$sun]]],
        ], $house->toArray());
    }

    public function testTheSentenceOfWhatIsNotOfferedIsOneLineAndNoneWhenNothingIsMissing(): void
    {
        self::assertSame('', (new HouseReadiness(['a' => new Readiness(ReadinessState::Operative), 'b' => new Readiness(ReadinessState::Unknown)]))->sentence());

        $said = (new HouseReadiness([
            'a' => new Readiness(ReadinessState::Inoperative, [['condition' => 'water.on', 'reason' => 'the tap is closed', 'remedy' => 'open it']]),
            'b' => new Readiness(ReadinessState::Inoperative, [['condition' => 'sun.up', 'reason' => 'it is night', 'remedy' => null]]),
        ]))->sentence();

        self::assertStringStartsWith(HouseReadiness::NOT_WORKING, $said);
        self::assertStringContainsString('a (water.on: the tap is closed — remedy: open it); b (sun.up: it is night)', $said);
        self::assertStringNotContainsString("\n", $said);
    }

    private static function operation(string $name, string ...$needs): Operation
    {
        return new Operation(
            name: $name,
            description: "What {$name} does.",
            handler: static fn (): array => ['ok' => true],
            effects: EffectProfile::readOnly(),
            preconditions: Conditions::of(array_fill_keys($needs, 'it holds')),
        );
    }
}
