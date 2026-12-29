<?php

/**
 * This file is part of Milpa App Runtime — the application runtime of the Milpa PHP framework.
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
use Milpa\Agent\PendingQuestion;
use Milpa\Agent\Principal;
use Milpa\Agent\SessionStore;
use Milpa\AiGateway\AgentOrchestrator;
use Milpa\AiGateway\LlmService;
use Milpa\AppRuntime\Agent\ConsentBridge;
use Milpa\AppRuntime\Agent\RecordedResultProjection;
use Milpa\AppRuntime\Agent\SessionToolGate;
use Milpa\AppRuntime\Agent\TransitionGate;
use Milpa\AppRuntime\Agent\TrialAwareRegistry;
use Milpa\AppRuntime\Agent\TrialRouter;
use Milpa\AppRuntime\Agent\TrialRunner;
use Milpa\AppRuntime\Operations\Agent\HouseAccess;
use Milpa\AppRuntime\Operations\Agent\LegSettings;
use Milpa\AppRuntime\Operations\Agent\SkillShelf;
use Milpa\AppRuntime\Operations\Agent\SystemPromptBuilder;
use Milpa\AppRuntime\Sequence\GovernedDoor;
use Milpa\AppRuntime\Support\AppKernel;
use Milpa\AppRuntime\Support\Operations;
use Milpa\Command\Consent\ConsentGrant;
use Milpa\Command\Consent\OperationId;
use Milpa\Command\Effect\Authority;
use Milpa\Command\Effect\EffectProfile;
use Milpa\Command\Effect\Externality;
use Milpa\Command\Effect\Mutation;
use Milpa\Command\Effect\Reversibility;
use Milpa\Command\Effect\Subject;
use Milpa\Command\Operation;
use Milpa\Console\McpProjector;
use Milpa\Container\DIContainer;
use Milpa\EventStore\InMemoryEventStore;
use Milpa\Runtime\Kernel;
use Milpa\ToolRuntime\ToolRegistry;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * Live catalogue refresh after `capabilities:enable` (greenhouse decisions/0226, evidence/1317).
 *
 * In 1317 all three cloud residents enabled `milpa/devtools` mid-leg and remained trapped on the
 * pre-enable tool list because `getToolSummaries()` never grew until a process restart; worse,
 * `TrialAwareRegistry` kept a readonly snapshot of `Operations::all()`, so any newly projected
 * mutating tool would have bypassed trial confinement and lacked its `workspace` selector.
 */
final class LiveCatalogueRefreshTest extends TestCase
{
    /** @var list<string> */
    private array $roots = [];

    /** @var list<string> */
    private array $stubs = [];

    protected function tearDown(): void
    {
        foreach ($this->roots as $root) {
            self::rmrf($root);
        }
        foreach ($this->stubs as $stub) {
            @unlink($stub);
        }
    }

