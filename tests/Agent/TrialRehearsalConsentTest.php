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
use Milpa\Agent\SessionStore;
use Milpa\AppRuntime\Agent\AdmissionAwareRegistry;
use Milpa\AppRuntime\Agent\ConfinedWork;
use Milpa\AppRuntime\Agent\ConsentBridge;
use Milpa\AppRuntime\Agent\ForwardingToolRegistry;
use Milpa\AppRuntime\Agent\HouseWork;
use Milpa\AppRuntime\Agent\SessionToolGate;
use Milpa\AppRuntime\Agent\TrialAwareRegistry;
use Milpa\AppRuntime\Agent\TrialRehearsalConsent;
use Milpa\AppRuntime\Agent\TrialRouter;
use Milpa\AppRuntime\Agent\TrialRunner;
use Milpa\AppRuntime\Agent\TrialWorkspace;
use Milpa\AppRuntime\Agent\WhatAPromotionLands;
use Milpa\AppRuntime\Operations\TrialOperations;
use Milpa\AppRuntime\Tests\Fixtures\Plugins\Probe\ProbeWorkPlugin;
use Milpa\AppRuntime\Tests\Fixtures\TinyHouse;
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
use Milpa\Eventing\EventDispatcher;
use Milpa\EventStore\InMemoryEventStore;
use Milpa\Plugin\Operations\PluginOperations;
use Milpa\Plugin\Registry\FilePluginRegistry;
use Milpa\ToolRuntime\Contracts\CallPolicy;
use Milpa\ToolRuntime\Contracts\ResultBudget;
use Milpa\ToolRuntime\Contracts\ToolContext;
use Milpa\ToolRuntime\Events\ToolRuntimeEvents;
use Milpa\ToolRuntime\Identity\VerifiedSigner;
use Milpa\ToolRuntime\Policy\AuthorizationResult;
use Milpa\ToolRuntime\RateLimiting\RateLimiterInterface;
use Milpa\ToolRuntime\RateLimiting\RateLimitResult;
use Milpa\ToolRuntime\ToolDefinition;
use Milpa\ToolRuntime\ToolRegistry;
use Milpa\ToolRuntime\ToolResult;
use Milpa\ValueObjects\Tooling\ToolOptions;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/** The rehearsal stops at the copy. Only a person can approve its promotion. */
final class TrialRehearsalConsentTest extends TestCase
{
    private const RUNNER = __DIR__ . '/../../resources/trial-run.php';
    private const PLUGINS = "<?php\nreturn [\n    \\Milpa\\Plugin\\Operations\\PluginManagementPlugin::class,\n];\n";

    private string $root;
    private TrialRunner $runner;
    private TrialRouter $router;
    private SessionStore $sessions;
    private ToolRegistry $inner;
    private EventDispatcher $events;
    private ToolContext $caller;

    /** @var list<Operation> */
    private array $operations;

    protected function setUp(): void
    {
        $this->root = TinyHouse::create();
        file_put_contents($this->root . '/config/plugins.php', self::PLUGINS);
        $this->runner = new TrialRunner();
        if (!$this->runner->available()) {
            self::markTestSkipped('These tests require a working Bubblewrap user namespace.');
        }
        $this->router = new TrialRouter($this->root, $this->runner, self::RUNNER);
        $this->sessions = new SessionStore(new InMemoryEventStore());
        $this->sessions->start('s1', 'Register Rentals', AutonomyMode::Auto);
        $this->events = new EventDispatcher(new NullLogger());
        $this->inner = new ToolRegistry(new NullLogger(), $this->events);
        $container = new DIContainer();
        $plugins = new FilePluginRegistry($this->root . '/storage/plugins.json');
        $this->operations = [
            ...(new PluginOperations($plugins, root: $this->root))->operations(),
            ...(new TrialOperations($container, $this->sessions, $this->root))->operations(),
        ];
        (new McpProjector())->projectAll($this->operations, $this->inner, $container);
        $this->caller = new ToolContext('resident', 'cli', ['plugins:write']);
    }

    protected function tearDown(): void
    {
        TinyHouse::remove($this->root);
    }

