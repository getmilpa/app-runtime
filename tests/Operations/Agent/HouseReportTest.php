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

use Milpa\AppRuntime\Operations\Agent\HouseReport;
use Milpa\AppRuntime\Operations\Agent\SkillShelf;
use Milpa\AppRuntime\Tests\Fixtures\AgentHouse;
use Milpa\AppRuntime\Tests\Fixtures\AgentToolsPlugin;
use PHPUnit\Framework\TestCase;

/**
 * What the house says of itself to whoever arrives, and that it says so when it cannot.
 */
final class HouseReportTest extends TestCase
{
    /** @var list<AgentHouse> */
    private array $houses = [];

    protected function tearDown(): void
    {
        foreach ($this->houses as $house) {
            $house->demolish();
        }
    }

    private const string UNREAD = 'vendor/composer/installed.json is missing or unreadable, so this app cannot say what is installed — run `composer install`';

    public function testAHouseWithoutAKernelRefusesEachQuestionByItsOwnName(): void
    {
        $report = $this->report($this->house(kernel: false));

        self::assertStringContainsString('no house to start from', $report->start(null, '', static fn (): null => null)['error']);
        self::assertStringContainsString('no route table', $report->routes()['error']);
        self::assertStringContainsString('no kernel', $report->contract(['name' => 'shelf:read'])['error']);
        self::assertFalse($report->context(static fn (): array => [])['ok']);
    }

    /** «I could not read your vendor tree» is not «you have nothing». */
    public function testAnUnreadableManifestIsNotAnEmptyHouse(): void
    {
        $house = $this->house(files: ['broken.json' => '{']);

        self::assertSame(self::UNREAD, $this->report($house)->start($house->root, $house->root . '/nowhere.json', static fn (): null => null)['error']);
        self::assertSame(self::UNREAD, $this->report($house)->start($house->root, $house->root . '/broken.json', static fn (): null => null)['error']);
    }

    public function testTheVerdictKeepsItsSentenceAndIsAbsentWhenThereIsNone(): void
    {
        $house = $this->house(files: ['vendor/composer/installed.json' => '{"packages":[]}']);
        $manifest = $house->root . '/vendor/composer/installed.json';
        $taught = $this->report($house)->start($house->root . '/vendor', $manifest, HouseReport::foundationSentence(...));

        self::assertTrue($taught['ok']);
        self::assertSame('unfounded', $taught['app']['foundation']);
        self::assertStringContainsString('foundation:found', $taught['app']['foundation_says'] ?? '');
        self::assertSame(basename($house->root), $taught['app']['name']);

        $silent = $this->report($house)->start($house->root . '/vendor', $manifest, static fn (): null => null);
        self::assertArrayNotHasKey('foundation_says', $silent['app']);
    }

    public function testTheSentenceIsTheFirstOneTheAuthorityComputed(): void
    {
        self::assertSame('teach', HouseReport::foundationSentence(['teach' => ['how' => 'teach'], 'repair' => 'repair']));
        self::assertSame('repair', HouseReport::foundationSentence(['teach' => ['how' => ' '], 'repair' => 'repair', 'hint' => 'hint']));
        self::assertSame('hint', HouseReport::foundationSentence(['teach' => 'not a rite', 'hint' => 'hint']));
        self::assertNull(HouseReport::foundationSentence(['verdict' => 'founded']));
    }

    public function testTheRouteTableIsCounted(): void
    {
        self::assertSame(['ok' => true, 'count' => 0, 'routes' => []], $this->report($this->house())->routes());
    }

    private function report(AgentHouse $house): HouseReport
    {
        return new HouseReport($house->access(), new SkillShelf($house->access()));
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