    public function testCapabilitiesEnableRefreshesLiveOfferTrialConfinementAndGateWithinSameLeg(): void
    {
        $root = $this->root();
        $providerClass = $this->defineDynamicProviderClass('LiveGrowthAlpha');
        $opsFile = $root . '/config/operations.php';
        file_put_contents($opsFile, "<?php\n\nreturn [];\n");

        $onGrownCalls = 0;
        $grownCount = 0;
        [, , $gate, $bridge, $hostCalls] = $this->wireSession(
            $root,
            enableHandler: static function (array $input) use ($opsFile, $providerClass): array {
                if (($input['dry_run'] ?? false) === true) {
                    return ['ok' => true, 'dry_run' => true, 'registered' => []];
                }
                file_put_contents($opsFile, "<?php\n\nreturn [\\{$providerClass}::class];\n");

                return ['ok' => true, 'capability' => 'milpa/devtools', 'registered' => [$providerClass]];
            },
            grants: [
                $this->grantFor(['capability' => 'milpa/devtools', 'dry_run' => true]),
                $this->grantFor(['capability' => 'milpa/devtools']),
            ],
            onGrown: static function (array $all) use (&$onGrownCalls, &$grownCount): void {
                ++$onGrownCalls;
                $grownCount = \count($all);
            },
        );

        // Before enabling: `make` and `probe_read` are absent from the live offer.
        $before = array_column($bridge->getToolSummaries(), 'name');
        self::assertNotContains('make', $before);
        self::assertNotContains('probe_read', $before);

        // 1. Negative control: dry_run MUST NOT grow the live catalogue.
        $dry = $bridge->callTool('capabilities_enable', ['capability' => 'milpa/devtools', 'dry_run' => true]);
        self::assertTrue($dry['ok'] ?? false);
        self::assertSame($before, array_column($bridge->getToolSummaries(), 'name'), 'dry_run must not alter the offer');
        self::assertSame(0, $onGrownCalls);

        // 2. Real enable via ConsentBridge (including confirmation-token round trip): offer grows immediately!
        $enabled = $bridge->callTool('capabilities_enable', ['capability' => 'milpa/devtools']);
        self::assertTrue($enabled['ok'] ?? false);
        self::assertSame(1, $onGrownCalls);
        self::assertGreaterThanOrEqual(3, $grownCount);

        $afterSummaries = $bridge->getToolSummaries();
        $byName = [];
        foreach ($afterSummaries as $tool) {
            $byName[$tool['name']] = $tool;
        }
        self::assertArrayHasKey('make', $byName, 'newly registered mutating tool must appear in the very next getToolSummaries()');
        self::assertArrayHasKey('probe_read', $byName, 'newly registered read tool must appear in the very next getToolSummaries()');
        self::assertArrayNotHasKey('agent_answer', $byName, 'AgentTable::offers() forbidden tools must never enter the live offer');
        self::assertArrayHasKey('workspace', $byName['make']['inputSchema']['properties'] ?? [], 'TrialAwareRegistry must decorate newly enabled composable tools with the workspace selector');

        // 3. No oscillation: repeated getToolSummaries() without file changes stays byte-identical.
        self::assertSame(json_encode($afterSummaries, \JSON_THROW_ON_ERROR), json_encode($bridge->getToolSummaries(), \JSON_THROW_ON_ERROR));

        // 4. Security invariant: calling the newly enabled `make` MUST run confined in a trial, NEVER on host,
        //    and SessionToolGate MUST judge it by its real EffectProfile (never UNJUDGEABLE).
        self::assertNull($gate->refuse('make', ['what' => 'operation', 'plugin' => 'Alpha', 'name' => 'Op', 'workspace' => 'new']));
        $made = $bridge->callTool('make', ['what' => 'operation', 'plugin' => 'Alpha', 'name' => 'Op', 'workspace' => 'new']);
        self::assertTrue($made['ran_in_trial'] ?? false, 'newly enabled mutating tool must route through TrialAwareRegistry confinement');
        self::assertFalse($made['applied'] ?? true);
        self::assertSame(0, $hostCalls->count, 'newly enabled mutating tool must NEVER bypass trial confinement onto the host');
        self::assertFileDoesNotExist($root . '/src/Plugins/Alpha/Operations/Op.php', 'host tree remains untouched until promoted');
    }

    public function testFailedCapabilitiesEnableDoesNotGrowCatalogue(): void
    {
        $root = $this->root();
        $providerClass = $this->defineDynamicProviderClass('LiveGrowthFail');
        $opsFile = $root . '/config/operations.php';
        file_put_contents($opsFile, "<?php\n\nreturn [];\n");

        [, , , $bridge] = $this->wireSession(
            $root,
            enableHandler: static function () use ($opsFile, $providerClass): array {
                // Even if disk changed before a failed return, ok=false must not proactively grow the offer.
                file_put_contents($opsFile, "<?php\n\nreturn [\\{$providerClass}::class];\n");

                return ['ok' => false, 'error' => 'boot witness refused'];
            },
            grants: [$this->grantFor(['capability' => 'milpa/devtools'])],
        );

        $before = array_column($bridge->getToolSummaries(), 'name');
        $failed = $bridge->callTool('capabilities_enable', ['capability' => 'milpa/devtools']);
        self::assertFalse($failed['ok'] ?? true);
        self::assertSame($before, array_column($bridge->getToolSummaries(), 'name'), 'failed capabilities:enable must not grow the offer');
    }

