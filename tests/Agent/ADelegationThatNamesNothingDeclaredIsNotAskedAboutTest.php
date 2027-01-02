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

namespace Milpa\AppRuntime\Tests\Agent;

use Milpa\Agent\AutonomyMode;
use Milpa\AppRuntime\Agent\ConsentBridge;
use Milpa\AppRuntime\Agent\SessionToolGate;
use Milpa\AppRuntime\Agent\SubAgentSpawner;
use Milpa\AppRuntime\Sequence\GovernedDoor;
use Milpa\AppRuntime\Tests\Fixtures\AgentHouse;
use Milpa\Command\Operation;
use Milpa\EventStore\Event;
use Milpa\Runtime\Kernel;
use Milpa\ToolRuntime\Contracts\ToolContext;
use Milpa\ToolRuntime\Gate\GatedToolCalls;
use Milpa\ToolRuntime\Gate\ToolCallRefused;
use Milpa\ToolRuntime\SchemaValidator;
use Milpa\ToolRuntime\ToolRegistry;
use Milpa\ValueObjects\Tooling\ToolOptions;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * A YES IS NOT SPENT ON A DELEGATION THAT CANNOT START (greenhouse decisions/0571).
 *
 * `agent_spawn` asks a person before it runs. A role or an artifact this app does not declare was refused only after
 * that yes, so the session paused, somebody answered, and nothing could run: the declared description of `role` even
 * offered a free phrase as its example. The gate reads the same registry the delegation reads, and says it first.
 *
 * Every gate here comes from the builder the runtime uses, over a house with its roles on disk: a gate that judged by
 * a registry nobody filled would refuse the roles the house does declare.
 */
final class ADelegationThatNamesNothingDeclaredIsNotAskedAboutTest extends TestCase
{
    private const ROLE = "---\nname: %s\n---\n\nYou read, you do not change.\n";
    private const NOBODY_ASKED = ' Nothing ran and nobody was asked.';

    private ?AgentHouse $house = null;

    protected function tearDown(): void
    {
        $this->house?->demolish();
    }

    public function testARoleThisAppDoesNotDeclareIsRefusedBeforeAnybodyIsAsked(): void
    {
        $gate = $this->gate($this->house(['reviewer', 'scout']));
        $call = ['brief' => 'Review the plugin', 'role' => 'security reviewer of plugins'];

        $refusal = $gate->refuse('agent_spawn', $call);

        self::assertSame(
            'unknown role «security reviewer of plugins» — this app declares: reviewer, scout. Name one of those or omit `role`.' . self::NOBODY_ASKED,
            $refusal,
        );
        self::assertNull($this->asked(), 'nobody decides about a call that cannot run');
        self::assertTrue($gate->refusalWasForeknown('agent_spawn'), 'so it goes back to the model instead of ending the leg');
        $calls = $this->recordedCalls();
        self::assertCount(1, $calls);
        self::assertSame(['agent_spawn', $call, false, false], [$calls[0]['tool'], $calls[0]['arguments'], $calls[0]['ok'], $calls[0]['mutating']]);
        self::assertSame($refusal, $calls[0]['result']);
    }

    public function testAnAppWithoutRolesSaysItHasNone(): void
    {
        self::assertSame(
            'unknown role «reviewer» — this app declares: (none). Omit `role`.' . self::NOBODY_ASKED,
            $this->gate($this->house([]))->refuse('agent_spawn', ['brief' => 'Review it', 'role' => 'reviewer']),
        );
        self::assertNull($this->asked());
    }

    public function testAnArtifactThisAppDoesNotDeclareIsRefusedTheSame(): void
    {
        $refusal = (string) $this->gate($this->house([]))->refuse('agent_spawn', ['brief' => 'Review it', 'produces' => 'poem']);

        self::assertStringStartsWith('unknown artifact «poem» — this app declares: ', $refusal);
        self::assertStringEndsWith('. Name one of those or omit `produces`.' . self::NOBODY_ASKED, $refusal);
        self::assertNull($this->asked());
    }

