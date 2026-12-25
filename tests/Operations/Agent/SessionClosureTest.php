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

namespace Milpa\AppRuntime\Tests\Operations\Agent;

use Milpa\AppRuntime\Operations\Agent\LegSettings;
use Milpa\AppRuntime\Operations\Agent\SessionClosure;
use Milpa\AppRuntime\Operations\Agent\ToolTable;
use Milpa\AppRuntime\Operations\Agent\TurnMemo;
use Milpa\AppRuntime\Tests\Fixtures\AgentHouse;
use Milpa\AppRuntime\Tests\Fixtures\AgentToolsPlugin;
use Milpa\Runtime\Kernel;
use PHPUnit\Framework\TestCase;

/**
 * What the house runs, and what it reads as admitted, when a session is about to end.
 */
final class SessionClosureTest extends TestCase
{
    /** @var list<AgentHouse> */
    private array $houses = [];

    protected function tearDown(): void
    {
        foreach ($this->houses as $house) {
            $house->demolish();
        }
    }

    /** A session's code is never run unconfined to find out. */
    public function testAHouseThatCannotConfineSaysItCouldNotJudgeInsteadOfRunning(): void
    {
        $off = ['trialRouter' => static fn (Kernel $kernel): null => null];
        $broken = ['trialRouter' => static fn (Kernel $kernel): never => throw new \RuntimeException('no sandbox here')];
        foreach ([$off, $broken] as $seams) {
            $house = $this->house();
            $house->sessions->start('s', 'Build');
            $said = $this->exercise($house, $seams);
            self::assertSame('unjudged', $said['exercised'] ?? null);
            self::assertSame(0, $said['calls'] ?? null);
            self::assertStringStartsWith('this house runs no trial', (string) ($said['why'] ?? ''));
        }
        self::assertNull($this->exercise($this->house(kernel: false), $off), 'and without a house there is nowhere to run it');
    }

    public function testWhatAPersonAdmittedIsReadOncePerInvocation(): void
    {
        $house = $this->house();
        $memo = new TurnMemo();
        $read = new \ReflectionMethod(SessionClosure::class, 'admittedWork');

        $first = $read->invoke($this->closure($house, [], $memo));
        self::assertInstanceOf(\Closure::class, $first);
        self::assertSame($first, $read->invoke($this->closure($house, [], $memo)));
        self::assertNull($first('shelf:write', 'actor:member:42'), 'no verb of a capability built here');
        self::assertNull($read->invoke($this->closure($this->house(kernel: false), [], new TurnMemo())));
    }

    /**
     * @param array<string, \Closure> $seams
     *
     * @return array<string, mixed>|null
     */
    private function exercise(AgentHouse $house, array $seams): ?array
    {
        $said = (new \ReflectionMethod(SessionClosure::class, 'exercise'))->invoke($this->closure($house, $seams, new TurnMemo()), $house->sessions, 's', 'plugins.Shelf', 1);
        self::assertTrue($said === null || \is_array($said));

        return $said;
    }

    /** @param array<string, \Closure> $seams */
    private function closure(AgentHouse $house, array $seams, TurnMemo $memo): SessionClosure
    {
        return new SessionClosure($house->host($seams), $house->access(), new ToolTable($house->access(), new LegSettings($house->access()), $memo), $memo);
    }

    /**
     * @param array<string, mixed>  $agent
     * @param array<string, string> $files
     * @param list<class-string>    $plugins
     */
    private function house(array $agent = [], array $files = [], array $plugins = [AgentToolsPlugin::class], bool $kernel = true): AgentHouse
    {
        return $this->houses[] = new AgentHouse($agent, $plugins, $files, $kernel);
    }
}
