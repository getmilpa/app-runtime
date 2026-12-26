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
use Milpa\AppRuntime\Operations\Agent\ToolTable;
use Milpa\AppRuntime\Operations\Agent\TurnMemo;
use Milpa\AppRuntime\Tests\Fixtures\AgentHouse;
use Milpa\AppRuntime\Tests\Fixtures\AgentToolsPlugin;
use Milpa\Command\Effect\EffectProfile;
use Milpa\Command\Operation;
use Milpa\Runtime\Kernel;
use Milpa\ToolRuntime\ToolRegistry;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * Which tools an agent is handed, and what each of them can honestly say of itself.
 */
final class ToolTableTest extends TestCase
{
    /** @var list<AgentHouse> */
    private array $houses = [];

    protected function tearDown(): void
    {
        foreach ($this->houses as $house) {
            $house->demolish();
        }
    }

    /** @return iterable<string, array{mixed, list<string>, list<string>}> */
    public static function classes(): iterable
    {
        yield 'mutating: the one that says so, and the one that says nothing' => ['mutating', ['shelf_write', 'shelf_mystery'], ['shelf_read']];
        yield 'external: whoever never declared it' => [' External ', ['shelf_mystery'], ['shelf_read']];
        yield 'irreversible: a read has nothing to take back' => [['irreversible', 5], ['shelf_mystery'], ['shelf_read']];
        yield 'authority' => ['authority', ['shelf_mystery'], ['shelf_read']];
        yield 'a class nobody knows withdraws nothing' => ['sideways', [], ['shelf_read', 'shelf_write', 'shelf_mystery']];
    }

    /**
     * Unknown counts as denied in every class.
     *
     * @param list<string> $withdrawn
     * @param list<string> $kept
     */
    #[DataProvider('classes')]
    public function testAClassWithdrawsWhatFallsInItAndWhatNobodyClassified(mixed $classes, array $withdrawn, array $kept): void
    {
        $undeclared = 0;
        $catalogue = 0;
        $names = $this->table($this->house())->matchingEffects($classes, $undeclared, $catalogue);

        self::assertSame([], array_diff($withdrawn, $names));
        self::assertSame([], array_intersect($kept, $names));
        self::assertGreaterThan(0, $catalogue);
        self::assertSame($withdrawn === [] ? 0 : 1, $undeclared <=> 0);
        self::assertSame($names, array_values(array_unique($names)));
    }

    /** The declared flag is read too: an operation that says it mutates is withdrawn whatever its profile claims. */
    public function testAnOperationThatSaysItMutatesIsBelievedOverItsOwnProfile(): void
    {
        $falls = new \ReflectionMethod(ToolTable::class, 'fallsIn');
        $says = new Operation(name: 'shelf:odd', description: 'Contradicts itself.', handler: static fn (): array => [], mutating: true);

        self::assertTrue($falls->invoke(null, 'mutating', $says, EffectProfile::readOnly()));
        self::assertFalse($falls->invoke(null, 'external', $says, EffectProfile::readOnly()));
    }

    public function testNoClassAskedForLooksAtNothing(): void
    {
        $undeclared = 0;
        $catalogue = 0;
        foreach ([null, '', ' , ', 7, []] as $nothing) {
            self::assertSame([], $this->table($this->house())->matchingEffects($nothing, $undeclared, $catalogue));
        }
        self::assertSame(0, $catalogue);
        self::assertSame([], $this->table($this->house(kernel: false))->matchingEffects('mutating', $undeclared, $catalogue));
    }

    public function testARequestReadAsAReadIsNotOfferedWhatMutates(): void
    {
        $table = $this->table($this->house());

        self::assertNotNull($table->assemble()?->getDefinition('shelf_write'));
        self::assertNull($table->assemble(readOnly: true)?->getDefinition('shelf_write'));
        self::assertNotNull($table->assemble(readOnly: true)?->getDefinition('shelf_read'));
        self::assertNotNull($table->assemble([self::notebook('mine')], readOnly: true)?->getDefinition('plan'), 'the notebook of the session is never filtered');
        self::assertNull($this->table($this->house(kernel: false))->assemble());
    }

