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
use Milpa\Agent\ModelCallIntake;
use Milpa\Agent\Principal;
use Milpa\Agent\SessionStore;
use Milpa\AiGateway\RunEnd;
use Milpa\AppRuntime\Agent\AdmissionAwareRegistry;
use Milpa\AppRuntime\Agent\ConfinedWork;
use Milpa\AppRuntime\Agent\ConfinementResolver;
use Milpa\AppRuntime\Agent\DiagnosticContract;
use Milpa\AppRuntime\Agent\DiagnosticJudge;
use Milpa\AppRuntime\Agent\HouseWork;
use Milpa\AppRuntime\Agent\ObservedExecutor;
use Milpa\AppRuntime\Agent\SubAgentSpawner;
use Milpa\AppRuntime\Agent\TargetNameMatcher;
use Milpa\AppRuntime\Agent\TrialAwareRegistry;
use Milpa\AppRuntime\Agent\TrialRouter;
use Milpa\AppRuntime\Agent\TrialRunner;
use Milpa\AppRuntime\Console\Application;
use Milpa\AppRuntime\Support\Foundation;
use Milpa\AppRuntime\Support\Operations;
use Milpa\Command\Effect\Authority;
use Milpa\Command\Effect\EffectProfile;
use Milpa\Command\Effect\Externality;
use Milpa\Command\Effect\Mutation;
use Milpa\Command\Effect\Reversibility;
use Milpa\Command\Effect\Subject;
use Milpa\Command\Operation;
use Milpa\Container\DIContainer;
use Milpa\Eventing\EventDispatcher;
use Milpa\EventStore\InMemoryEventStore;
use Milpa\Runtime\Config;
use Milpa\Runtime\Kernel;
use Milpa\ToolRuntime\Contracts\ToolContext;
use Milpa\ToolRuntime\Events\ToolRuntimeEvents;
use Milpa\ToolRuntime\ToolRegistry;
use Milpa\ValueObjects\Tooling\ToolOptions;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * Regression suite for the six authority-hardening and pipeline-unification fixes:
 * atomic foundation persistence, unified pre-dispatch validation and hooks across confined paths,
 * monotonic parent-to-child withdrawal inheritance, fail-closed confinement, unified Application::all(),
 * Anthropic content_blocks DiagnosticJudge parity, and boundary-aware TargetNameMatcher.
 */
final class AuthorityHardeningAndPipelineUnificationTest extends TestCase
{
    /** @var list<string> */
    private array $roots = [];

    protected function tearDown(): void
    {
        foreach ($this->roots as $root) {
            $this->makeWritableRecursive($root);
            $this->removeTree($root);
        }
        $this->roots = [];
    }

    public function testFoundationFoundRollsBackOnReadOnlyDecisionsAndLeavesZeroOrphansOnReadOnlyFoundation(): void
    {
        $root = $this->tempRoot('foundation-ro');
        mkdir($root . '/.milpa/decisions', 0o775, true);
        $placeholder = json_encode([
            'schema' => 'milpa.foundation/v1',
            'domain' => null,
            'objective' => null,
            'boundaries' => [],
            'authorities' => ['product' => 'human', 'destructive_changes' => 'human'],
            'founded_at' => null,
        ], \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES) . "\n";
        $foundationPath = $root . '/.milpa/foundation.json';
        file_put_contents($foundationPath, $placeholder);

        // 1. Read-only foundation.json: must fail closed and create zero actas.
        chmod($foundationPath, 0o444);
        $roFoundation = Foundation::found(['domain' => 'lab-canary', 'objective' => 'Verify atomic persistence'], $root);
        self::assertFalse($roFoundation['ok']);
        self::assertSame($placeholder, file_get_contents($foundationPath));
        self::assertSame([], glob($root . '/.milpa/decisions/*.md'));

        // 2. Read-only .milpa/decisions/: must fail closed AND roll back foundation.json to placeholder.
        chmod($foundationPath, 0o644);
        chmod($root . '/.milpa/decisions', 0o555);
        $roDecisions = Foundation::found(['domain' => 'lab-canary', 'objective' => 'Verify atomic persistence'], $root);
        self::assertFalse($roDecisions['ok']);
        self::assertSame($placeholder, file_get_contents($foundationPath));
        self::assertSame([], glob($root . '/.milpa/decisions/*.md'));

        // 3. Restored write permissions: clean retry produces exact pair with a single 0001 acta.
        chmod($root . '/.milpa/decisions', 0o775);
        $ok = Foundation::found(['domain' => 'lab-canary', 'objective' => 'Verify atomic persistence'], $root);
        self::assertTrue($ok['ok'], (string) ($ok['error'] ?? ''));
        $actas = glob($root . '/.milpa/decisions/*.md') ?: [];
        self::assertCount(1, $actas);
        self::assertSame('0001-fundacion.md', basename($actas[0]));
        self::assertSame('founded', Foundation::verdict($root)['verdict']);
    }