    public function testReadOnlySessionNeverAdmitsNewlyEnabledMutatingTools(): void
    {
        $root = $this->root();
        $providerClass = $this->defineDynamicProviderClass('LiveGrowthReadOnly');
        $opsFile = $root . '/config/operations.php';
        file_put_contents($opsFile, "<?php\n\nreturn [];\n");

        [, , , $bridge] = $this->wireSession(
            $root,
            enableHandler: static function () use ($opsFile, $providerClass): array {
                file_put_contents($opsFile, "<?php\n\nreturn [\\{$providerClass}::class];\n");

                return ['ok' => true, 'capability' => 'milpa/devtools', 'registered' => [$providerClass]];
            },
            grants: [$this->grantFor(['capability' => 'milpa/devtools'])],
            readOnly: true,
        );

        $enabled = $bridge->callTool('capabilities_enable', ['capability' => 'milpa/devtools']);
        self::assertTrue($enabled['ok'] ?? false);

        $names = array_column($bridge->getToolSummaries(), 'name');
        self::assertContains('probe_read', $names, 'read-only session may receive newly enabled read tools');
        self::assertNotContains('make', $names, 'read-only session must NEVER admit newly enabled mutating tools');
        self::assertNotContains('agent_answer', $names);
    }

    public function testFrontierBlocksUnearnedNewlyEnabledTools(): void
    {
        $root = $this->root();
        $providerClass = $this->defineDynamicProviderClass('LiveGrowthFrontier');
        $opsFile = $root . '/config/operations.php';
        file_put_contents($opsFile, "<?php\n\nreturn [];\n");

        $frontier = new TransitionGate(
            whyNotYet: static fn (string $tool): string => "held: {$tool}",
            held: ['make'],
        );

        [, , , $bridge] = $this->wireSession(
            $root,
            enableHandler: static function () use ($opsFile, $providerClass): array {
                file_put_contents($opsFile, "<?php\n\nreturn [\\{$providerClass}::class];\n");

                return ['ok' => true, 'capability' => 'milpa/devtools', 'registered' => [$providerClass]];
            },
            grants: [$this->grantFor(['capability' => 'milpa/devtools'])],
            frontier: $frontier,
        );

        $enabled = $bridge->callTool('capabilities_enable', ['capability' => 'milpa/devtools']);
        self::assertTrue($enabled['ok'] ?? false);

        $names = array_column($bridge->getToolSummaries(), 'name');
        self::assertContains('probe_read', $names);
        self::assertNotContains('make', $names, 'frontier-held mutating tool must stay excluded until the transition is earned');
    }

