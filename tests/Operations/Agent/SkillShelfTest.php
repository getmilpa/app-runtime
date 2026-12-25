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

use Milpa\AppRuntime\Operations\Agent\SkillShelf;
use Milpa\AppRuntime\Tests\Fixtures\AgentHouse;
use Milpa\AppRuntime\Tests\Fixtures\AgentToolsPlugin;
use PHPUnit\Framework\TestCase;

/**
 * Who may load a skill, and who may only be handed it.
 */
final class SkillShelfTest extends TestCase
{
    /** @var list<AgentHouse> */
    private array $houses = [];

    protected function tearDown(): void
    {
        foreach ($this->houses as $house) {
            $house->demolish();
        }
    }

    private const array FILES = [
        'skills/lending/SKILL.md' => "---\nname: lending\ndescription: How this workshop lends.\n---\nLend one at a time.\n",
        'skills/closing/SKILL.md' => "---\nname: closing\ndescription: How it closes.\ndisable-model-invocation: true\n---\nLock up.\n",
    ];

    public function testAPersonInvokesWhatTheModelIsBarredFrom(): void
    {
        $shelf = new SkillShelf($this->house(files: self::FILES)->access());

        self::assertTrue($shelf->load('lending')['ok']);
        self::assertSame(['ok' => false, 'error' => "skill 'closing' is user-invocable only; ask the human to run it"], $shelf->load('closing'));
        self::assertTrue($shelf->invoke('closing')['ok']);
        self::assertStringContainsString('Lock up.', (string) json_encode($shelf->invoke('closing')));
    }

    public function testAnUnknownSkillIsRefusedAtBothDoors(): void
    {
        $shelf = new SkillShelf($this->house(files: self::FILES)->access());

        foreach ([$shelf->load('nope'), $shelf->invoke('nope'), $shelf->load(''), $shelf->invoke('')] as $said) {
            self::assertFalse($said['ok']);
            self::assertNotSame('', $said['error'] ?? '');
        }
    }

    public function testWithoutAKernelTheShelfIsEmpty(): void
    {
        $shelf = new SkillShelf($this->house(kernel: false)->access());

        self::assertSame(['ok' => false, 'skills' => []], $shelf->list());
        self::assertFalse($shelf->load('lending')['ok']);
        self::assertNull($shelf->forSpawn()->get('lending'));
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