    public function testAutoRegistersOnlyInTheOpenCopyAndStillAsksForTheExactPromotion(): void
    {
        $workspace = $this->rentals();
        $session = $this->sessions->load('s1');
        self::assertNotNull($session);
        $gate = new SessionToolGate($this->sessions, $session, $this->operations, petition: 'Register Rentals', trialRouter: $this->router);
        $bridge = new ConsentBridge($this->registry(), gate: $gate);
        $bridge->setContext($this->caller);

        $result = $bridge->callTool('plugins_register', ['name' => 'Rentals', 'workspace' => $workspace->id]);

        self::assertTrue($result['ran_in_trial']);
        self::assertFalse($result['applied']);
        self::assertSame($workspace->id, $result['workspace']);
        self::assertSame('Rentals', $result['output']['plugin']);
        self::assertStringContainsString('Rentals::class', (string) file_get_contents($workspace->copy . '/config/plugins.php'));
        self::assertSame([], $bridge->consentChain());
        self::assertNull($this->sessions->load('s1')?->question);
        self::assertNotNull($gate->refuse('sandbox_promote', ['workspace' => $workspace->id]));
        $question = $this->sessions->load('s1')?->question;
        self::assertSame('perm:sandbox:promote', $question?->id);
        $why = json_decode((string) $question?->why, true, 512, \JSON_THROW_ON_ERROR);
        self::assertSame(WhatAPromotionLands::digest($workspace), $why['digest']);
        self::assertNull($gate->approvedPromotion($workspace->id));
        self::assertStringEqualsFile($this->root . '/config/plugins.php', self::PLUGINS);
    }

    public function testMissingScopesAndInvalidArgumentsAreRejectedBeforeCreatingACopy(): void
    {
        $this->inner->register('screen_declare', 'Declare a screen', [
            'type' => 'object',
            'properties' => ['name' => ['type' => 'string']],
            'required' => ['name'],
            'additionalProperties' => false,
        ], static fn (): array => [], new ToolOptions(scopes: ['plugins.config:write'], mutating: true, requiresConfirmation: true));
        $this->operations[] = $this->mutation('screen:declare', Subject::Executable);
        $registry = $this->registry();
        $args = ['name' => 'Rentals', 'workspace' => 'new'];
        $other = new ToolContext('resident', 'cli', ['plugins.config:write']);

        $denied = $registry->call('plugins_register', $args, $other);
        self::assertSame(ToolResult::FORBIDDEN, $denied->meta['code']);
        self::assertStringContainsString('Missing required scope', (string) $denied->error);
        $denied = $registry->call('screen_declare', $args, $this->caller);
        self::assertSame(ToolResult::FORBIDDEN, $denied->meta['code']);
        self::assertStringContainsString('plugins.config:write', (string) $denied->error);
        $invalid = $registry->call('plugins_register', ['name' => 23], $this->caller);
        self::assertSame(ToolResult::VALIDATION_ERROR, $invalid->meta['code']);
        $closed = $registry->call('screen_declare', $args + ['surprise' => 1], $other);
        self::assertSame(ToolResult::VALIDATION_ERROR, $closed->meta['code']);
        self::assertStringContainsString('surprise', (string) $closed->error);
        self::assertDirectoryDoesNotExist($this->root . '/var/trials');
    }

    public function testRateLimitCanStopTheSecondPassBeforeAnyHookOrCopy(): void
    {
        $limiter = $this->createMock(RateLimiterInterface::class);
        $limiter->expects(self::exactly(2))->method('consume')->with('cli:resident:plugins_register', 5)
            ->willReturn(RateLimitResult::allowed(), RateLimitResult::denied('slow down'));
        $this->inner->setRateLimiter($limiter);
        $this->events->subscribe(ToolRuntimeEvents::TOOL_EXECUTING, static function (): void {
            self::fail('A rate-limited call reached the hook.');
        });

        $result = $this->registry()->call('plugins_register', ['name' => 'Rentals'], $this->caller);

        self::assertSame(ToolResult::RATE_LIMITED, $result->meta['code']);
        self::assertSame('slow down', $result->error);
        self::assertDirectoryDoesNotExist($this->root . '/var/trials');
    }

    public function testASuppliedTokenCannotSubstituteAnotherCallsArguments(): void
    {
        $store = $this->inner->getConfirmationStore();
        $old = $store->create('plugins_register', ['name' => 'Other'], 'Another call');

        $result = $this->registry()->call('plugins_register', [
            'name' => 'Rentals',
            'confirm_token' => $old->token,
        ], $this->caller);

        self::assertFalse($result->success);
        self::assertTrue($store->isValid($old->token, 'plugins_register'));
        self::assertDirectoryDoesNotExist($this->root . '/var/trials');
    }

