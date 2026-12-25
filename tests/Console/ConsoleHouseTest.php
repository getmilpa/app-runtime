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

use Milpa\AppRuntime\Agent\SessionSequenceReceipts;
use Milpa\AppRuntime\Console\ConsoleHouse;
use Milpa\Runtime\Config;
use Milpa\Runtime\Kernel;
use PHPUnit\Framework\TestCase;

/** What a command reaches of the house it runs on, and that it boots nothing by existing. */
final class ConsoleHouseTest extends TestCase
{
    use OpensAConsole;

    public function testTheKernelBootsAtTheFirstQuestionAndNotBefore(): void
    {
        $house = $this->house();
        self::assertNull($this->kernel);

        self::assertInstanceOf(Kernel::class, $house->kernel());
        self::assertSame($house->kernel()->container(), $house->container());
    }

    public function testTheConfigurationIsNullWhenTheHouseCannotAnswer(): void
    {
        $broken = new ConsoleHouse($this->root, static fn (): never => throw new \RuntimeException('no boot'), static fn (): array => [], static fn (): null => null);

        self::assertNull($broken->config());
        self::assertNull($broken->sessions());
    }

    public function testTheConfigurationIsTheOneTheContainerHolds(): void
    {
        $house = $this->house();
        $config = $house->config();

        self::assertInstanceOf(Config::class, $config);
        self::assertSame($house->container()->get(Config::class), $config);
    }

    public function testATokenPresentedNamesWhoCallsAndNoTokenNamesNobody(): void
    {
        self::assertNull($this->house()->identity());

        putenv('MILPA_TOKEN=tk-write');
        self::assertSame('actor-tk-write', $this->house()->identity()?->actor->id);
    }

    public function testTheReceiptsAreReadFromTheSessionsOfTheHouse(): void
    {
        self::assertInstanceOf(SessionSequenceReceipts::class, $this->house()->receipts());
    }

    public function testAChildIsStartedWithTheConsoleOfTheHouseOrWithTheOneRunning(): void
    {
        $running = $_SERVER['SCRIPT_FILENAME'] ?? null;
        try {
            $_SERVER['SCRIPT_FILENAME'] = __FILE__;
            self::assertSame(__FILE__, $this->house()->script(), 'the house has no console of its own');
            $_SERVER['SCRIPT_FILENAME'] = $this->root . '/nowhere.php';
            self::assertSame($this->root . '/bin/coa', $this->house()->script());
            $this->child();
            $_SERVER['SCRIPT_FILENAME'] = __FILE__;
            self::assertSame($this->root . '/bin/coa', $this->house()->script());
        } finally {
            $_SERVER['SCRIPT_FILENAME'] = $running;
        }
    }
}