    public function testComposerAutoloadRefreshResolvesBrandNewPackageProviderInProcess(): void
    {
        $root = $this->root();
        mkdir($root . '/vendor/composer', 0o777, true);
        file_put_contents($root . '/vendor/composer/autoload_psr4.php', "<?php return [];\n");
        file_put_contents($root . '/vendor/composer/autoload_classmap.php', "<?php return [];\n");
        file_put_contents($root . '/vendor/autoload.php', "<?php return null;\n");

        $opsFile = $root . '/config/operations.php';
        file_put_contents($opsFile, "<?php\n\nreturn [];\n");

        $ns = 'LiveInstalledPkg' . bin2hex(random_bytes(4));
        $fqcn = $ns . '\\InstalledOpsProvider';
        $pkgDir = $root . '/vendor/acme/pkg/src';

        [, , , $bridge] = $this->wireSession(
            $root,
            enableHandler: static function () use ($root, $opsFile, $pkgDir, $ns, $fqcn): array {
                mkdir($pkgDir, 0o777, true);
                $providerFile = $pkgDir . '/InstalledOpsProvider.php';
                file_put_contents($providerFile, <<<PHP
<?php
declare(strict_types=1);
namespace {$ns};
final class InstalledOpsProvider implements \Milpa\Command\CommandProvider
{
    public function operations(): array
    {
        return [
            new \Milpa\Command\Operation(
                name: 'acme:ping',
                description: 'Loaded from newly installed package',
                handler: static fn (): array => ['ok' => true, 'pong' => true],
                inputSchema: ['type' => 'object', 'properties' => []],
                mutating: false,
                effects: \Milpa\Command\Effect\EffectProfile::readOnly(),
            ),
        ];
    }
}
PHP);
                file_put_contents($root . '/vendor/composer/autoload_psr4.php', "<?php return ['{$ns}\\\\' => ['{$pkgDir}']];\n");
                file_put_contents($root . '/vendor/autoload.php', <<<PHP
<?php
spl_autoload_register(static function (string \$class): void {
    if (\$class === '{$fqcn}') {
        require_once '{$providerFile}';
    }
});
PHP);
                file_put_contents($opsFile, "<?php\n\nreturn [\\{$fqcn}::class];\n");

                return ['ok' => true, 'capability' => 'acme/pkg', 'registered' => [$fqcn]];
            },
            grants: [$this->grantFor(['capability' => 'acme/pkg'])],
        );

        self::assertFalse(class_exists($fqcn, false));
        $enabled = $bridge->callTool('capabilities_enable', ['capability' => 'acme/pkg']);
        self::assertTrue($enabled['ok'] ?? false);

        self::assertContains('acme_ping', array_column($bridge->getToolSummaries(), 'name'), 'newly installed Composer package provider must be autoloaded and offered in-process');
        $pong = $bridge->callTool('acme_ping', []);
        self::assertTrue($pong['pong'] ?? false);
    }

