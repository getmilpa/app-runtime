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

namespace Milpa\AppRuntime\Tests\Console;

use Milpa\AppRuntime\Console\ConsoleSigner;
use Milpa\AppRuntime\Console\UnsignedDoor;
use Milpa\Command\Operation;
use PHPUnit\Framework\TestCase;

/** The door of the surfaces that sign nothing: what reads runs, and what lasts is told how it is signed. */
final class UnsignedDoorTest extends TestCase
{
    use OpensAConsole;

    /** @var list<array<string, mixed>> what reached the operation */
    private array $ran = [];

    /** @param array<string, mixed> $input */
    private function through(Operation $operation, array $input = [], bool $judgedAfter = false): mixed
    {
        $house = $this->house($operation);

        return (new UnsignedDoor($house, new ConsoleSigner($house, null, null)))->through('coa shell', $operation, $input, function (array $given): string {
            $this->ran[] = $given;

            return 'it ran';
        }, judgedAfter: $judgedAfter);
    }

    public function testWhatReadsRunsWithTheInputItWasGiven(): void
    {
        self::assertSame('it ran', $this->through($this->operation('shelf.read'), ['a' => 1]));
        self::assertSame([['a' => 1]], $this->ran);
    }

    public function testWhatLastsIsRefusedWithTheLineThatSignsIt(): void
    {
        $refused = $this->through($this->operation('shelf.put', lasting: true), ['name' => 'x y']);

        self::assertIsArray($refused);
        self::assertSame([false, 'unsigned'], [$refused['ok'], $refused['refused']]);
        self::assertStringContainsString('coa shell', $refused['error']);
        self::assertStringContainsString('shelf:put', (string) $refused['sign']);
        self::assertStringContainsString('--sign', (string) $refused['sign']);
        self::assertSame([], $this->ran);
    }

    public function testATokenRunsWhatItsScopesAdmitAndIsNeverToldToSignWhatTheyDoNot(): void
    {
        $write = new Operation(name: 'shelf.put', description: 'd', handler: static fn (): array => [], mutating: true, scopes: ['shelf:write'], effects: $this->operation('x', lasting: true)->effects);
        $erase = new Operation(name: 'shelf.erase', description: 'd', handler: static fn (): array => [], mutating: true, scopes: ['shelf:erase'], effects: $write->effects);
        putenv('MILPA_TOKEN=tk-write');

        self::assertSame('it ran', $this->through($write));
        $refused = $this->through($erase);
        self::assertIsArray($refused);
        self::assertSame(['ok', 'error'], array_keys($refused));
        self::assertStringContainsString('shelf:erase', $refused['error']);
        self::assertSame('it ran', $this->through($erase, judgedAfter: true), 'a surface whose own gate judges after it is not judged twice');
    }

    public function testATokenIsNoConsent(): void
    {
        putenv('MILPA_TOKEN=tk-write');

        $refused = $this->through($this->operation('shelf.burn', lasting: true, confirmed: true));

        self::assertIsArray($refused);
        self::assertSame('consent', $refused['refused']);
        self::assertSame([], $this->ran);
    }
}