    /** @return iterable<string, array{array<string, mixed>, list<string>}> */
    public static function delegationsThatCanStart(): iterable
    {
        yield 'a declared role' => [['role' => 'reviewer'], ['reviewer']];
        yield 'a declared role spelled only with digits' => [['role' => '2024'], ['2024']];
        yield 'no role, in an app that has some' => [[], ['reviewer']];
        yield 'no role, in an app that has none' => [[], []];
        yield 'a blank role, in an app that has none' => [['role' => ' '], []];
        yield 'a declared artifact' => [['produces' => 'review'], []];
        yield 'a declared role and a declared artifact' => [['role' => 'reviewer', 'produces' => 'review'], ['reviewer']];
    }

    /**
     * @param array<string, mixed> $names
     * @param list<string>         $roles
     */
    #[DataProvider('delegationsThatCanStart')]
    public function testADelegationThatCanStartKeepsItsQuestion(array $names, array $roles): void
    {
        $gate = $this->gate($this->house($roles));

        self::assertNotNull($gate->refuse('agent_spawn', ['brief' => 'Review the plugin'] + $names));

        self::assertSame('perm:agent_spawn', $this->asked());
        self::assertFalse($gate->refusalWasForeknown('agent_spawn'), 'a person decides this one, so the leg stops in front of it');
    }

    /** @return iterable<string, array{list<string>, array<string, mixed>}> */
    public static function whatACallMayName(): iterable
    {
        foreach (['some roles' => ['reviewer', '2024'], 'no roles' => []] as $house => $roles) {
            foreach (['role' => ['reviewer', '2024'], 'produces' => ['review', 'findings']] as $field => $names) {
                foreach ([...$names, 'ghost', 'Reviewer', ' reviewer ', '', ' ', null, 2024, true, []] as $value) {
                    yield "{$house}, {$field} " . json_encode($value) => [$roles, [$field => $value]];
                }
            }
        }
    }

    /**
     * WHAT IS REFUSED FIRST IS WHAT WOULD HAVE FAILED AFTER THE YES, no more and no less: the verdict is compared with
     * the two that follow it — the registry's, which validates the call against the contract, and the delegation's own.
     *
     * @param list<string>         $roles
     * @param array<string, mixed> $names
     */
    #[DataProvider('whatACallMayName')]
    public function testTheRefusalIsTheOneTheCallWasGoingToGet(array $roles, array $names): void
    {
        $house = $this->house($roles);
        $input = ['brief' => 'Review the plugin'] + $names;
        $house->sessions->start('after-the-yes', 'the same call, already allowed', AutonomyMode::Ask);
        $spawner = new SubAgentSpawner(
            $house->sessions,
            'after-the-yes',
            static fn (): array => ['answer' => "```json\n{}\n```", 'steps' => 1],
            roles: $house->parts()->roles()->registry(),
        );
        $starts = (new SchemaValidator())->validate($input, $this->offered($house, 'agent_spawn')->inputSchema ?? [])->valid
            && isset($spawner->spawn($input)['sub_session']);

        $gate = $this->gate($house);
        $gate->refuse('agent_spawn', $input);

        self::assertSame($starts, !$gate->refusalWasForeknown('agent_spawn'));
        self::assertSame($starts ? 'perm:agent_spawn' : null, $this->asked());
    }

    /** The door every call goes through: the model hears the reason, and the delegation never starts. */
    public function testThroughTheBridgeTheModelIsToldAndTheLegGoesOn(): void
    {
        $house = $this->house(['reviewer']);
        $ran = 0;
        $registry = new ToolRegistry(new NullLogger());
        $registry->register('agent_spawn', 'Delegate.', ['type' => 'object'], static function () use (&$ran): array {
            ++$ran;

            return ['ok' => true];
        }, new ToolOptions(scopes: ['work:write']));
        $gate = $this->gate($house);
        $bridge = new ConsentBridge($registry, gate: $gate, recorder: $gate, authority: new ToolContext(principal: 'fixture', scopes: ['work:write']));

        foreach ([['role' => 'ghost', 'told' => true], ['role' => 'reviewer', 'told' => false]] as $case) {
            try {
                $bridge->callTool('agent_spawn', ['brief' => 'Review it', 'role' => $case['role']]);
                self::fail('it ran without a yes');
            } catch (ToolCallRefused $refused) {
                self::assertSame($case['told'], $refused->optionRemoved, $case['role']);
                self::assertSame($case['told'], $this->asked() === null, $case['role']);
            }
        }
        self::assertSame(0, $ran);
    }