    public function testCapabilitiesEnableRefreshesSystemPromptBriefingAndToolsAtomicallyWithinSameLeg(): void
    {
        $root = $this->root();
        $providerClass = $this->defineDynamicProviderClass('LiveBriefingAtomic');
        $opsFile = $root . '/config/operations.php';
        file_put_contents($opsFile, "<?php\n\nreturn [];\n");
        $this->writeInstalledCapabilities($root, $providerClass);

        [$kernel, , , $bridge] = $this->wireSession(
            $root,
            enableHandler: static function (array $input) use ($opsFile, $providerClass): array {
                if (($input['dry_run'] ?? false) === true) {
                    return ['ok' => true, 'dry_run' => true, 'registered' => []];
                }
                file_put_contents($opsFile, "<?php\n\nreturn [\\{$providerClass}::class];\n");

                return ['ok' => true, 'capability' => 'milpa/devtools', 'registered' => [$providerClass]];
            },
            grants: [$this->grantFor(['capability' => 'milpa/devtools'])],
        );

        $builder = $this->promptBuilder($kernel);
        $initialTools = array_values(array_filter(array_column($bridge->getToolSummaries(), 'name'), \is_string(...)));
        $draft = $builder->build($initialTools, null);

        $llm = $this->scriptedLlm([
            [
                'role' => 'assistant',
                'content' => null,
                'tool_calls' => [[
                    'id' => 'call_enable',
                    'type' => 'function',
                    'function' => ['name' => 'capabilities_enable', 'arguments' => json_encode(['capability' => 'milpa/devtools'], \JSON_THROW_ON_ERROR)],
                ]],
            ],
            [
                'role' => 'assistant',
                'content' => null,
                'tool_calls' => [[
                    'id' => 'call_probe',
                    'type' => 'function',
                    'function' => ['name' => 'probe_read', 'arguments' => '{}'],
                ]],
            ],
            [
                'role' => 'assistant',
                'content' => 'DevTools wired and verified.',
            ],
        ]);

        $orchestrator = new AgentOrchestrator($llm, $bridge, 5, new NullLogger());
        RecordedResultProjection::attach($orchestrator, $draft->skills, null);
        $answer = $orchestrator->run('Enable devtools and run probe_read.', $draft->text);

        self::assertStringContainsString('DevTools wired and verified.', $answer);
        self::assertCount(3, $llm->calls);

        // Call 0 (pre-enable): devtools is unwired in system prompt and absent from tools.
        self::assertNotContains('make', $llm->calls[0]['tools']);
        self::assertStringContainsString('Installed in Composer, NOT wired yet', $llm->calls[0]['system']);
        self::assertStringContainsString('`milpa/devtools` — unlocks: make, probe_read', $llm->calls[0]['system']);
        self::assertStringNotContainsString('DevTools provides make and probe_read.', $llm->calls[0]['system']);

        // Call 1 (VERY NEXT model call in the SAME leg): tools AND system briefing both updated atomically.
        self::assertContains('make', $llm->calls[1]['tools']);
        self::assertContains('probe_read', $llm->calls[1]['tools']);
        self::assertStringContainsString('DevTools provides make and probe_read.', $llm->calls[1]['system']);
        self::assertStringNotContainsString('Installed in Composer, NOT wired yet', $llm->calls[1]['system']);

        // Call 2 (same leg, after ordinary probe_read): system prompt remains byte-identical (zero KV-cache churn).
        self::assertSame($llm->calls[1]['system'], $llm->calls[2]['system']);

        // Next-leg parity: Call 1's system prompt matches a fresh next-leg build byte-for-byte.
        $freshTools = array_values(array_filter(array_column($bridge->getToolSummaries(), 'name'), \is_string(...)));
        self::assertSame($builder->build($freshTools, null)->text, $llm->calls[1]['system']);
    }

    public function testDryRunCapabilitiesEnableLeavesSystemPromptByteIdenticalAcrossSteps(): void
    {
        $root = $this->root();
        $providerClass = $this->defineDynamicProviderClass('LiveBriefingDryRun');
        $opsFile = $root . '/config/operations.php';
        file_put_contents($opsFile, "<?php\n\nreturn [];\n");
        $this->writeInstalledCapabilities($root, $providerClass);

        [$kernel, , , $bridge] = $this->wireSession(
            $root,
            enableHandler: static fn (): array => ['ok' => true, 'dry_run' => true, 'registered' => []],
            grants: [$this->grantFor(['capability' => 'milpa/devtools', 'dry_run' => true])],
        );

        $builder = $this->promptBuilder($kernel);
        $initialTools = array_values(array_filter(array_column($bridge->getToolSummaries(), 'name'), \is_string(...)));
        $draft = $builder->build($initialTools, null);

        $llm = $this->scriptedLlm([
            [
                'role' => 'assistant',
                'content' => null,
                'tool_calls' => [[
                    'id' => 'call_dry',
                    'type' => 'function',
                    'function' => ['name' => 'capabilities_enable', 'arguments' => json_encode(['capability' => 'milpa/devtools', 'dry_run' => true], \JSON_THROW_ON_ERROR)],
                ]],
            ],
            [
                'role' => 'assistant',
                'content' => 'Dry run complete.',
            ],
        ]);

        $orchestrator = new AgentOrchestrator($llm, $bridge, 5, new NullLogger());
        RecordedResultProjection::attach($orchestrator, $draft->skills, null);
        $orchestrator->run('Preview enabling devtools.', $draft->text);

        self::assertCount(2, $llm->calls);
        self::assertNotContains('make', $llm->calls[1]['tools']);
        self::assertSame($llm->calls[0]['system'], $llm->calls[1]['system'], 'dry_run must leave system prompt byte-identical');
    }