    /** What a caller adds to the table goes through the same rule: the agent is not handed the verbs that judge its session. */
    public function testAVerbThatJudgesTheSessionIsWithdrawnThoughItIsAddedByHand(): void
    {
        $added = array_map(
            static fn (string $name): Operation => new Operation(name: $name, description: $name, handler: static fn (): array => [], effects: EffectProfile::readOnly()),
            ['agent:answer', 'agent:mode', 'agent:discard', 'notebook:note'],
        );
        $registry = $this->table($this->house())->assemble($added);

        self::assertNotNull($registry?->getDefinition('notebook_note'), 'the control: what is added does reach the table');
        foreach (['agent_answer', 'agent_mode', 'agent_discard'] as $verb) {
            self::assertNull($registry->getDefinition($verb), $verb);
        }
    }

    public function testWhatTheArrowHoldsIsLeftOffOnlyWhereALabAskedForIt(): void
    {
        $arrow = ['foundation' => ['shelf_write']];

        self::assertNotNull($this->table($this->house(['transitions' => $arrow]))->assemble()?->getDefinition('shelf_write'));
        self::assertNull($this->table($this->house(['transitions' => $arrow + ['frontier' => true]]))->assemble()?->getDefinition('shelf_write'));
    }

    /** A sub-agent's `plan` was dropped as a duplicate of its parent's, and landed in the parent's stream. */
    public function testAChildStartsFromATableOfItsOwn(): void
    {
        $house = $this->house();
        $kernel = $house->container->get(Kernel::class);
        self::assertInstanceOf(Kernel::class, $kernel);
        $shared = $kernel->toolRegistry();
        self::assertInstanceOf(ToolRegistry::class, $shared);
        $shared->register('plan', 'The one of the parent.', ['type' => 'object'], static fn (): array => ['whose' => 'parent']);
        $table = $this->table($house);

        self::assertSame(['whose' => 'parent'], self::call($table->assemble([self::notebook('child')])));
        self::assertSame(['whose' => 'child'], self::call($table->assemble([self::notebook('child')], ownRegistry: true)));
        self::assertNull($shared->getDefinition('shelf_read'), 'and the registry of the app is never written to');
    }

    /** The registry stores an omitted boolean and a declared `false` alike. */
    public function testASummaryNeverPublishesADefaultAsAnAnswer(): void
    {
        $registry = new ToolRegistry(new NullLogger());
        $registry->register('raw_tool', 'Nobody declared anything of it.', ['type' => 'object'], static fn (): array => []);

        self::assertSame(['mutating', 'requiresConfirmation', 'effects'], ToolTable::summaries($registry, [])[0]['cannotSay'] ?? null);

        $quiet = new Operation(name: 'peek', description: 'Look.', handler: static fn (): array => [], effects: EffectProfile::readOnly());
        $registry = $this->table($this->house())->assemble([$quiet]);
        self::assertInstanceOf(ToolRegistry::class, $registry);
        $once = array_column(ToolTable::summaries($registry, [$quiet]), null, 'name')['peek'];
        self::assertSame([false, false], [$once['mutating'] ?? null, $once['requiresConfirmation'] ?? null], 'its operation declared both');
        self::assertArrayNotHasKey('cannotSay', $once);

        $twice = array_column(ToolTable::summaries($registry, [$quiet, $quiet]), null, 'name')['peek'];
        self::assertSame(['mutating', 'requiresConfirmation', 'effects'], $twice['cannotSay'] ?? null, 'two operations under one name say nothing of which produced the tool');
    }

    public function testWhichCallsLastIsReadOncePerInvocation(): void
    {
        $house = $this->house();
        $memo = new TurnMemo();
        $table = new ToolTable($house->access(), new LegSettings($house->access()), $memo);

        $lasting = $table->lastingCalls();
        self::assertNotNull($lasting);
        self::assertSame($lasting, $table->lastingCalls());
        self::assertSame($lasting, $memo->lastingCalls);
        self::assertNull($this->table($this->house(kernel: false))->lastingCalls());
    }

    private function table(AgentHouse $house): ToolTable
    {
        return new ToolTable($house->access(), new LegSettings($house->access()), new TurnMemo());
    }

    private static function notebook(string $whose): Operation
    {
        return new Operation(name: 'plan', description: 'Write the plan.', handler: static fn (): array => ['whose' => $whose], mutating: true);
    }

    private static function call(?ToolRegistry $registry): mixed
    {
        $callback = $registry?->getDefinition('plan')?->callback;
        self::assertIsCallable($callback);

        return $callback([]);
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
