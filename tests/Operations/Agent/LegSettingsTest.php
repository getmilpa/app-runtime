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
use Milpa\AppRuntime\Tests\Fixtures\AgentHouse;
use Milpa\AppRuntime\Tests\Fixtures\AgentToolsPlugin;
use Milpa\AiGateway\PlanBoard;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

/**
 * Every `agent.*` knob: what it declares, what nobody declaring it means, and what a typo must not do.
 */
final class LegSettingsTest extends TestCase
{
    /** @var list<AgentHouse> */
    private array $houses = [];

    protected function tearDown(): void
    {
        foreach ($this->houses as $house) {
            $house->demolish();
        }
    }

    public function testNobodyDeclaringAnythingLeavesEachKnobAtItsMeasuredDefault(): void
    {
        $settings = $this->settings([]);

        self::assertSame(['agent_show'], $settings->renewalTool());
        self::assertNull($settings->foundationArrow());
        self::assertFalse($settings->hidesWhatTheArrowHolds());
        self::assertNull($settings->permissionWindow());
        self::assertEquals(new \Milpa\AppRuntime\Agent\TreeBudget(12), $settings->treeBudget(4), 'three times the ceiling of the parent');
        self::assertNotNull($settings->sterileLoopGuard());
        self::assertFalse($settings->withdrawsRefusedOptions());
        self::assertSame([], $settings->secondOpinion());
        self::assertSame([], $settings->observableAlternatives());
        self::assertFalse($settings->classifiesTheRequest());
        self::assertFalse($settings->lazyTools());
        self::assertNull($settings->architectureSummary());
        self::assertSame('', $settings->instructions());
    }

    public function testADeclaredArrowHoldsOnlyTheToolsItNames(): void
    {
        $arrow = $this->settings(['transitions' => ['foundation' => ['shelf_write', '  ', 5], 'frontier' => true]]);
        self::assertTrue($arrow->hidesWhatTheArrowHolds());
        self::assertNotNull($arrow->foundationArrow());
        self::assertFalse($arrow->foundationArrow()->offers('shelf_write'));
        self::assertTrue($arrow->foundationArrow()->offers('shelf_read'));

        self::assertNull($this->settings(['transitions' => ['foundation' => ['', 5]]])->foundationArrow(), 'a list that names no tool is no arrow');
        self::assertNull($this->settings(['transitions' => ['foundation' => 'shelf_write']])->foundationArrow());
    }

    /** An invented number would kill the sessions of people who never chose it, and so would a typo. */
    public function testAnUnreadablePermissionWindowKillsNothing(): void
    {
        self::assertSame(5, $this->settings(['permissionWindow' => 'PT5M'])->permissionWindow()?->i);
        self::assertNull($this->settings(['permissionWindow' => 'five minutes'])->permissionWindow());
        self::assertNull($this->settings(['permissionWindow' => 5])->permissionWindow());
        self::assertNull($this->settings(['permissionWindow' => ''])->permissionWindow());
    }

    /** Reading a declared zero as «no ceiling» would turn a typo into open spending. */
    public function testATreeBudgetOfZeroOrLessIsDoNotDelegate(): void
    {
        self::assertEquals(new \Milpa\AppRuntime\Agent\TreeBudget(0), $this->settings(['treeBudget' => 0])->treeBudget(4));
        self::assertEquals(new \Milpa\AppRuntime\Agent\TreeBudget(0), $this->settings(['treeBudget' => -8])->treeBudget(4));
        self::assertEquals(new \Milpa\AppRuntime\Agent\TreeBudget(9), $this->settings(['treeBudget' => 9])->treeBudget(4));
        self::assertNull($this->settings(['treeBudget' => false])->treeBudget(4), 'only an explicit false runs without a ceiling');
    }