    public function testWorkInTheHouseAndDirectCallsStillNeedConsent(): void
    {
        require_once \dirname(__DIR__) . '/Fixtures/ProbeWorkPlugin.php';
        $operation = $this->mutation('probe:mark', Subject::Data);
        $this->operations[] = $operation;
        $this->inner->register('probe_mark', 'Mark', [], static fn (): array => [], new ToolOptions(mutating: true, requiresConfirmation: true));
        $registry = $this->registry();
        $registry->runsWorkInTheHouse(
            new HouseWork($this->root, [new ProbeWorkPlugin($operation)], null, $this->runner),
            new ConfinedWork($this->root, $this->runner, self::RUNNER),
        );
        self::assertTrue($this->router->workFor($operation)?->confined);
        $work = $registry->call('probe_mark', [], $this->caller);
        self::assertSame(ToolResult::FORBIDDEN, $work->meta['code']);
        self::assertStringContainsString('needs explicit consent', (string) $work->error);
        self::assertFileDoesNotExist($this->root . '/marks.txt');

        $unavailable = new TrialRouter($this->root, new TrialRunner(bwrap: '/missing/bwrap'), self::RUNNER);
        $direct = $this->registry($unavailable)->call('plugins_register', ['name' => 'Rentals'], $this->caller);
        self::assertSame(ToolResult::FORBIDDEN, $direct->meta['code']);
        self::assertStringContainsString('needs explicit consent', (string) $direct->error);
        self::assertDirectoryDoesNotExist($this->root . '/var/trials');
    }

    public function testOnlyTheTwoAuthorizationPassesBorrowThisCallAndTheHookCanVetoIt(): void
    {
        $args = ['name' => 'Rentals', 'workspace' => 'new'];
        $caller = new ToolContext('resident', 'cli', ['plugins:write'], 'req-1', '127.0.0.1', 'client', ['marker' => true], resultBudget: ResultBudget::json(500));
        $policy = $this->createMock(CallPolicy::class);
        $policy->expects(self::exactly(2))->method('authorize')->willReturnCallback(static function (ToolContext $ctx) use ($args, $caller): AuthorizationResult {
            self::assertSame($caller->principal, $ctx->principal);
            self::assertSame($caller->scopes, $ctx->scopes);
            self::assertSame($caller->request_id, $ctx->request_id);
            self::assertSame($caller->ip, $ctx->ip);
            self::assertSame($caller->userAgent, $ctx->userAgent);
            self::assertSame($caller->resultBudget, $ctx->resultBudget);
            self::assertTrue($ctx->extra['marker']);
            self::assertArrayNotHasKey('signer.fingerprint', $ctx->extra);
            $grant = $ctx->extra['consent.grant'];
            self::assertInstanceOf(ConsentGrant::class, $grant);
            self::assertSame('trial.rehearsal', $grant->provenance);
            self::assertSame('resident', $grant->principal);
            self::assertSame('s1', $grant->session);
            self::assertSame($args, $grant->arguments);
            self::assertSame($args, $ctx->extra['consent.arguments']);
            self::assertNull($grant->admission);
            self::assertFalse($grant->covers('sandbox_promote', $args, 's1'));
            self::assertFalse($grant->covers('plugins_register', $args, 's2'));
            self::assertFalse($grant->covers('plugins_register', ['workspace' => 'other'] + $args, 's1'));

            return AuthorizationResult::allowed();
        });
        $this->inner->getPolicyGate()->setCallPolicy($policy);
        $seen = [];
        $this->events->subscribe(ToolRuntimeEvents::TOOL_EXECUTING, static function (string $event, array $payload) use (&$seen): void {
            $seen[] = $payload['event']->ctx;
            $payload['slot']->stop();
        });

        $result = $this->registry()->call('plugins_register', $args, $caller);

        self::assertFalse($result->success);
        self::assertStringContainsString('vetoed', (string) $result->error);
        self::assertCount(1, $seen);
        self::assertNull($seen[0]->extra['consent.grant'] ?? null);
        self::assertSame(['marker' => true], $caller->extra);
        self::assertDirectoryDoesNotExist($this->root . '/var/trials');
    }