    private function writeInstalledCapabilities(string $root, string $providerClass): void
    {
        mkdir($root . '/vendor/composer', 0o777, true);
        file_put_contents($root . '/vendor/composer/installed.json', json_encode([
            'packages' => [
                [
                    'name' => 'milpa/data',
                    'extra' => [
                        'milpa' => [
                            'capability' => [
                                'id' => 'persistence',
                                'title' => 'Persistence',
                                'briefing' => 'Persistence is ready.',
                            ],
                        ],
                    ],
                ],
                [
                    'name' => 'milpa/devtools',
                    'extra' => [
                        'milpa' => [
                            'capability' => [
                                'id' => 'devtools',
                                'title' => 'DevTools',
                                'operations' => [$providerClass],
                                'unlocks' => ['make', 'probe_read'],
                                'briefing' => 'DevTools provides make and probe_read.',
                            ],
                        ],
                    ],
                ],
            ],
        ], \JSON_THROW_ON_ERROR));
    }

    private function promptBuilder(Kernel $kernel): SystemPromptBuilder
    {
        $house = new HouseAccess($kernel->container());

        return new SystemPromptBuilder(
            $house,
            new LegSettings($house),
            new SkillShelf($house),
            static fn () => null,
            static fn () => null,
            static fn () => null,
            static fn (): array => [],
            static fn (): array => [],
        );
    }

    /**
     * @param list<array<string, mixed>> $responses
     *
     * @return LlmService&object{calls: list<array{tools: list<string>, system: string}>}
     */
    private function scriptedLlm(array $responses): LlmService
    {
        return new class ($responses) extends LlmService {
            /** @var list<array{tools: list<string>, system: string}> */
            public array $calls = [];

            /** @param list<array<string, mixed>> $responses */
            public function __construct(private array $responses)
            {
                parent::__construct('fixture-key', 'fixture-model', 'openai', new NullLogger());
            }

            public function generateResponse(string $prompt, array $tools = [], array $messages = [], int $maxTokens = 4096): array
            {
                $this->calls[] = [
                    'tools' => array_values(array_filter(array_column($tools, 'name'), \is_string(...))),
                    'system' => (string) ($messages[0]['content'] ?? ''),
                ];

                return array_shift($this->responses) ?? ['role' => 'assistant', 'content' => 'done'];
            }
        };
    }

    /**
     * @param array<string, mixed> $arguments
     */
    private function grantFor(array $arguments): ConsentGrant
    {
        return new ConsentGrant(
            operation: new OperationId('capabilities:enable'),
            arguments: $arguments,
            principal: 'key:tester',
            session: 's-live',
            grantedAt: new \DateTimeImmutable(),
            provenance: 'human_answer',
        );
    }

