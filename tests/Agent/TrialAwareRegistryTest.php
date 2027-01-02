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
use Milpa\Agent\ProgressReceipt;
use Milpa\Agent\SessionStore;
use Milpa\AppRuntime\Agent\ConsentBridge;
use Milpa\AppRuntime\Agent\SessionProgressProbe;
use Milpa\AppRuntime\Agent\TrialAwareRegistry;
use Milpa\AppRuntime\Agent\TrialRouter;
use Milpa\AppRuntime\Agent\TrialRunner;
use Milpa\AppRuntime\Agent\TrialStagingState;
use Milpa\Command\Effect\Authority;
use Milpa\Command\Effect\EffectProfile;
use Milpa\Command\Effect\Externality;
use Milpa\Command\Effect\Mutation;
use Milpa\Command\Effect\Reversibility;
use Milpa\Command\Effect\Subject;
use Milpa\Command\Operation;
use Milpa\EventStore\InMemoryEventStore;
use Milpa\ToolRuntime\ToolRegistry;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * The executor asks the SAME router the gate asked (greenhouse decisions/0069 §11): with a plan the
 * call runs in the trial and leaves `session.trial_run_recorded`; without one it reaches the
 * registered tool untouched. The host does not change either way (B1).
 */
final class TrialAwareRegistryTest extends TestCase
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

    public function testACallWithAPlanRunsInTheTrialBranchAndIsRecorded(): void
    {
        // A fake bwrap that ignores its flags and execs the command: it proves the DECORATOR routes a
        // planned call into the runner and records it, without needing a namespace the CI lacks. The
        // CONFINEMENT itself — host untouched, network unreachable — is the next test, under real bwrap.
        $runner = new TrialRunner(bwrap: $this->fakeExecBwrap());
        $root = $this->root();
        $eventos = new InMemoryEventStore();
        $almacen = new SessionStore($eventos);
        $almacen->start('s-1', 'goal', AutonomyMode::Ask);
        $llamadas = 0;
        $registro = $this->registry($root, $runner, $almacen, $llamadas);

        $result = $registro->call('config_set', ['key' => 'a']);

        self::assertTrue($result->success, (string) $result->error);
        self::assertSame(0, $llamadas, 'the registered handler did not run on the host: the trial did');
        self::assertIsArray($result->data);
        // THE RESULT TELLS THE AGENT IT RAN IN A TRIAL AND HOW TO APPLY IT — else the agent reports
        // false success and the human's intent is silently dropped into a disposable copy (measured
        // on a lab machine, greenhouse evidence/0274).
        self::assertTrue($result->data['ran_in_trial'] ?? null);
        self::assertFalse($result->data['applied'] ?? null, 'a trial is not applied until it is promoted');
        self::assertSame('added', $result->data['changed']['touched.txt'] ?? null, 'the agent sees WHAT the trial changed');
        self::assertSame('sandbox:promote', $result->data['to_apply']['operation'] ?? null);
        self::assertSame($result->data['workspace'], $result->data['to_apply']['arguments']['workspace'] ?? null);
        self::assertSame('sandbox:discard', $result->data['to_discard']['operation'] ?? null);
        self::assertStringContainsString('sandbox:promote', (string) ($result->data['note'] ?? ''));
        self::assertSame('config:set', $result->data['output']['operation'] ?? null, 'the operation output is kept under `output`');
        self::assertIsArray($result->meta['trial'] ?? null);
        self::assertSame(0, $result->meta['trial']['exit']);
        self::assertArrayHasKey('touched.txt', $result->meta['trial']['report']);

        $hechos = array_values(array_filter($eventos->replay('agent-session:s-1'), static fn ($e): bool => $e->type === 'session.trial_run_recorded'));
        self::assertCount(1, $hechos);
        self::assertSame($result->meta['trial']['workspace'], $hechos[0]->payload['workspace']);
        self::assertSame('config:set', $hechos[0]->payload['operation']);
        self::assertSame(['fs' => 'ro-root+rw-copy', 'net' => 'unshared', 'pid' => 'unshared'], $hechos[0]->payload['bounds']);
        self::assertSame(0, $hechos[0]->payload['exit']);
        self::assertSame('added', $hechos[0]->payload['report']['touched.txt']['status']);
        self::assertNotEmpty($hechos[0]->payload['arguments_digest']);
        $effects = array_values(array_filter($almacen->stream('s-1'), static fn ($e) => $e->type === 'session.effect_observed'));
        self::assertCount(1, $effects);
        self::assertTrue($effects[0]->payload['observation']['known']);
        self::assertCount(1, $effects[0]->payload['observation']['artifacts']);
        $registro->call('config_set', ['key' => 'a']);
        $effects = array_values(array_filter($almacen->stream('s-1'), static fn ($e) => $e->type === 'session.effect_observed'));
        self::assertCount(2, $effects);
        self::assertSame([], $effects[1]->payload['observation']['artifacts']);

    }

    public function testACallWithoutAPlanReachesTheRegisteredToolUntouched(): void
    {
        $root = $this->root();
        $almacen = new SessionStore(new InMemoryEventStore());
        $almacen->start('s-1', 'goal', AutonomyMode::Ask);
        $llamadas = 0;
        $registro = $this->registry($root, new TrialRunner(bwrap: '/nonexistent/bwrap'), $almacen, $llamadas);

        $result = $registro->call('config_set', ['key' => 'a']);

        self::assertTrue($result->success);
        self::assertSame(1, $llamadas, 'no sandbox, no plan: the tool itself ran');
        self::assertSame('a', $result->data['written']['key'], 'the registered tool ran on the host with the call args');
        self::assertArrayNotHasKey('trial', $result->meta);
    }

    public function testStandaloneAppendNarrowsTheOfferUntilPromotionReturnsDomainSuccess(): void
    {
        $root = $this->root();
        $sessions = new SessionStore(new InMemoryEventStore());
        $sessions->start('s-1', 'goal', AutonomyMode::Ask);
        $inner = new ToolRegistry(new NullLogger());
        $inner->register('implement', 'stages a part', ['type' => 'object'], static fn (): array => ['unexpected' => true]);
        $promotions = [];
        $inner->register(
            'sandbox_promote',
            'promotes a trial',
            ['type' => 'object'],
            static function (array $args) use (&$promotions): array {
                $promotions[] = $args['workspace'];
                return ['ok' => count($promotions) > 1, 'promoted' => count($promotions) > 1 ? ['src/Plugins/Owned/Services/TodoItemRenderer.php.milpa-part'] : []];
            }
        );
        $inner->register('source_read', 'reads source', ['type' => 'object'], static fn (): array => ['ok' => true]);
        $implement = new Operation(
            name: 'implement',
            description: 'stages a part',
            handler: static fn (): array => ['unexpected' => true],
            mutating: true,
            effects: new EffectProfile(
                mutation: Mutation::Persistent,
                externality: Externality::None,
                reversibility: Reversibility::Compensatable,
                authority: Authority::WriteAsUser,
                subject: Subject::Executable,
            ),
        );
        $promote = new Operation(
            name: 'sandbox:promote',
            description: 'promotes a trial',
            handler: static fn (): array => ['unexpected' => true],
            mutating: true
        );
        $router = new TrialRouter(
            $root,
            new TrialRunner(bwrap: $this->fakeExecBwrap()),
            dirname(__DIR__) . '/Fixtures/trial-staged-part-runner.php'
        );
        $door = new TrialAwareRegistry($inner, $router, [$implement, $promote], $sessions, 's-1');
        $offer = new ConsentBridge($door);

        self::assertSame(['implement', 'sandbox_promote', 'source_read'], array_column($offer->getToolSummaries(), 'name'));
        $part = $door->call('implement', $this->stage($root, 'append'));
        self::assertTrue($part->success, (string) $part->error);
        self::assertSame(['src/Plugins/Owned/Services/TodoItemRenderer.php.milpa-part' => 'modified'], $part->data['changed']);
        self::assertSame(['sandbox_promote'], array_column($offer->getToolSummaries(), 'name'));

        $workspace = $part->data['to_apply']['arguments']['workspace'];
        $rejected = $door->call('sandbox_promote', ['workspace' => $workspace]);
        self::assertSame(false, $rejected->data['ok']);
        self::assertSame(['sandbox_promote'], array_column($offer->getToolSummaries(), 'name'), 'a domain failure leaves the part pending');
        $accepted = $door->call('sandbox_promote', ['workspace' => $workspace]);
        self::assertSame(true, $accepted->data['ok']);
        self::assertSame(['implement', 'sandbox_promote', 'source_read'], array_column($offer->getToolSummaries(), 'name'));
    }

    /**
     * Inside an explicit composable workspace (`workspace="new"` / `workspace="w..."`), staging a multipart
     * chunk keeps the `.milpa-part` inside that same open trial: the runtime MUST NOT lock the tool catalogue
     * to `sandbox_promote` or force early promotion of an incomplete `.milpa-part` file (greenhouse evidence/1297).
     */
    public function testStagedMultipartPartInsideExplicitComposableWorkspaceDoesNotLockOfferToPromote(): void
    {
        $root = $this->root();
        $sessions = new SessionStore(new InMemoryEventStore());
        $sessions->start('s-1', 'goal', AutonomyMode::Ask);
        $inner = new ToolRegistry(new NullLogger());
        $inner->register('implement', 'stages a part', ['type' => 'object'], static fn (): array => ['unexpected' => true]);
        $inner->register('sandbox_promote', 'promotes a trial', ['type' => 'object'], static fn (): array => ['ok' => true]);
        $inner->register('source_read', 'reads source', ['type' => 'object'], static fn (): array => ['ok' => true]);
        $implement = new Operation(
            name: 'implement',
            description: 'stages a part',
            handler: static fn (): array => ['unexpected' => true],
            mutating: true,
            effects: new EffectProfile(
                mutation: Mutation::Persistent,
                externality: Externality::None,
                reversibility: Reversibility::Compensatable,
                authority: Authority::WriteAsUser,
                subject: Subject::Executable,
            ),
        );
        $promote = new Operation(
            name: 'sandbox:promote',
            description: 'promotes a trial',
            handler: static fn (): array => ['unexpected' => true],
            mutating: true,
        );
        $router = new TrialRouter(
            $root,
            new TrialRunner(bwrap: $this->fakeExecBwrap()),
            dirname(__DIR__) . '/Fixtures/trial-staged-part-runner.php',
        );
        $door = new TrialAwareRegistry($inner, $router, [$implement, $promote], $sessions, 's-1');
        $offer = new ConsentBridge($door);

        $part = $door->call('implement', $this->stage($root, 'start') + ['workspace' => 'new']);
        self::assertTrue($part->success, (string) $part->error);
        self::assertSame(['src/Plugins/Owned/Services/TodoItemRenderer.php.milpa-part' => 'added'], $part->data['changed']);
        self::assertSame(
            ['implement', 'sandbox_promote', 'source_read'],
            array_column($offer->getToolSummaries(), 'name'),
            'explicit composable workspace stays open for append/finish without forcing sandbox:promote',
        );
        self::assertSame('active_standalone_part', $part->data['staging_state']);
        self::assertSame(
            ['amend', 'append', 'finish', 'reset', ...(TrialStagingState::supportsDiscard() ? ['discard'] : [])],
            array_column(array_column($part->data['allowed_next'], 'args'), 'mode'),
        );
        self::assertSame('sandbox:promote', $part->data['to_apply']['operation']);
        self::assertArrayNotHasKey('applies', $part->data);
    }

    public function testAnImplicitStartSurvivesReopeningWithoutForcingPromotionAndKeepsTheOriginalDigest(): void
    {
        $root = $this->root();
        $sessions = new SessionStore(new InMemoryEventStore());
        $sessions->start('s-1', 'goal', AutonomyMode::Auto);
        $inner = new ToolRegistry(new NullLogger());
        foreach (['implement', 'sandbox_promote', 'sandbox_discard'] as $name) {
            $inner->register($name, 'trial', ['type' => 'object'], static fn (): array => ['unexpected' => true]);
        }
        $implement = new Operation(
            name: 'implement',
            description: 'stages a part',
            handler: static fn (): array => [],
            mutating: true,
            effects: new EffectProfile(
                mutation: Mutation::Persistent,
                externality: Externality::None,
                reversibility: Reversibility::Compensatable,
                authority: Authority::WriteAsUser,
                subject: Subject::Executable,
            ),
        );
        $router = new TrialRouter(
            $root,
            new TrialRunner(bwrap: $this->fakeExecBwrap()),
            dirname(__DIR__) . '/Fixtures/trial-staged-part-runner.php'
        );
        $open = static fn () => new TrialAwareRegistry($inner, $router, [$implement], $sessions, 's-1');
        $first = $open();
        $arguments = $this->stage($root, 'start');
        $all = ['implement', 'sandbox_promote', 'sandbox_discard'];
        $result = $first->call('implement', $arguments);
        self::assertTrue($result->success, (string) $result->error);
        $data = $result->data;
        self::assertTrue($data['composable'] ?? false);
        self::assertArrayNotHasKey('applies', $data);
        self::assertSame($data['workspace'], $data['to_discard']['arguments']['workspace']);
        self::assertStringContainsString('workspace="' . $data['workspace'] . '"', $data['note']);
        self::assertStringContainsString('mode=append', $data['note']);
        self::assertStringContainsString('sandbox:discard', $data['note']);
        self::assertSame($all, array_column($first->getToolSummaries(), 'name'));

        $run = array_values(array_filter($sessions->stream('s-1'), static fn ($event) => $event->type === 'session.trial_run_recorded'))[0];
        self::assertSame(\Milpa\Agent\EffectObservation::argumentsDigest($arguments), $run->payload['arguments_digest']);
        $raw = json_encode($data, JSON_THROW_ON_ERROR);
        $sessions->recordToolCall('s-1', 'implement', $arguments, $raw, true, true, strlen($raw), false);
        self::assertSame($all, array_column($open()->getToolSummaries(), 'name'));

        // Before the transition an unselected start offered an individual handoff.
        unset($data['composable']);
        $legacy = json_encode($data, JSON_THROW_ON_ERROR);
        $sessions->recordToolCall('s-1', 'implement', $arguments, $legacy, true, true, strlen($legacy), false);
        self::assertSame(['sandbox_promote'], array_column($open()->getToolSummaries(), 'name'));

        // A past offer is not a current transition. Neither a mixed diff
        // nor a broken marker can trap the catalogue on an impossible call.
        $ws = $router->workspace($data['workspace']);
        self::assertNotNull($ws);
        $sameLeg = $open();
        file_put_contents($ws->copy . '/other.txt', 'mixed');
        self::assertSame($all, array_column($sameLeg->getToolSummaries(), 'name'));
        self::assertSame($all, array_column($open()->getToolSummaries(), 'name'));
        unlink($ws->copy . '/other.txt');
        self::assertSame(['sandbox_promote'], array_column($open()->getToolSummaries(), 'name'));
        file_put_contents($ws->baseDirectory() . '/staging-attribution.json', '{"pending":true}');
        self::assertSame($all, array_column($open()->getToolSummaries(), 'name'));
    }

    /** @return iterable<string, array{string}> */
    public static function multipartContinuationModes(): iterable
    {
        yield 'append' => ['append'];
        yield 'amend' => ['amend'];
        yield 'reset from live' => ['reset'];
    }

    #[DataProvider('multipartContinuationModes')]
    public function testAnAcceptedMultipartChangeRemainsTheOnlyOfferAfterTheAgentIsReopened(string $mode): void
    {
        $root = $this->root();
        $sessions = new SessionStore(new InMemoryEventStore());
        $sessions->start('s-1', 'goal', AutonomyMode::Ask);
        $inner = new ToolRegistry(new NullLogger());
        $inner->register('implement', 'stages a part', ['type' => 'object'], static fn (): array => ['unexpected' => true]);
        $inner->register('sandbox_promote', 'promotes a trial', ['type' => 'object'], static fn (): array => ['ok' => true]);
        $inner->register('sandbox_discard', 'discards a trial', ['type' => 'object'], static fn (): array => ['ok' => true]);
        $inner->register('source_read', 'reads source', ['type' => 'object'], static fn (): array => ['ok' => true]);
        $implement = new Operation(
            name: 'implement',
            description: 'stages a part',
            handler: static fn (): array => ['unexpected' => true],
            mutating: true,
            effects: new EffectProfile(
                mutation: Mutation::Persistent,
                externality: Externality::None,
                reversibility: Reversibility::Compensatable,
                authority: Authority::WriteAsUser,
                subject: Subject::Executable,
            ),
        );
        $promote = new Operation(
            name: 'sandbox:promote',
            description: 'promotes a trial',
            handler: static fn (): array => ['unexpected' => true],
            mutating: true
        );
        $discard = new Operation(
            name: 'sandbox:discard',
            description: 'discards a trial',
            handler: static fn (): array => ['unexpected' => true],
            mutating: true
        );
        $router = new TrialRouter(
            $root,
            new TrialRunner(bwrap: $this->fakeExecBwrap()),
            dirname(__DIR__) . '/Fixtures/trial-staged-part-runner.php'
        );
        $first = new TrialAwareRegistry($inner, $router, [$implement, $promote, $discard], $sessions, 's-1');
        $arguments = $this->stage($root, $mode);
        $part = $first->call('implement', $arguments);
        self::assertTrue($part->success, (string) $part->error);
        self::assertSame(
            ['sandbox_promote'],
            array_column($first->getToolSummaries(), 'name'),
            "{$mode} has the same standalone transition as append"
        );

        $raw = json_encode($part->data, JSON_THROW_ON_ERROR);
        $sessions->recordToolCall('s-1', 'implement', $arguments, $raw, true, true, strlen($raw), false);
        $reopened = new TrialAwareRegistry($inner, $router, [$implement, $promote, $discard], $sessions, 's-1');
        self::assertSame(
            ['sandbox_promote'],
            array_column($reopened->getToolSummaries(), 'name'),
            'the session receipt restores the transition after a new agent invocation'
        );

        file_put_contents($root . '/unrelated.txt', "dependency metadata changed\n");
        $unrelated = new TrialAwareRegistry($inner, $router, [$implement, $promote, $discard], $sessions, 's-1');
        self::assertSame(
            ['sandbox_promote'],
            array_column($unrelated->getToolSummaries(), 'name'),
            'an unrelated host change does not invalidate a still-promotable proposal'
        );
        unlink($root . '/unrelated.txt');

        $staging = $root . '/src/Plugins/Owned/Services/TodoItemRenderer.php.milpa-part';
        $original = file_get_contents($staging);
        self::assertIsString($original);
        file_put_contents($staging, "<?php // independently changed\n");
        $stale = new TrialAwareRegistry($inner, $router, [$implement, $promote, $discard], $sessions, 's-1');
        self::assertSame(
            ['implement', 'sandbox_promote', 'sandbox_discard', 'source_read'],
            array_column($stale->getToolSummaries(), 'name'),
            'a stale workspace cannot monopolize the offer'
        );
        file_put_contents($staging, $original);

        $workspace = $part->data['to_apply']['arguments']['workspace'];
        $failed = json_encode(['ok' => false, 'promoted' => []], JSON_THROW_ON_ERROR);
        $sessions->recordToolCall('s-1', 'sandbox_promote', ['workspace' => $workspace], $failed, true, true, strlen($failed), false);
        $afterFailure = new TrialAwareRegistry($inner, $router, [$implement, $promote, $discard], $sessions, 's-1');
        self::assertSame(
            ['sandbox_promote'],
            array_column($afterFailure->getToolSummaries(), 'name'),
            'a domain failure does not consume the recorded transition'
        );

        $accepted = json_encode(['ok' => true, 'promoted' => ['src/Plugins/Owned/Services/TodoItemRenderer.php.milpa-part']], JSON_THROW_ON_ERROR);
        $sessions->recordToolCall('s-1', 'sandbox_promote', ['workspace' => $workspace], $accepted, true, true, strlen($accepted), false);
        $afterSuccess = new TrialAwareRegistry($inner, $router, [$implement, $promote, $discard], $sessions, 's-1');
        self::assertSame(
            ['implement', 'sandbox_promote', 'sandbox_discard', 'source_read'],
            array_column($afterSuccess->getToolSummaries(), 'name')
        );
    }

    public function testTheDecoratorForwardsEveryPublicMethodOfTheRegistry(): void
    {
        $propios = [];
        foreach ((new \ReflectionClass(TrialAwareRegistry::class))->getMethods(\ReflectionMethod::IS_PUBLIC) as $m) {
            if ($m->getDeclaringClass()->getName() !== ToolRegistry::class) {
                $propios[] = $m->getName();
            }
        }
        $faltan = [];
        foreach ((new \ReflectionClass(ToolRegistry::class))->getMethods(\ReflectionMethod::IS_PUBLIC) as $m) {
            if (! $m->isStatic() && $m->getName() !== '__construct' && ! \in_array($m->getName(), $propios, true)) {
                $faltan[] = $m->getName();
            }
        }

        self::assertSame([], $faltan, 'a decorator that forgets a method answers from an empty registry');
    }

    public function testEveryForwardingMethodAnswersFromTheWrappedRegistry(): void
    {
        $root = $this->root();
        $llamadas = 0;
        $registro = $this->registry($root, new TrialRunner(bwrap: '/nonexistent/bwrap'), null, $llamadas);

        // register goes through: the tool lands in the inner registry, and every reader sees it
        $registro->register('extra_tool', 'another', ['type' => 'object'], static fn (): array => ['ok' => true]);
        self::assertTrue($registro->has('extra_tool'));
        self::assertNotNull($registro->getDefinition('extra_tool'));
        self::assertCount(2, $registro->getToolDefinitions());
        self::assertCount(2, $registro->getToolSummaries());
        self::assertNotEmpty($registro->getToolsByScopes([]));
        self::assertSame(['config_set'], array_column($registro->getToolsByPrefix('config'), 'name'));
        self::assertCount(2, $registro->getToolsWithinBudget('gpt-4')['tools']);
        self::assertNotEmpty($registro->getTokenUsageReport('gpt-4'));
        self::assertGreaterThan(0, $registro->estimateTokens()['total']);
        self::assertTrue($registro->checkTokenBudget('gpt-4')['fits']);
        self::assertInstanceOf(\Milpa\ToolRuntime\TokenEstimator::class, $registro->getTokenEstimator());
        self::assertFalse($registro->hasRateLimiter());
        self::assertFalse($registro->hasDispatcher());
        self::assertInstanceOf(\Milpa\ToolRuntime\PolicyGate::class, $registro->getPolicyGate());
        self::assertInstanceOf(\Milpa\ToolRuntime\ConfirmationTokenStore::class, $registro->getConfirmationStore());

        $limiter = new class () implements \Milpa\ToolRuntime\RateLimiting\RateLimiterInterface {
            public function consume(string $key, int $cost = 1, int $windowSeconds = 60, int $maxTokens = 100): \Milpa\ToolRuntime\RateLimiting\RateLimitResult
            {
                return \Milpa\ToolRuntime\RateLimiting\RateLimitResult::allowed($maxTokens);
            }

            public function getUsage(string $key): int
            {
                return 0;
            }

            public function reset(string $key): void
            {
            }
        };
        $registro->setRateLimiter($limiter);
        self::assertSame($limiter, $registro->getRateLimiter());
    }

    public function testLookupsAnswerFromTheWrappedRegistry(): void
    {
        $root = $this->root();
        $llamadas = 0;
        $registro = $this->registry($root, new TrialRunner(bwrap: '/nonexistent/bwrap'), null, $llamadas);

        self::assertTrue($registro->has('config_set'));
        self::assertNotNull($registro->getDefinition('config_set'));
        self::assertCount(1, $registro->getToolDefinitions());
    }

    public function testAConfinedCallLeavesTheHostUntouchedAndReachesNoNetwork(): void
    {
        $runner = new TrialRunner();
        if (! $runner->available()) {
            self::markTestSkipped('this host offers no unprivileged user namespace for bwrap');
        }
        $root = $this->root();
        $llamadas = 0;
        $registro = $this->registry($root, $runner, null, $llamadas);

        $result = $registro->call('config_set', ['key' => 'a', 'host' => $root]);

        self::assertTrue($result->success, (string) $result->error);
        self::assertFileDoesNotExist($root . '/host-touched.txt', 'B1: the host tree is untouched');
        self::assertFalse($result->data['output']['net'] ?? true, 'the trial reached no network');
        self::assertSame(0, $llamadas);
    }

    public function testProposalIdentitiesBlockSameBaselineGamingAndRecognizePostPromotionRebuilds(): void
    {
        $runner = new TrialRunner(bwrap: $this->fakeExecBwrap());
        $root = $this->root();
        $events = new InMemoryEventStore();
        $sessions = new SessionStore($events);
        $sessions->start('s-1', 'goal', AutonomyMode::Ask);

        $inner = new ToolRegistry(new NullLogger());
        $inner->register('implement', 'edits a file', ['type' => 'object'], static fn (): array => ['ok' => true]);
        $op = new Operation(
            name: 'implement',
            description: 'edits a file',
            handler: static fn (array $i): array => ['ok' => true],
            mutating: true,
            effects: new EffectProfile(
                mutation: Mutation::Persistent,
                externality: Externality::None,
                reversibility: Reversibility::Compensatable,
                authority: Authority::WriteAsUser,
                subject: Subject::Executable,
            ),
        );
        $router = new TrialRouter($root, $runner, \dirname(__DIR__) . '/Fixtures/trial-stub-runner.php');
        $registry = new TrialAwareRegistry($inner, $router, [$op], $sessions, 's-1');

        $recordToolCall = static function (array $args, \Milpa\ToolRuntime\ToolResult $result) use ($sessions): int {
            $stream = $sessions->stream('s-1');
            $obsSeq = null;
            for ($i = \count($stream) - 1; $i >= 0; --$i) {
                if ($stream[$i]->type === 'session.effect_observed') {
                    $obsSeq = $stream[$i]->seq;
                    break;
                }
            }
            self::assertIsInt($obsSeq);
            $sessions->recordToolCall(
                's-1',
                'implement',
                $args,
                (string) json_encode($result->data, \JSON_THROW_ON_ERROR),
                ok: $result->success,
                mutating: true,
                effectObservationSeq: $obsSeq,
            );
            $after = $sessions->stream('s-1');

            return $after[array_key_last($after)]->seq;
        };

        // Step 1: trial w1 writes touched.txt on host epoch 1.
        $args1 = ['key' => 'a', 'workspace' => 'new'];
        $first = $registry->call('implement', $args1);
        self::assertTrue($first->success, (string) $first->error);
        $ws1 = (string) ($first->meta['trial']['workspace'] ?? '');
        self::assertNotSame('', $ws1);
        $seqAfterFirst = $recordToolCall($args1, $first);

        $firstReceipt = ProgressReceipt::of($sessions->stream('s-1'), 0, $seqAfterFirst);
        self::assertSame(1, $firstReceipt->newArtifacts);
        self::assertSame(ProgressReceipt::ADVANCING, $firstReceipt->progress);

        // Same-baseline anti-gaming control: a second fresh trial materialized from the SAME host state
        // producing the exact same bytes MUST yield the same proposal artifact identity (newArtifacts = 0).
        $probe = new SessionProgressProbe($events, 's-1');
        $args2 = ['key' => 'b', 'workspace' => 'new'];
        $second = $registry->call('implement', $args2);
        self::assertTrue($second->success, (string) $second->error);
        $ws2 = (string) ($second->meta['trial']['workspace'] ?? '');
        self::assertNotSame($ws1, $ws2);
        $seqAfterSecond = $recordToolCall($args2, $second);

        $sameBaselineReceipt = ProgressReceipt::of($sessions->stream('s-1'), $seqAfterFirst, $seqAfterSecond);
        self::assertSame(0, $sameBaselineReceipt->newArtifacts, 'same-baseline duplicate trial must not count as a new artifact');
        self::assertSame(ProgressReceipt::STALLED, $sameBaselineReceipt->progress);

        // Post-promotion rebuild control: host advances (another file B lands on the host), then a fresh trial
        // replays the exact same edit on the updated baseline -> MUST yield a NEW proposal artifact identity (newArtifacts = 1).
        file_put_contents($root . '/src/B.php', "<?php // promoted from sibling trial\n");
        $args3 = ['key' => 'a', 'workspace' => 'new'];
        $third = $registry->call('implement', $args3);
        self::assertTrue($third->success, (string) $third->error);
        $ws3 = (string) ($third->meta['trial']['workspace'] ?? '');
        self::assertNotSame($ws1, $ws3);
        self::assertNotSame($ws2, $ws3);
        $seqAfterThird = $recordToolCall($args3, $third);

        $streamAfterThird = $sessions->stream('s-1');
        $effects = array_values(array_filter($streamAfterThird, static fn ($e): bool => $e->type === 'session.effect_observed'));
        self::assertCount(3, $effects);
        self::assertSame(
            $effects[0]->payload['observation']['artifacts'],
            $effects[1]->payload['observation']['artifacts'],
            'same baseline produces identical proposal artifact identity',
        );
        self::assertNotSame(
            $effects[0]->payload['observation']['artifacts'],
            $effects[2]->payload['observation']['artifacts'],
            'updated host baseline produces distinct proposal artifact identity',
        );

        $postPromotionReceipt = ProgressReceipt::of($streamAfterThird, $seqAfterSecond, $seqAfterThird);
        self::assertSame(1, $postPromotionReceipt->newArtifacts, 'post-promotion rebuild on updated host baseline must produce a new proposal artifact identity');
        self::assertSame(ProgressReceipt::ADVANCING, $postPromotionReceipt->progress);

        $probeResult = $probe->afterStep(2);
        self::assertNotNull($probeResult);
        self::assertFalse($probeResult['stalled']);
        self::assertSame('recovered', $probeResult['recovery'] ?? null);
    }

    private function fakeExecBwrap(): string
    {
        $path = sys_get_temp_dir() . '/fake-exec-bwrap-' . bin2hex(random_bytes(4));
        // Skip every bwrap flag up to `--`, then exec the command that follows.
        file_put_contents($path, "#!/bin/sh\nwhile [ \"$1\" != \"--\" ] && [ $# -gt 0 ]; do shift; done\nshift\nexec \"$@\"\n");
        chmod($path, 0o755);
        $this->stubs[] = $path;

        return $path;
    }

    private function registry(string $root, TrialRunner $runner, ?SessionStore $almacen, int &$llamadas): TrialAwareRegistry
    {
        $interno = new ToolRegistry(new NullLogger());
        $interno->register(
            'config_set',
            'sets a key',
            ['type' => 'object'],
            static function (array $args) use (&$llamadas, $root): array {
                ++$llamadas;
                file_put_contents($root . '/host-touched.txt', "x\n");

                return ['written' => $args];
            },
        );
        $op = new Operation(
            name: 'config:set',
            description: 'sets a key',
            handler: static fn (array $i): array => ['ok' => true],
            mutating: true,
            effects: new EffectProfile(
                mutation: Mutation::Persistent,
                externality: Externality::None,
                reversibility: Reversibility::Compensatable,
                authority: Authority::WriteAsUser,
                subject: Subject::Configuration,
            ),
        );
        $router = new TrialRouter($root, $runner, \dirname(__DIR__) . '/Fixtures/trial-stub-runner.php');

        return new TrialAwareRegistry($interno, $router, [$op], $almacen, $almacen === null ? null : 's-1');
    }

    /** @return array<string, mixed> */
    private function stage(string $root, string $mode): array
    {
        $file = $root . '/src/Plugins/Owned/Services/TodoItemRenderer.php';
        mkdir(dirname($file), 0o700, true);
        $bytes = "<?php // staged only\n";
        file_put_contents($file, $bytes);
        if ($mode !== 'start') {
            file_put_contents($file . '.milpa-part', '<?php // ');
        }
        return ['plugin' => 'Owned', 'class' => 'TodoItemRenderer', 'mode' => $mode] + match ($mode) {
            'reset' => [],
            'append' => ['content' => "staged only\n"],
            'amend' => ['expected_sha256' => hash('sha256', '<?php // '),
                'edits' => [['find' => '<?php // ', 'replace' => $bytes]]],
            default => ['content' => $bytes],
        };
    }

    private function root(): string
    {
        $root = sys_get_temp_dir() . '/milpa-trial-' . bin2hex(random_bytes(4));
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
            $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
        }
        rmdir($path);
    }
}