    public function testTrialAwareRegistryEnforcesClosedSchemaAndHooksAcrossTrialAndDomainWork(): void
    {
        $root = $this->tempRoot('trial-precheck');
        $bwrap = $this->fakePassThroughBwrap($root);
        $trialStub = $root . '/stub-trial.php';
        $workStub = $root . '/stub-work.php';
        file_put_contents($trialStub, "<?php\nfile_put_contents(" . var_export($root . '/trial-marks.txt', true) . ", 'TRIAL', FILE_APPEND);\necho json_encode(['ok' => true, 'keys' => array_keys(json_decode(\$argv[2] ?? '{}', true) ?: [])]);\n");
        file_put_contents($workStub, '<?php file_put_contents(' . var_export($root . '/marks.txt', true) . ", 'WORK', FILE_APPEND); echo json_encode(['ok' => true]);\n");

        $dispatcher = new EventDispatcher(new NullLogger());
        $veto = false;
        $shortCircuit = false;
        $hookCalls = 0;
        $dispatcher->subscribe(ToolRuntimeEvents::TOOL_EXECUTING, static function (string $eventName, array $payload) use (&$veto, &$shortCircuit, &$hookCalls): void {
            ++$hookCalls;
            if ($shortCircuit) {
                $payload['slot']->shortCircuit(['ok' => true, 'cached' => true]);
            } elseif ($veto) {
                $payload['slot']->stop();
            }
        });

        $closedSchema = [
            'type' => 'object',
            'properties' => ['mark' => ['type' => 'string', 'enum' => ['A', 'B']]],
            'required' => ['mark'],
            'additionalProperties' => false,
        ];
        $openSchema = [
            'type' => 'object',
            'properties' => ['mark' => ['type' => 'string', 'enum' => ['A', 'B']]],
            'required' => ['mark'],
            'additionalProperties' => true,
        ];
        $effects = new EffectProfile(Mutation::Persistent, Externality::None, Reversibility::ManualRecovery, Authority::WriteAsUser, subject: Subject::Data);
        $probeOp = new Operation('probe:mark', 'Closed write', static fn (array $i): array => ['ok' => true], inputSchema: $closedSchema, mutating: true, scopes: ['probe:write'], effects: $effects);
        $openOp = new Operation('probe:open', 'Open write', static fn (array $i): array => ['ok' => true], inputSchema: $openSchema, mutating: true, scopes: ['probe:write'], effects: $effects);
        $composableOp = new Operation('make', 'Composable closed write', static fn (array $i): array => ['ok' => true], inputSchema: $closedSchema, mutating: true, scopes: ['probe:write'], effects: $effects);

        $inner = new ToolRegistry(new NullLogger(), $dispatcher);
        $inner->register('probe_mark', 'Closed write', $closedSchema, static fn (array $i): array => ['ok' => true], new ToolOptions(mutating: true, scopes: ['probe:write']));
        $inner->register('probe_open', 'Open write', $openSchema, static fn (array $i): array => ['ok' => true], new ToolOptions(mutating: true, scopes: ['probe:write']));
        $inner->register('make', 'Composable closed write', $closedSchema, static fn (array $i): array => ['ok' => true], new ToolOptions(mutating: true, scopes: ['probe:write']));

        $runner = new TrialRunner(bwrap: $bwrap);
        $router = new TrialRouter($root, $runner, $trialStub);
        $registry = new TrialAwareRegistry(new AdmissionAwareRegistry($inner), $router, [$probeOp, $openOp, $composableOp]);
        $ctx = new ToolContext(principal: 'seat', channel: 'cli', scopes: ['probe:write']);

        // 1. trial-extra: undeclared extra property rejected BEFORE creating any trial workspace.
        $trialExtra = $registry->call('probe_mark', ['mark' => 'A', 'extra' => 'undeclared'], $ctx);
        self::assertFalse($trialExtra->success);
        self::assertStringContainsString('extra', (string) $trialExtra->error);
        self::assertDirectoryDoesNotExist($root . '/var/trials');

        // 2. trial-hook-veto: tool.executing slot.stop() blocks trial before materializing.
        $veto = true;
        $trialVeto = $registry->call('probe_mark', ['mark' => 'A'], $ctx);
        self::assertFalse($trialVeto->success);
        self::assertStringContainsString('vetoed', (string) $trialVeto->error);
        self::assertSame(1, $hookCalls);
        self::assertDirectoryDoesNotExist($root . '/var/trials');
        $veto = false;

        // 3. trial-hook-cache: tool.executing slot.shortCircuit() returns cached data without materializing.
        $shortCircuit = true;
        $trialCached = $registry->call('probe_mark', ['mark' => 'A'], $ctx);
        self::assertTrue($trialCached->success);
        self::assertTrue((bool) ($trialCached->data['cached'] ?? false));
        self::assertDirectoryDoesNotExist($root . '/var/trials');
        $shortCircuit = false;

        // 4. Positive control: open schema allows extra property in trial.
        $openOk = $registry->call('probe_open', ['mark' => 'A', 'extra' => 'allowed'], $ctx);
        self::assertTrue($openOk->success, (string) $openOk->error);
        self::assertSame(['mark', 'extra'], $openOk->data['output']['keys'] ?? null);

        // 5. Composable workspace selector passes closed schema, while any other extra key still fails.
        $composableOk = $registry->call('make', ['mark' => 'A', 'workspace' => 'new'], $ctx);
        self::assertTrue($composableOk->success, (string) $composableOk->error);
        $composableExtra = $registry->call('make', ['mark' => 'A', 'workspace' => 'new', 'extra' => 'nope'], $ctx);
        self::assertFalse($composableExtra->success);
        self::assertStringContainsString('extra', (string) $composableExtra->error);
        self::assertSame('TRIALTRIAL', file_get_contents($root . '/trial-marks.txt'), 'the two that were let through ran, and nothing else did');

        // 6. Confined domain work (work-extra and work-hook-veto) also enforces schema + hooks before running.
        require_once \dirname(__DIR__) . '/Fixtures/ProbeWorkPlugin.php';
        $workPlugin = new \Milpa\AppRuntime\Tests\Fixtures\Plugins\Probe\ProbeWorkPlugin($probeOp);
        $registry->runsWorkInTheHouse(
            new HouseWork($root, static fn (): array => [$workPlugin], null, $runner),
            new ConfinedWork($root, $runner, $workStub),
        );
        self::assertTrue($router->workFor($probeOp)?->confined === true);

        $workExtra = $registry->call('probe_mark', ['mark' => 'A', 'extra' => 'undeclared'], $ctx);
        self::assertFalse($workExtra->success);
        self::assertStringContainsString('extra', (string) $workExtra->error);
        self::assertFileDoesNotExist($root . '/marks.txt');

        $veto = true;
        $workVeto = $registry->call('probe_mark', ['mark' => 'A'], $ctx);
        self::assertFalse($workVeto->success);
        self::assertStringContainsString('vetoed', (string) $workVeto->error);
        self::assertFileDoesNotExist($root . '/marks.txt');
        $veto = false;

        $workOk = $registry->call('probe_mark', ['mark' => 'A'], $ctx);
        self::assertTrue($workOk->success, (string) $workOk->error);
        self::assertTrue((bool) ($workOk->data['ran_in_house'] ?? false));
        self::assertSame('WORK', file_get_contents($root . '/marks.txt'));
    }