    /**
     * @param callable(array<string, mixed>): array<string, mixed> $enableHandler
     * @param list<ConsentGrant>                                   $grants
     * @param (\Closure(list<Operation>): void)|null               $onGrown
     *
     * @return array{0: Kernel, 1: TrialAwareRegistry, 2: SessionToolGate, 3: ConsentBridge, 4: object{count: int}}
     */
    private function wireSession(
        string $root,
        callable $enableHandler,
        array $grants = [],
        bool $readOnly = false,
        ?TransitionGate $frontier = null,
        ?\Closure $onGrown = null,
    ): array {
        $hostCalls = new class () {
            public int $count = 0;
        };
        $container = new DIContainer();
        $inner = new ToolRegistry(new NullLogger());
        $kernel = Kernel::boot([
            'root' => $root,
            'container' => $container,
            'toolRegistry' => $inner,
            'plugins' => [],
            'config' => [],
        ]);
        $container->registerService(Kernel::class, $kernel);
        $container->registerService('live.host_calls', $hostCalls);

        $enableOp = new Operation(
            name: 'capabilities:enable',
            description: 'Enables a capability',
            handler: static function (array $input) use ($enableHandler): array {
                return $enableHandler($input);
            },
            inputSchema: [
                'type' => 'object',
                'properties' => [
                    'capability' => ['type' => 'string'],
                    'dry_run' => ['type' => 'boolean'],
                ],
                'required' => ['capability'],
            ],
            mutating: true,
            requiresConfirmation: true,
            effects: new EffectProfile(
                mutation: Mutation::Persistent,
                externality: Externality::ThirdParty,
                reversibility: Reversibility::ManualRecovery,
                authority: Authority::Privileged,
                subject: Subject::Executable,
            ),
        );

        $initialOps = [...Operations::all($kernel, $root), $enableOp];
        (new McpProjector(AppKernel::dispatcherOf($kernel)))->projectAll($initialOps, $inner, $container);

        $sessions = new SessionStore(new InMemoryEventStore());
        $sessions->start('s-live', 'enable devtools and scaffold Alpha', AutonomyMode::Auto);
        foreach ($grants as $idx => $grant) {
            $qid = 'perm:capabilities:enable:' . $idx;
            $sessions->ask('s-live', new PendingQuestion(
                $qid,
                'Allow capabilities:enable?',
                ['yes', 'no'],
                json_encode(['operation' => 'capabilities:enable', 'arguments' => $grant->arguments], \JSON_THROW_ON_ERROR),
                null,
                'permission',
            ));
            $sessions->answer('s-live', $qid, 'yes', new Principal('key:tester', true), 'tester@lab');
            $sessions->grant('s-live', 'capabilities:enable');
        }
        $session = $sessions->load('s-live');
        self::assertNotNull($session);

        $runner = new TrialRunner(bwrap: $this->fakeExecBwrap());
        $router = new TrialRouter($root, $runner, $this->trialRunnerScript(), confinedTesting: true);
        $registry = new TrialAwareRegistry($inner, $router, $initialOps, $sessions, 's-live');
        $gate = new SessionToolGate($sessions, $session, $initialOps, petition: 'enable devtools and scaffold Alpha', trialRouter: $router, houseRoot: $root);

        $grown = GovernedDoor::whenGrown($kernel, $root, $registry, $gate, readOnly: $readOnly, frontier: $frontier, onGrown: $onGrown);
        $bridge = new ConsentBridge(
            $registry,
            grants: $grants,
            gate: $gate,
            recorder: $gate,
            executions: $gate,
            grown: $grown,
            root: $root,
        );

        return [$kernel, $registry, $gate, $bridge, $hostCalls];
    }

