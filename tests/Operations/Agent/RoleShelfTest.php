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

use Milpa\AppRuntime\Operations\Agent\RoleShelf;
use Milpa\AppRuntime\Tests\Fixtures\AgentHouse;
use Milpa\AppRuntime\Tests\Fixtures\AgentToolsPlugin;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A role names authority that already governs, and is refused when it says nothing.
 */
final class RoleShelfTest extends TestCase
{
    /** @var list<AgentHouse> */
    private array $houses = [];

    protected function tearDown(): void
    {
        foreach ($this->houses as $house) {
            $house->demolish();
        }
    }

    public function testARoleIsWrittenWhereTheRegistryReadsItBack(): void
    {
        $house = $this->house();
        $shelf = new RoleShelf($house->access());

        $said = $shelf->declare(['name' => ' Critic ', 'prompt' => " You review. \n", 'produces' => ' review ', 'skills' => 'taller, , other', 'deny' => ['shelf_write', '']]);

        self::assertSame(['ok' => true, 'name' => 'critic', 'path' => '.milpa/agents/critic.md'], $said);
        self::assertSame(
            "---\nname: critic\nproduces: review\nskills: taller, other\ndeny: shelf_write\n---\nYou review.\n",
            file_get_contents($house->root . '/.milpa/agents/critic.md'),
        );
        $listed = $shelf->list();
        self::assertTrue($listed['ok']);
        self::assertSame(['critic'], array_column($listed['roles'], 'name'));
        self::assertSame([['shelf_write']], array_column($listed['roles'], 'deny'));
        self::assertCount(1, $shelf->registry()->all());
    }

    public function testWhatARoleDoesNotDeclareIsNotWritten(): void
    {
        $house = $this->house();
        (new RoleShelf($house->access()))->declare(['name' => 'plain', 'prompt' => 'Just look.', 'skills' => 7]);

        self::assertSame("---\nname: plain\n---\nJust look.\n", file_get_contents($house->root . '/.milpa/agents/plain.md'));
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function refused(): iterable
    {
        yield 'no name' => [['prompt' => 'P'], 'name must be'];
        yield 'a path' => [['name' => '../x', 'prompt' => 'P'], 'name must be'];
        yield 'a trailing hyphen' => [['name' => 'a-', 'prompt' => 'P'], 'name must be'];
        yield 'an inner line' => [['name' => "a\nb", 'prompt' => 'P'], 'name must be'];
        yield 'no brief' => [['name' => 'a', 'prompt' => '  '], 'a role needs a brief'];
    }

    /**
     * @param array<string, mixed> $input
     * @param non-empty-string     $why
     */
    #[DataProvider('refused')]
    public function testARefusedRoleLeavesNothingOnDisk(array $input, string $why): void
    {
        $house = $this->house();
        $said = (new RoleShelf($house->access()))->declare($input);

        self::assertFalse($said['ok']);
        self::assertStringStartsWith($why, (string) ($said['error'] ?? ''));
        self::assertDirectoryDoesNotExist($house->root . '/.milpa');
    }

    public function testAHouseThatCannotHoldItSaysSo(): void
    {
        $blocked = $this->house(files: ['.milpa/agents' => 'a file where the folder goes']);
        self::assertStringStartsWith('could not create', (string) ((new RoleShelf($blocked->access()))->declare(['name' => 'a', 'prompt' => 'P'])['error'] ?? ''));

        $taken = $this->house(files: ['.milpa/agents/a.md/x' => 'a folder where the file goes']);
        self::assertStringStartsWith('could not write', (string) ((new RoleShelf($taken->access()))->declare(['name' => 'a', 'prompt' => 'P'])['error'] ?? ''));
    }

    public function testWithoutAKernelThereIsNowhereToKeepRoles(): void
    {
        $shelf = new RoleShelf($this->house(kernel: false)->access());

        self::assertSame(['ok' => false, 'roles' => []], $shelf->list());
        self::assertSame([], $shelf->registry()->all());
        self::assertSame(['ok' => false, 'error' => 'no kernel: roles are written under the app root'], $shelf->declare(['name' => 'a', 'prompt' => 'P']));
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