    public function testTheExecutorKeepsTheResolvedBudgetAndOnlyTheCallersOriginalConsent(): void
    {
        $registry = new class ($this->inner) extends ForwardingToolRegistry {
            public function executeWith(string $name, array $args, ?ToolContext $ctx, \Closure $executor): ToolResult
            {
                return parent::executeWith($name, $args, $ctx?->withResultBudget(ResultBudget::json(1200)), $executor);
            }
        };
        $tool = $registry->getDefinition('plugins_register');
        self::assertNotNull($tool);
        $earlier = ['name' => 'Other'];
        $human = new ConsentGrant(new OperationId('plugins.register'), 'resident', 's1', new \DateTimeImmutable(), 'session.question_answered', $earlier);
        $caller = new ToolContext('resident', 'tui', ['plugins:write'], extra: [
            'marker' => true, 'consent.grant' => $human, 'consent.arguments' => $earlier,
        ]);
        $input = ['name' => 'Rentals'];
        $result = (new TrialRehearsalConsent($registry, 's1'))->dispatch(
            $tool,
            $input + ['workspace' => 'new'],
            $input,
            $caller,
            static function (ToolDefinition $definition, array $validated, ToolContext $resolved) use ($caller, $input): ToolResult {
                self::assertSame($caller->extra, $resolved->extra);
                self::assertSame(1200, $resolved->resultBudget?->maxCharacters);
                self::assertSame($input, $validated);

                return ToolResult::success($definition->name);
            },
        );

        self::assertSame('plugins_register', $result->data);
        self::assertSame($human, $caller->extra['consent.grant']);
        self::assertNull($caller->resultBudget);
    }

    public function testLosingTheOpenCopyDuringInterceptionNeverFallsBackToTheHost(): void
    {
        $workspace = $this->rentals();
        $calls = 0;
        $this->events->subscribe(ToolRuntimeEvents::TOOL_EXECUTING, static function () use ($workspace, &$calls): void {
            if (++$calls === 1) {
                $workspace->discard();
            }
        });
        $signed = ToolContext::authorizedBy(new VerifiedSigner('test-signer'), ['plugins:write']);

        $result = $this->registry()->call('plugins_register', ['name' => 'Rentals', 'workspace' => $workspace->id], $signed);

        self::assertFalse($result->success);
        self::assertStringContainsString('confined trial', (string) $result->error);
        self::assertSame(1, $calls);
        self::assertStringEqualsFile($this->root . '/config/plugins.php', self::PLUGINS);
    }

    public function testAHumanGrantStillUsesTheConsentBridgeAndKeepsItsProvenance(): void
    {
        $workspace = $this->rentals();
        $args = ['name' => 'Rentals', 'workspace' => $workspace->id];
        $human = new ConsentGrant(new OperationId('plugins.register'), 'resident', 's1', new \DateTimeImmutable(), 'session.question_answered', $args);
        $bridge = new ConsentBridge($this->registry(), [$human]);
        $bridge->setContext($this->caller);

        $result = $bridge->callTool('plugins_register', $args);

        self::assertTrue($result['ran_in_trial']);
        self::assertSame(['session.question_answered'], array_column($bridge->consentChain(), 'provenance'));
        self::assertSame([$args], array_column($bridge->consentChain(), 'arguments'));
    }

    public function testDryRunAndChannelsWithTheirOwnConfirmationStayNonExecuting(): void
    {
        $args = ['name' => 'Rentals'];
        $registry = $this->registry();
        $plan = $registry->call('plugins_register', $args, $this->caller->asPlan());
        self::assertTrue($plan->success);
        self::assertSame('plugins_register', $plan->data['plan']['tool']);
        self::assertTrue($plan->data['plan']['requires_confirmation']);

        $web = $registry->call('plugins_register', $args, ToolContext::web('resident', ['plugins:write']));
        self::assertTrue($web->data['requires_confirmation']);
        self::assertDirectoryDoesNotExist($this->root . '/var/trials');
    }

    private function registry(?TrialRouter $router = null): TrialAwareRegistry
    {
        return new TrialAwareRegistry(new AdmissionAwareRegistry($this->inner), $router ?? $this->router, $this->operations, $this->sessions, 's1');
    }

    private function rentals(): TrialWorkspace
    {
        $workspace = TrialWorkspace::materialize($this->root, 'we81efd95e6073654', self::RUNNER);
        TinyHouse::plugin($workspace->copy, 'Rentals');

        return $workspace;
    }

    private function mutation(string $name, Subject $subject): Operation
    {
        return new Operation($name, 'Test mutation', static fn (): array => [], mutating: true, effects: new EffectProfile(
            Mutation::Persistent,
            Externality::None,
            Reversibility::ManualRecovery,
            Authority::WriteAsUser,
            subject: $subject,
        ));
    }
}
