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

use Milpa\AppRuntime\Operations\Agent\HouseKnowledge;
use Milpa\AppRuntime\Tests\Fixtures\AgentHouse;
use Milpa\AppRuntime\Tests\Fixtures\AgentToolsPlugin;
use Milpa\Attributes\PluginMetadata;
use PHPUnit\Framework\TestCase;

/**
 * What a house says of itself to its agent: only what is founded and only what booted.
 */
final class HouseKnowledgeTest extends TestCase
{
    /** @var list<AgentHouse> */
    private array $houses = [];

    protected function tearDown(): void
    {
        foreach ($this->houses as $house) {
            $house->demolish();
        }
    }

    public function testAFoundedHouseRecitesItsDomainItsObjectiveAndItsBoundaries(): void
    {
        $said = (new HouseKnowledge($this->house(files: ['.milpa/foundation.json' => (string) json_encode([
            'schema' => 'milpa.foundation/v1',
            'domain' => ' A lending library. ',
            'objective' => 'Lend tools.',
            'boundaries' => ['No money.', '  ', 7, 'No ads.'],
            'authorities' => ['product' => 'human', 'destructive_changes' => 'human'],
            'founded_at' => '2026-09-27T01:13:39Z',
        ])])->access()))->constitution();

        self::assertSame(
            "This house is founded. Its constitution binds everything you build here:\nDomain: A lending library.\nObjective: Lend tools.\n"
            . "Boundaries — never cross them:\n- No money.\n- No ads.",
            $said,
        );
    }

    /** A damaged constitution stated as law would be worse than none. */
    public function testAHouseThatIsNotFoundedRecitesNothing(): void
    {
        self::assertNull((new HouseKnowledge($this->house()->access()))->constitution(), 'unfounded');
        self::assertNull((new HouseKnowledge($this->house(files: ['.milpa/foundation.json' => '{'])->access()))->constitution(), 'unreadable');
        self::assertNull((new HouseKnowledge($this->house(files: ['.milpa/foundation.json' => '{"domain":"x"}'])->access()))->constitution(), 'incomplete');
        self::assertNull((new HouseKnowledge($this->house(kernel: false)->access()))->constitution(), 'no house to speak for');
    }

    public function testItReadsTheMetadataAndTheSectionsOfWhatBooted(): void
    {
        $knowledge = new HouseKnowledge($this->house()->access());

        self::assertSame(['AgentTools'], array_map(static fn (PluginMetadata $m): string => $m->name, $knowledge->metadata()));
        self::assertSame(['Lend one at a time.'], $knowledge->promptSections(), 'trimmed, and without the blanks that would leave a hole');

        $empty = new HouseKnowledge($this->house(kernel: false)->access());
        self::assertSame([], $empty->metadata());
        self::assertSame([], $empty->promptSections());
    }

    public function testACapabilityIsNamedOnceWhetherItIsDeclaredByIdOrByRecord(): void
    {
        $by = static fn (array $provides): PluginMetadata => new PluginMetadata('1', 'a', 's', 'n', 'Service', $provides);

        self::assertSame(
            ['one', 'two', 'three'],
            HouseKnowledge::provided([$by(['one', ['id' => 'two'], '']), $by(['one', ['id' => 'three'], ['interface' => 'NoId'], ['id' => 5]])]),
        );
    }

    /** A prompt is the last thing that may bring a session down. */
    public function testAGraphThatCannotBeKnownIsNullAndNeverThrown(): void
    {
        $knowledge = new HouseKnowledge($this->house()->access());

        self::assertNotNull(HouseKnowledge::architecture($knowledge->metadata(...)));
        self::assertNull(HouseKnowledge::architecture(static fn (): array => []), 'nothing booted');
        self::assertNull(HouseKnowledge::architecture(static fn (): array => throw new \RuntimeException('a plugin that cannot be read')));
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