    public function testTheSterileLoopGuardIsTurnedOffByNameAndTunedByNumber(): void
    {
        self::assertNull($this->settings(['sterileLoopGuard' => false])->sterileLoopGuard());
        self::assertNull($this->settings(['sterileLoopGuard' => 0])->sterileLoopGuard());
        self::assertEquals(new \Milpa\AppRuntime\Agent\SterileLoopGuard(7), $this->settings(['sterileLoopGuard' => 7])->sterileLoopGuard());
        self::assertEquals(new \Milpa\AppRuntime\Agent\SterileLoopGuard(), $this->settings(['sterileLoopGuard' => -1])->sterileLoopGuard());
    }

    public function testThePlanIsPutBackOnlyWhereItWasAskedForAndThereIsOne(): void
    {
        $house = $this->house(['reprojectPlan' => true]);
        $house->sessions->start('s', 'Lend');
        $house->sessions->setPlan('s', 'Lend one at a time');
        $settings = new LegSettings($house->access());

        self::assertStringContainsString('Lend one at a time', (string) $settings->planBoard('s', $house->sessions)?->current());
        self::assertNull($settings->planBoard('', $house->sessions));
        self::assertNull($settings->planBoard('s', null));
        self::assertNull($this->settings([])->planBoard('s', $house->sessions));
    }

    /** `SessionPlanBoard` implements an interface of the gateway: without it, loading the adapter is a fatal and not a refusal. */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testAGatewayWithoutAPlanBoardLeavesTheAgentWithoutOneAndRunning(): void
    {
        $house = $this->house(['reprojectPlan' => true]);
        $house->sessions->start('s', 'Lend');
        self::assertFalse(interface_exists(PlanBoard::class, false), 'nothing has loaded it yet, or this measures nothing');
        $asked = [];
        foreach (spl_autoload_functions() as $loader) {
            spl_autoload_unregister($loader);
            spl_autoload_register(static function (string $class) use ($loader, &$asked): void {
                $asked[] = $class;
                if ($class !== PlanBoard::class) {
                    $loader($class);
                }
            });
        }

        self::assertNull((new LegSettings($house->access()))->planBoard('s', $house->sessions));
        self::assertContains(PlanBoard::class, $asked);
    }

    /** Do not order what you did not hand over. */
    public function testThePlanIsSpokenOfOnlyWhenBothItsToolsTravel(): void
    {
        self::assertTrue($this->settings([])->tellsAboutThePlan(['plan', 'todo']));
        self::assertFalse($this->settings([])->tellsAboutThePlan(['plan']));
        self::assertFalse($this->settings(['planInstruction' => false])->tellsAboutThePlan(['plan', 'todo']));
    }

    public function testAListKeepsOnlyWhatCanNameATool(): void
    {
        self::assertSame(['shelf_write', 'x'], $this->settings(['secondOpinion' => ['shelf_write', 5, 'x']])->secondOpinion());
        self::assertSame([], $this->settings(['secondOpinion' => 'shelf_write'])->secondOpinion());
        self::assertSame(['shelf_write' => 'shelf_read'], $this->settings(['observableAlternatives' => ['shelf_write' => 'shelf_read', 'x' => 5, 3 => 'y']])->observableAlternatives());
        self::assertSame([], $this->settings(['observableAlternatives' => 'shelf_read'])->observableAlternatives());
        self::assertSame([], $this->settings(['renewalTool' => false])->renewalTool());
        self::assertSame(['shelf_read'], $this->settings(['renewalTool' => ' shelf_read '])->renewalTool());
        self::assertSame('Speak plainly.', $this->settings(['instructions' => "  Speak plainly.\n"])->instructions());
    }

    public function testARefusedOptionLeavesTheTableOnlyWhenAskedAndRecordOnlyIsItsOwnValue(): void
    {
        self::assertTrue($this->settings(['removeRefusedOptions' => true])->withdrawsRefusedOptions());
        self::assertSame('record-only', $this->settings(['removeRefusedOptions' => 'record-only'])->withdrawsRefusedOptions());
        self::assertFalse($this->settings(['removeRefusedOptions' => 'yes'])->withdrawsRefusedOptions());
    }

    /** @param array<string, mixed> $agent */
    private function settings(array $agent): LegSettings
    {
        return new LegSettings($this->house($agent)->access());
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
