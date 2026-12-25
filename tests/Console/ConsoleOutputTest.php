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

use Milpa\AppRuntime\Console\ConsoleOutput;
use Milpa\AppRuntime\Console\UnconfinedAcceptance;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** One line at a time on the standard output, the refusal that ends a command, and the words a person accepts a risk with. */
final class ConsoleOutputTest extends TestCase
{
    public function testARefusalPrintsItsLinesAndFails(): void
    {
        $this->expectOutputString("one\ntwo\n");

        self::assertSame(1, ConsoleOutput::refused(['one', 'two']));
    }

    public function testAValueReadsAsItIsOrAsJson(): void
    {
        self::assertSame('7', ConsoleOutput::value(7));
        self::assertSame('1', ConsoleOutput::value(true));
        self::assertSame('', ConsoleOutput::value(false));
        self::assertSame('["a"]', ConsoleOutput::value(['a']));
        self::assertSame('null', ConsoleOutput::value(null));
    }

    /**
     * @param list<string>                  $typed
     * @param array{0: ?string, 1: ?string} $read
     */
    #[DataProvider('acceptances')]
    public function testTheWordsAreReadOnceAndOnlyAfterTheirEqualsSign(array $typed, array $read): void
    {
        self::assertSame($read[0], UnconfinedAcceptance::in($typed)[0]);
        $read[1] === null
            ? self::assertNull(UnconfinedAcceptance::in($typed)[1])
            : self::assertStringContainsString($read[1], (string) UnconfinedAcceptance::in($typed)[1]);
    }

    /** @return iterable<string, array{list<string>, array{0: ?string, 1: ?string}}> */
    public static function acceptances(): iterable
    {
        yield 'nothing said' => [['milpa/core', '--dry-run'], [null, null]];
        yield 'said' => [['--accept-unconfined=my laptop', 'milpa/core'], ['my laptop', null]];
        yield 'said with nothing in it' => [['--accept-unconfined='], ['', null]];
        yield 'without its words' => [['--accept-unconfined', 'my laptop'], [null, 'takes its words after "="']];
        yield 'twice' => [['--accept-unconfined=a', '--accept-unconfined=b'], [null, 'more than once']];
    }
}