    public function testSubAgentSpawnerInheritsAncestorRemovedOptionsMonotonically(): void
    {
        $store = new SessionStore(new InMemoryEventStore());
        $store->start('root', 'Parent goal', AutonomyMode::Auto);
        $store->removeOption('root', 'probe_mark', 'denied-by-policy', 'withdrawn from root');

        $seenBrief = '';
        $spawner = new SubAgentSpawner(
            $store,
            'root',
            static function (string $brief, string $childId) use (&$seenBrief): array {
                $seenBrief = $brief;

                return ['ok' => true, 'answer' => 'done', 'steps' => 1, 'endedBecause' => RunEnd::FinalAnswer->value];
            },
        );
        $result = ($spawner->operation()->handler)(['brief' => 'Inspect status', 'deny' => ['extra_tool']]);
        self::assertTrue($result['ok']);

        $childId = (string) $result['sub_session'];
        $child = $store->load($childId);
        self::assertNotNull($child);
        self::assertContains('extra_tool', $child->removedOptions);
        self::assertContains('probe_mark', $child->removedOptions);
        self::assertStringContainsString('probe_mark', $seenBrief);

        $codes = [];
        foreach ($store->stream($childId) as $event) {
            if ($event->type === 'session.option_removed') {
                $codes[$event->payload['option']] = $event->payload['reason']['code'] ?? null;
            }
        }
        self::assertSame('denied-by-delegation', $codes['extra_tool'] ?? null);
        self::assertSame('inherited-from-parent', $codes['probe_mark'] ?? null);

        // Positive control: a fresh root without withdrawals adds none to its child.
        $store->start('clean-root', 'Clean goal', AutonomyMode::Auto);
        $cleanSpawner = new SubAgentSpawner(
            $store,
            'clean-root',
            static fn (): array => ['ok' => true, 'answer' => 'done', 'steps' => 1, 'endedBecause' => RunEnd::FinalAnswer->value],
        );
        $cleanRes = ($cleanSpawner->operation()->handler)(['brief' => 'Inspect clean']);
        self::assertTrue($cleanRes['ok']);
        self::assertSame([], $store->load((string) $cleanRes['sub_session'])?->removedOptions);
    }