    /** Only the delegation is judged by its names: another tool of the same producer keeps its own question. */
    public function testAnotherToolOfTheSameProducerIsNotJudgedByThem(): void
    {
        $house = $this->house(['reviewer']);
        $house->sessions->start('camino.sub-1', 'Sub-task', AutonomyMode::Auto, parentId: 'camino');
        $gate = $this->gate($house);

        self::assertNotNull($gate->refuse('agent_resume', ['sub_session' => 'camino.sub-1', 'role' => 'ghost']));

        self::assertSame('perm:agent_resume', $this->asked());
    }

    /** A recipe's door judges the same call by the same roles (greenhouse decisions/0078). */
    public function testTheDoorOfASequenceKnowsTheSameRoles(): void
    {
        $house = $this->house(['reviewer']);
        $session = $house->sessions->load('camino');
        $kernel = $house->container->get(Kernel::class);
        self::assertNotNull($session);
        self::assertInstanceOf(Kernel::class, $kernel);
        $door = GovernedDoor::open($kernel, $house->root, $house->sessions, $session, 'apply recipe demo');
        $gate = (new \ReflectionProperty(GatedToolCalls::class, 'gate'))->getValue($door);
        self::assertInstanceOf(SessionToolGate::class, $gate);

        self::assertStringStartsWith('unknown role «ghost» — this app declares: reviewer.', (string) $gate->refuse('agent_spawn', ['brief' => 'Review it', 'role' => 'ghost']));
        self::assertNull($this->asked());
        self::assertNotNull($gate->refuse('agent_spawn', ['brief' => 'Review it', 'role' => 'reviewer']));
        self::assertSame('perm:agent_spawn', $this->asked());
    }

    /** What the agent is offered says which names there are, or that there are none: it does not invite a free phrase. */
    public function testTheContractNamesTheRolesThisAppDeclares(): void
    {
        $role = $this->offered($this->house(['scout', 'reviewer', '2024']), 'agent_spawn')->inputSchema['properties']['role'] ?? [];

        self::assertSame('string', $role['type']);
        self::assertSame(['2024', 'reviewer', 'scout'], $role['enum']);
        self::assertStringContainsString('declared', $role['description']);
        self::assertStringNotContainsString('security reviewer', $role['description']);
    }

    public function testTheContractOfAnAppWithoutRolesSaysToOmitIt(): void
    {
        self::assertSame(
            ['type' => 'string', 'description' => 'Optional declared role name. This app declares no roles — omit this field.'],
            $this->offered($this->house([]), 'agent_spawn')->inputSchema['properties']['role'] ?? [],
        );
    }

    /** @param list<string> $roles the roles it declares in `.milpa/agents` */
    private function house(array $roles): AgentHouse
    {
        $files = [];
        foreach ($roles as $role) {
            $files[".milpa/agents/{$role}.md"] = sprintf(self::ROLE, $role);
        }
        $this->house = new AgentHouse(files: $files);
        $this->house->sessions->start('camino', 'Review the Blog plugin.', AutonomyMode::Ask);

        return $this->house;
    }

    /** The gate the runtime would build for this session, from the one place that builds it. */
    private function gate(AgentHouse $house): SessionToolGate
    {
        $session = $house->sessions->load('camino');
        $kernel = $house->container->get(Kernel::class);
        self::assertNotNull($session);
        self::assertInstanceOf(Kernel::class, $kernel);

        return $house->parts()->gates()->gate($house->sessions, $kernel, $session, 'continue', []);
    }

    /** One of the operations a session of this house is offered. */
    private function offered(AgentHouse $house, string $name): Operation
    {
        foreach ($house->parts()->sessionTools()->operations($house->sessions, 'camino') as $operation) {
            if ($operation->name === $name) {
                return $operation;
            }
        }
        self::fail("{$name} is not offered");
    }

    private function asked(): ?string
    {
        return $this->house?->sessions->load('camino')?->question?->id;
    }

    /** @return list<array<string, mixed>> */
    private function recordedCalls(): array
    {
        return array_values(array_map(
            static fn (Event $event): array => $event->payload,
            array_filter($this->house?->sessions->stream('camino') ?? [], static fn (Event $event): bool => $event->type === 'session.tool_called'),
        ));
    }
}