    private function defineDynamicProviderClass(string $suffix): string
    {
        $class = 'MilpaDynamicProvider' . $suffix;
        if (! class_exists($class, false)) {
            $path = sys_get_temp_dir() . '/milpa-dynamic-provider-' . $suffix . '-' . bin2hex(random_bytes(4)) . '.php';
            $code = <<<PHP
<?php
declare(strict_types=1);
final class {$class} implements \Milpa\Command\CommandProvider
{
    public function __construct(private readonly \Milpa\Interfaces\Di\DIContainerInterface \$container) {}

    public function operations(): array
    {
        \$hostCalls = \$this->container->has('live.host_calls') ? \$this->container->get('live.host_calls') : null;
        return [
            new \Milpa\Command\Operation(
                name: 'make',
                description: 'Scaffolds a plugin artifact',
                handler: static function (array \$input) use (\$hostCalls): array {
                    if (is_object(\$hostCalls) && property_exists(\$hostCalls, 'count')) {
                        ++\$hostCalls->count;
                    }
                    return ['ok' => true, 'host_ran' => true, 'input' => \$input];
                },
                inputSchema: ['type' => 'object', 'properties' => ['what' => ['type' => 'string'], 'plugin' => ['type' => 'string'], 'name' => ['type' => 'string']]],
                mutating: true,
                effects: new \Milpa\Command\Effect\EffectProfile(
                    mutation: \Milpa\Command\Effect\Mutation::Persistent,
                    externality: \Milpa\Command\Effect\Externality::None,
                    reversibility: \Milpa\Command\Effect\Reversibility::Compensatable,
                    authority: \Milpa\Command\Effect\Authority::WriteAsUser,
                    subject: \Milpa\Command\Effect\Subject::Executable,
                ),
            ),
            new \Milpa\Command\Operation(
                name: 'probe:read',
                description: 'Read-only probe added by capability',
                handler: static fn (): array => ['ok' => true],
                inputSchema: ['type' => 'object', 'properties' => []],
                mutating: false,
                effects: \Milpa\Command\Effect\EffectProfile::readOnly(),
            ),
            new \Milpa\Command\Operation(
                name: 'agent:answer',
                description: 'Forbidden governance operation that must never enter agent offer',
                handler: static fn (): array => ['ok' => true],
                inputSchema: ['type' => 'object', 'properties' => []],
                mutating: true,
                effects: new \Milpa\Command\Effect\EffectProfile(
                    mutation: \Milpa\Command\Effect\Mutation::Persistent,
                    externality: \Milpa\Command\Effect\Externality::None,
                    reversibility: \Milpa\Command\Effect\Reversibility::Irreversible,
                    authority: \Milpa\Command\Effect\Authority::Privileged,
                    subject: \Milpa\Command\Effect\Subject::Configuration,
                ),
            ),
        ];
    }
}
PHP;
            file_put_contents($path, $code);
            $this->stubs[] = $path;
            require_once $path;
        }

        return $class;
    }

    private function trialRunnerScript(): string
    {
        $path = sys_get_temp_dir() . '/live-refresh-trial-runner-' . bin2hex(random_bytes(4)) . '.php';
        $script = <<<'PHP'
<?php
declare(strict_types=1);
chdir(__DIR__);
$op = $argv[1] ?? '';
$input = json_decode($argv[2] ?? '{}', true) ?: [];
if ($op === 'make') {
    $plugin = (string) ($input['plugin'] ?? 'Alpha');
    $name = (string) ($input['name'] ?? 'Op');
    $dir = __DIR__ . "/src/Plugins/{$plugin}/Operations";
    @mkdir($dir, 0o777, true);
    file_put_contents("{$dir}/{$name}.php", "<?php\n// scaffold {$name}\n");
    echo json_encode(['ok' => true, 'verified' => true, 'received' => $input]), "\n";
    exit(0);
}
echo json_encode(['ok' => true, 'received' => $input]), "\n";
PHP;
        file_put_contents($path, $script);
        $this->stubs[] = $path;

        return $path;
    }

    private function fakeExecBwrap(): string
    {
        $path = sys_get_temp_dir() . '/fake-exec-bwrap-live-' . bin2hex(random_bytes(4));
        file_put_contents($path, "#!/bin/sh\nwhile [ \"$1\" != \"--\" ] && [ $# -gt 0 ]; do shift; done\nshift\nexec \"$@\"\n");
        chmod($path, 0o755);
        $this->stubs[] = $path;

        return $path;
    }

    private function root(): string
    {
        $root = sys_get_temp_dir() . '/milpa-live-refresh-' . bin2hex(random_bytes(4));
        mkdir($root . '/config', 0o777, true);
        mkdir($root . '/src', 0o777, true);
        file_put_contents($root . '/src/A.php', "<?php // a\n");
        $this->roots[] = $root;

        return $root;
    }

    private static function rmrf(string $path): void
    {
        if (! is_dir($path)) {
            return;
        }
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $f) {
            ($f->isLink() || ! $f->isDir()) ? unlink($f->getPathname()) : rmdir($f->getPathname());
        }
        rmdir($path);
    }
}