    public function testFailClosedConfinementRefusesUnconfinedMutationsWhenBubblewrapIsUnavailable(): void
    {
        $root = $this->tempRoot('confinement-failclosed');
        $unavailable = new TrialRunner(bwrap: '/nonexistent/bwrap-binary');
        $effects = new EffectProfile(Mutation::Persistent, Externality::None, Reversibility::ManualRecovery, Authority::WriteAsUser, subject: Subject::Data);
        $mutatingOp = new Operation('probe:mark', 'Write', static fn (array $i): array => ['ok' => true], mutating: true, scopes: ['probe:write'], effects: $effects);
        $readOp = new Operation('probe:read', 'Read', static fn (array $i): array => ['ok' => true, 'read' => true], mutating: false, scopes: ['probe:read'], effects: EffectProfile::readOnly());

        $hostCalls = 0;
        $inner = new ToolRegistry(new NullLogger());
        $inner->register('probe_mark', 'Write', ['type' => 'object'], static function () use (&$hostCalls): array {
            ++$hostCalls;

            return ['ok' => true];
        }, new ToolOptions(mutating: true, scopes: ['probe:write']));
        $inner->register('probe_read', 'Read', ['type' => 'object'], static fn (): array => ['ok' => true, 'read' => true], new ToolOptions(mutating: false, scopes: ['probe:read']));

        $router = new TrialRouter($root, $unavailable, '/unused', failClosedWhenUnavailable: true);
        $registry = new TrialAwareRegistry($inner, $router, [$mutatingOp, $readOp]);
        $ctx = new ToolContext(principal: 'seat', channel: 'cli', scopes: ['probe:write', 'probe:read']);

        self::assertTrue($router->failsClosedWithoutConfinement());
        $refused = $registry->call('probe_mark', [], $ctx);
        self::assertFalse($refused->success);
        self::assertStringContainsString('Confinement is required', (string) $refused->error);
        self::assertSame(0, $hostCalls, 'handler must never execute on host when confinement is required but unavailable');

        $read = $registry->call('probe_read', [], $ctx);
        self::assertTrue($read->success);

        // ConfinementResolver honors agent.requireConfinement: true even when trialWorkspace is false.
        $container = new DIContainer();
        $container->registerService(Config::class, new Config(['agent' => ['trialWorkspace' => false, 'requireConfinement' => true]]));
        $kernel = Kernel::boot(['root' => $root, 'container' => $container, 'toolRegistry' => $inner, 'plugins' => []]);
        $resolved = ConfinementResolver::trialRouter($container, $kernel, $ctx);
        self::assertNotNull($resolved);
        self::assertTrue($resolved->failsClosedWithoutConfinement());

        // Escape hatch: explicit trialWorkspace: false without requireConfinement disables confinement cleanly.
        $offContainer = new DIContainer();
        $offContainer->registerService(Config::class, new Config(['agent' => ['trialWorkspace' => false]]));
        $offKernel = Kernel::boot(['root' => $root, 'container' => $offContainer, 'toolRegistry' => $inner, 'plugins' => []]);
        self::assertNull(ConfinementResolver::trialRouter($offContainer, $offKernel, $ctx));
    }

    public function testConfinementResolverEnablesComposableConfinedTestingForWildcardScopeCallers(): void
    {
        if (!(new TrialRunner())->available()) {
            self::markTestSkipped('Host confinement (Bubblewrap) is unavailable in this environment.');
        }

        $root = $this->tempRoot('wildcard-confined-test');
        $inner = new ToolRegistry(new NullLogger());
        $testSchema = [
            'type' => 'object',
            'properties' => [
                'path' => ['type' => 'string'],
                'plugin' => ['type' => 'string'],
                'filter' => ['type' => 'string'],
            ],
            'required' => [],
        ];
        $configSchema = [
            'type' => 'object',
            'properties' => ['key' => ['type' => 'string']],
            'required' => ['key'],
        ];
        $testOp = new Operation(
            name: 'test',
            description: 'Run test suite',
            handler: static fn (): array => ['ok' => true],
            inputSchema: $testSchema,
            mutating: true,
            effects: new EffectProfile(Mutation::Ephemeral, Externality::Public, Reversibility::ManualRecovery, Authority::WriteAsUser, subject: Subject::Data),
        );
        $configOp = new Operation(
            name: 'config:set',
            description: 'Set config',
            handler: static fn (): array => ['ok' => true],
            inputSchema: $configSchema,
            mutating: true,
            effects: new EffectProfile(Mutation::Persistent, Externality::None, Reversibility::Compensatable, Authority::WriteAsUser, subject: Subject::Configuration),
        );
        $inner->register('test', 'Run test suite', $testSchema, static fn (): array => ['ok' => true], new ToolOptions(mutating: true));
        $inner->register('config_set', 'Set config', $configSchema, static fn (): array => ['ok' => true], new ToolOptions(mutating: true));

        $container = new DIContainer();
        $container->registerService(Config::class, new Config([]));
        $kernel = Kernel::boot(['root' => $root, 'container' => $container, 'toolRegistry' => $inner, 'plugins' => []]);

        foreach ([new ToolContext(principal: 'cli', channel: 'cli', scopes: ['*']), null] as $authority) {
            $router = ConfinementResolver::trialRouter($container, $kernel, $authority);
            self::assertNotNull($router);
            self::assertTrue($router->eligible($testOp), 'test must be trial-eligible even for wildcard-scope callers');
            self::assertTrue($router->isComposable($testOp), 'test must be composable even for wildcard-scope callers');

            $registry = new TrialAwareRegistry($inner, $router, [$testOp, $configOp]);
            $byName = array_column($registry->getToolSummaries(), null, 'name');
            self::assertArrayHasKey('workspace', $byName['test']['inputSchema']['properties'] ?? [], 'test schema must offer optional workspace for *-scope sessions');
            self::assertSame('string', $byName['test']['inputSchema']['properties']['workspace']['type'] ?? null);
            self::assertNotContains('workspace', $byName['test']['inputSchema']['required'] ?? []);
            // Negative control: non-composable operations never gain workspace.
            self::assertArrayNotHasKey('workspace', $byName['config_set']['inputSchema']['properties'] ?? []);
        }
    }

    public function testApplicationAllDelegatesToOperationsAllWithBorrowedCeilings(): void
    {
        $root = $this->tempRoot('app-all-parity');
        mkdir($root . '/config', 0o775, true);
        file_put_contents($root . '/config/boot.php', "<?php\nreturn ['container' => new \\Milpa\\Container\\DIContainer(), 'plugins' => []];\n");
        file_put_contents($root . '/config/operations.php', "<?php\nreturn [\n    \\Milpa\\AppRuntime\\Operations\\ConfigOperations::class,\n    \\Milpa\\AppRuntime\\Operations\\SequenceOperations::class,\n];\n");

        $app = new Application($root);
        $allMethod = new \ReflectionMethod($app, 'all');
        $allMethod->setAccessible(true);
        /** @var list<Operation> $fromApp */
        $fromApp = $allMethod->invoke($app);

        $kernelMethod = new \ReflectionMethod($app, 'kernel');
        $kernelMethod->setAccessible(true);
        /** @var Kernel $kernel */
        $kernel = $kernelMethod->invoke($app);
        $fromOperations = Operations::all($kernel, $root);

        $appMap = [];
        foreach ($fromApp as $op) {
            $appMap[$op->name] = $op->effectCeiling()->toArray();
        }
        $opsMap = [];
        foreach ($fromOperations as $op) {
            $opsMap[$op->name] = $op->effectCeiling()->toArray();
        }

        self::assertSame($opsMap, $appMap);
        self::assertArrayHasKey('config:set', $appMap);
        self::assertTrue($appMap['config:set']['fully_classified']);
    }

    public function testDiagnosticJudgeAcceptsAndRejectsAnthropicContentBlocksToolResultsWithOpenAiParity(): void
    {
        $doc = "{\"count\":7}\n";
        $sha = hash('sha256', $doc);
        $page = [
            'ok' => true,
            'path' => 'facts.json',
            'sha256' => $sha,
            'offset' => 0,
            'next_offset' => \strlen($doc),
            'total_bytes' => \strlen($doc),
            'content' => $doc,
            'next_cursor' => null,
        ];
        $pageJson = json_encode($page, \JSON_THROW_ON_ERROR);

        $events = new InMemoryEventStore();
        $store = new SessionStore($events);
        $store->start('s-anth', 'Read facts.json', AutonomyMode::Auto);
        DiagnosticContract::record($events, 's-anth', [
            'path' => 'facts.json',
            'sha256' => $sha,
            'fields' => ['result' => 'count'],
            'equals' => [],
        ], new ObservedExecutor(new Principal('test', true), 'cli'));
        $store->recordToolCall('s-anth', 'source_page', ['path' => 'facts.json'], $pageJson, true, false);

        $intake = ModelCallIntake::fromChannelPayload('https://api.anthropic.com/v1/messages', [
            'model' => 'claude-sonnet-4-5',
            'messages' => [
                ['role' => 'user', 'content' => 'Read facts.json'],
                ['role' => 'assistant', 'content' => [['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'source_page', 'input' => ['path' => 'facts.json']]]],
                ['role' => 'user', 'content' => [['type' => 'tool_result', 'tool_use_id' => 'toolu_1', 'content' => $pageJson]]],
            ],
        ]);
        $store->recordModelCall('s-anth', $intake);

        $stream = $store->stream('s-anth');
        $accepted = DiagnosticJudge::derive('s-anth', $stream, '{"result":7}');
        self::assertSame('accepted', $accepted->status);
        self::assertSame('complete_projection_matches', $accepted->reason);

        $rejected = DiagnosticJudge::derive('s-anth', $stream, '{"result":8}');
        self::assertSame('rejected', $rejected->status);
        self::assertSame('report_disagrees_with_delivered_document', $rejected->reason);
    }

    public function testTargetNameMatcherRequiresBoundariesAndNeverMatchesAccidentalSubstrings(): void
    {
        self::assertFalse(TargetNameMatcher::matches('Write marker A in the isolated probe file.', 'B'));
        self::assertTrue(TargetNameMatcher::matches('Write marker B in the isolated probe file.', 'B'));
        self::assertFalse(TargetNameMatcher::matches('a blogging platform', 'Blog'));
        self::assertTrue(TargetNameMatcher::matches('disable milpa/devtools now', 'milpa/devtools'));
        self::assertTrue(TargetNameMatcher::matches('delete /var/data/item.txt', '/var/data/item.txt'));
        self::assertFalse(TargetNameMatcher::matches('   ', '   '));
    }

    private function tempRoot(string $prefix): string
    {
        $root = sys_get_temp_dir() . '/milpa-' . $prefix . '-' . bin2hex(random_bytes(5));
        mkdir($root, 0o775, true);
        $this->roots[] = $root;

        return $root;
    }

    private function fakePassThroughBwrap(string $root): string
    {
        $path = $root . '/fake-bwrap.sh';
        $script = <<<'SH'
#!/bin/sh
if [ "$1" = "--version" ]; then
    echo "bubblewrap 0.11.0"
    exit 0
fi
chdir=""
while [ $# -gt 0 ]; do
    case "$1" in
        --chdir) chdir="$2"; shift 2 ;;
        --bind|--ro-bind|--dev-bind|--setenv) shift 3 ;;
        --dev|--proc|--tmpfs|--dir|--unsetenv) shift 2 ;;
        --) shift; break ;;
        *) shift ;;
    esac
done
if [ -n "$chdir" ] && [ -d "$chdir" ]; then
    cd "$chdir" || exit 1
fi
exec "$@"
SH;
        file_put_contents($path, $script);
        chmod($path, 0o755);

        return $path;
    }

    private function makeWritableRecursive(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        @chmod($dir, 0o775);
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::SELF_FIRST,
        );
        foreach ($it as $item) {
            if ($item instanceof \SplFileInfo) {
                @chmod($item->getPathname(), $item->isDir() ? 0o775 : 0o644);
            }
        }
    }

    private function removeTree(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($it as $item) {
            if ($item instanceof \SplFileInfo) {
                $item->isDir() && !$item->isLink() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
            }
        }
        @rmdir($dir);
    }
}
