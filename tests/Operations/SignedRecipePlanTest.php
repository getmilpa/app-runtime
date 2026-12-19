<?php

/**
 * This file is part of the Milpa framework.
 *
 * (c) Rodrigo Vicente - TeamX Agency — https://teamx.agency <hola@teamx.agency>
 *
 * @license Apache-2.0
 *
 * @link    https://github.com/getmilpa/app-runtime
 */

declare(strict_types=1);

namespace Milpa\AppRuntime\Tests\Operations;

use Milpa\Agent\AutonomyMode;
use Milpa\Agent\SessionStore;
use Milpa\AppRuntime\Agent\GovernedSequenceRunner;
use Milpa\AppRuntime\Agent\SequenceStep;
use Milpa\AppRuntime\Agent\StepStatus;
use Milpa\AppRuntime\Console\Application;
use Milpa\AppRuntime\Operations\CapabilityOperations;
use Milpa\AppRuntime\Operations\RecipeOperations;
use Milpa\AppRuntime\Sequence\GovernedDoor;
use Milpa\AppRuntime\Support\AppKernel;
use Milpa\AppRuntime\Support\Foundation;
use Milpa\AppRuntime\Tests\Fixtures\LabSigner;
use Milpa\AppRuntime\Tests\Fixtures\TinyHouse;
use Milpa\Command\CommandProvider;
use Milpa\Command\Effect\Authority;
use Milpa\Command\Effect\EffectProfile;
use Milpa\Command\Effect\Externality;
use Milpa\Command\Effect\Mutation;
use Milpa\Command\Effect\Reversibility;
use Milpa\Command\Effect\Subject;
use Milpa\Command\InvocationContext;
use Milpa\Command\Operation;
use Milpa\Console\McpProjector;
use Milpa\Console\OperationRunner;
use Milpa\EventStore\InMemoryEventStore;
use Milpa\Interfaces\Di\DIContainerInterface;
use Milpa\Plugin\Contracts\AppRoot;
use Milpa\Runtime\Kernel;
use Milpa\ToolRuntime\Contracts\ToolContext;
use Milpa\ToolRuntime\Identity\GrantedAuthorization;
use Milpa\ToolRuntime\Identity\OperationAuthorization;
use Milpa\ToolRuntime\ToolRegistry;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * A copied recipe digest grants nothing. Exercise the actual terminal, projector, replay
 * ledger and consent bridge, including an agent inheriting the terminal's wildcard.
 *
 * @subject-in milpa/app-runtime
 */
final class SignedRecipePlanTest extends TestCase
{
    private string $root;
    private Kernel $kernel;
    private Operation $apply;
    private string|false $token;

    protected function setUp(): void
    {
        $this->token = getenv('MILPA_TOKEN');
        putenv('MILPA_TOKEN');
        $this->root = TinyHouse::create();
        mkdir($this->root . '/recipes');
        mkdir($this->root . '/vendor/composer');
        $this->write(['work' => [['op' => 'make:entity', 'args' => ['name' => 'Item']]]]);
        file_put_contents($this->root . '/config/operations.php', '<?php return ' . var_export([
            RecipeOperations::class, CapabilityOperations::class, TestRecipeSteps::class,
        ], true) . ';');
        $this->kernel = AppKernel::boot($this->root);
        $this->apply = (new RecipeOperations($this->kernel->container()))->operations()[0];
    }

    protected function tearDown(): void
    {
        putenv($this->token === false ? 'MILPA_TOKEN' : 'MILPA_TOKEN=' . $this->token);
        TinyHouse::remove($this->root);
    }

    /** @param array<string, mixed> $recipe */
    private function write(array $recipe): void
    {
        file_put_contents($this->root . '/recipes/demo.json', json_encode($recipe, \JSON_THROW_ON_ERROR));
    }

    /** @return array<string, string> */
    private function snapshot(): array
    {
        $files = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS)) as $file) {
            $files[$file->getPathname()] = hash_file('sha256', $file->getPathname());
        }
        ksort($files);

        return $files;
    }

    /** @return array<string, mixed> */
    private function terminal(bool $ok, string ...$arguments): array
    {
        $key = new LabSigner();
        $app = new Application($this->root, $key, $key);
        ob_start();
        try {
            $exit = $app->run(['coa', ...$arguments, '--json']);
            $raw = (string) ob_get_contents();
        } finally {
            ob_end_clean();
        }
        self::assertSame($ok, $exit === 0, $raw);
        $reply = json_decode($raw, true, flags: \JSON_THROW_ON_ERROR);
        self::assertSame($ok, $reply['ok']);

        return $reply['result'] ?? $reply;
    }

    /** @return array<string, mixed> */
    private function plan(): array
    {
        return $this->terminal(true, 'recipe:plan', '--recipe=demo');
    }

    /** @return array<string, mixed> */
    private function signed(string $digest, bool $ok = true): array
    {
        return $this->terminal($ok, 'recipe:apply', '--recipe=demo', '--plan=' . $digest, '--sign');
    }

    public function testAnExactSignedPlanNormalizesMakeAndPreservesOnlyRedactedGuidance(): void
    {
        file_put_contents($this->root . '/.env', "LAB_SECRET=redaction-fixture\n");
        $before = $this->snapshot();
        $plan = $this->plan();
        self::assertSame([], $plan['needs']);
        self::assertMatchesRegularExpression('/^sha256:[a-f0-9]{64}$/D', $plan['plan_digest']);
        self::assertSame($plan, $this->plan());
        self::assertSame('php bin/coa recipe:apply --recipe=demo --plan=' . $plan['plan_digest'] . ' --sign', $plan['next']);
        self::assertSame($plan['next'], $this->terminal(true, 'recipe:list')['recipes'][0]['applyCommand']);
        self::assertSame($before, $this->snapshot());
        $done = $this->signed($plan['plan_digest']);
        self::assertSame('entity:Item', file_get_contents($this->root . '/step'));
        self::assertTrue($done['applied']);
        self::assertFalse($done['paused']);
        self::assertSame($plan['plan_digest'], $done['plan_digest']);
        self::assertSame(0, $done['composer_runs']);
        self::assertSame([], $done['capabilities_enabled']);
        self::assertSame(1, $done['steps_total']);
        self::assertSame(1, $done['executed_count']);
        self::assertSame([['operation' => 'make', 'ok' => true]], $done['steps']);
        self::assertSame([['operation' => 'make', 'guidance' => 'Next [secret]']], $done['remaining']);
        self::assertStringNotContainsString('redaction-fixture', json_encode($done, \JSON_THROW_ON_ERROR));
    }

    public function testThePresenceOfAPlanAlwaysDisablesReceiptContinuationAndUnsignedUse(): void
    {
        $input = ['recipe' => 'demo', 'session' => 'held'];
        self::assertSame('held', $this->apply->sequenceFor($input));
        self::assertSame('recipe:demo', $this->apply->sequenceFor(['recipe' => 'demo']));
        self::assertSame('^sha256:[0-9a-f]{64}$', $this->apply->inputSchema['properties']['plan']['pattern']);
        $digest = $this->plan()['plan_digest'];
        $before = $this->snapshot();
        foreach ([null, '', $digest] as $value) {
            self::assertNull($this->apply->sequenceFor($input + ['plan' => $value]));
        }
        $this->terminal(false, 'recipe:apply', '--recipe=demo', '--plan=' . $digest);
        $this->signed('sha256:' . str_repeat('f', 64), false);
        self::assertSame($before, $this->snapshot(), 'including the replay ledger');
    }

    public function testAChangedRecipeFoundationOrLiveDeclarationInvalidatesTheSignedInputBeforeAnyWrite(): void
    {
        $this->write([
            'foundation' => ['domain' => 'Catalog', 'objective' => 'Track catalog items'],
            'requires' => ['capabilities' => ['milpa/devtools', 'milpa/agent', 'milpa/devtools']],
            'work' => [['op' => 'make:entity']],
        ]);
        $plan = $this->plan();
        self::assertSame(['milpa/devtools', 'milpa/agent'], $plan['needs']);
        self::assertFalse($plan['ready']);
        $path = $this->root . '/vendor/composer/installed.json';
        $installed = ['packages' => [['name' => 'milpa/devtools', 'extra' => ['milpa' => ['capability' => [
            'id' => 'devtools', 'operations' => ['Lab\\Items'],
        ]]]]]];
        foreach ([
            fn () => file_put_contents($this->root . '/recipes/demo.json', "\n", \FILE_APPEND),
            fn () => file_put_contents($path, json_encode($installed, \JSON_THROW_ON_ERROR)),
            fn () => file_put_contents($path, json_encode(['packages' => [$installed['packages'][0] + ['version' => '0.9.0']]], \JSON_THROW_ON_ERROR)),
            fn () => file_put_contents($path, json_encode($installed + ['dev' => false], \JSON_THROW_ON_ERROR)),
            fn () => file_put_contents($this->root . '/config/operations.php', '<?php return [\\' . RecipeOperations::class . '::class, \\Lab\\Items::class];'),
            fn () => Foundation::found(['domain' => 'Catalog', 'objective' => 'Track catalog items'], $this->root),
        ] as $change) {
            $change();
            $before = $this->snapshot();
            $refused = $this->signed($plan['plan_digest'], false);
            self::assertSame('plan_mismatch', $refused['error']);
            $plan = $this->plan();
            self::assertSame($plan['plan_digest'], $refused['plan_digest']);
            self::assertSame($before, $this->snapshot());
        }
        self::assertTrue($plan['already_founded']);
        self::assertSame(['milpa/agent'], $plan['missing']);
    }

    public function testAnIncompatibleFoundationReturnsTheLiveDigestAndCannotBeSignedAway(): void
    {
        $this->write(['foundation' => ['domain' => 'Catalog', 'objective' => 'Track catalog items']]);
        $old = $this->plan()['plan_digest'];
        Foundation::found(['domain' => 'Contacts', 'objective' => 'Track contacts'], $this->root);
        $before = $this->snapshot();
        $current = $this->terminal(false, 'recipe:plan', '--recipe=demo');
        self::assertSame('foundation_incompatible', $current['error']);
        self::assertFalse($current['ready']);
        self::assertNotSame($old, $current['plan_digest']);
        $mismatch = $this->signed($old, false);
        self::assertSame('plan_mismatch', $mismatch['error']);
        self::assertSame($current['plan_digest'], $mismatch['plan_digest']);
        self::assertSame($current, $this->signed($current['plan_digest'], false));
        self::assertSame($before, $this->snapshot());
    }

    public function testInvalidStepsAreReportedByDiscoveryWithoutBreakingTheListOrSpendingTheNonce(): void
    {
        $digest = $this->plan()['plan_digest'];
        foreach ([
            ['requires' => ['capabilities' => [['id' => 'sql']]]],
            ['requires' => ['capabilities' => 'milpa/sql']],
            ['foundation' => ['objective' => 'Missing domain']],
            ['work' => [null]],
            ['work' => [['op' => 'make', 'args' => 'invalid']]],
            ['work' => [['not_op' => 'make']]],
        ] as $invalid) {
            $this->write($invalid);
            $before = $this->snapshot();
            self::assertFalse($this->terminal(true, 'recipe:list')['recipes'][0]['valid']);
            $this->terminal(false, 'recipe:plan', '--recipe=demo');
            $this->signed($digest, false);
            self::assertSame($before, $this->snapshot());
        }
    }

    public function testWorkCannotReenterTheOrchestratorOrHideAnExtraInstallation(): void
    {
        foreach (['recipe:apply', 'capabilities:enable', 'foundation:found'] as $operation) {
            $this->write([
                'foundation' => ['domain' => 'Catalog', 'objective' => 'Track catalog items'],
                'work' => [['op' => $operation]],
            ]);
            $before = $this->snapshot();
            $plan = $this->terminal(false, 'recipe:plan', '--recipe=demo');
            self::assertSame('reserved_recipe_step', $plan['error']);
            self::assertSame($plan, $this->signed($plan['plan_digest'], false));
            self::assertSame($before, $this->snapshot());
        }
    }

    public function testAnExceptionFromWorkCannotPublishItsRawMessage(): void
    {
        $this->write(['work' => [['op' => 'make:entity', 'args' => ['name' => 'Throw']]]]);
        $result = $this->signed($this->plan()['plan_digest'], false);
        self::assertSame('recipe_execution_failed', $result['error']);
        self::assertStringNotContainsString('private fixture', json_encode($result, \JSON_THROW_ON_ERROR));
    }

    public function testAProjectedOrAutonomousCallerCannotSpendAnOuterSignatureOrAPlanString(): void
    {
        $input = ['recipe' => 'demo', 'plan' => $this->plan()['plan_digest']];
        $caller = ToolContext::cli();
        $container = $this->kernel->container();
        $registry = new ToolRegistry(new NullLogger());
        (new McpProjector())->projectAll([$this->apply], $registry, $container);
        $before = $this->snapshot();
        $outer = $this->grant('agent:ask', $input);
        $runner = new OperationRunner($container);
        $result = $runner->run($this->apply, $input, 'cli', $outer, $caller);
        self::assertSame('signed_plan_required', $result['error']);
        $other = $this->grant('recipe:apply', $input + ['session' => 'another']);
        self::assertSame('signed_plan_required', $runner->run($this->apply, $input, 'cli', $other, $caller)['error']);
        $exact = $this->grant('recipe:apply', $input);
        foreach ([null, $outer, $other, InvocationContext::cli()] as $context) {
            self::assertSame('signed_plan_required', $runner->run($this->apply, $input, 'mcp', $context, $caller)['error']);
        }
        self::assertSame('signed_plan_required', ($this->apply->handler)($input, $exact)['error']);
        $mcp = new ToolContext('client', 'mcp', ['*']);
        self::assertSame('signed_plan_required', $runner->run($this->apply, $input, 'mcp', $exact, $mcp)['error']);
        $projected = $registry->call('recipe_apply', $input, $caller);
        self::assertFalse($projected->success);
        self::assertSame('FORBIDDEN', $projected->meta['code']);
        self::assertStringContainsString('explicit consent', (string) $projected->error);

        foreach ([AutonomyMode::Ask, AutonomyMode::Auto] as $mode) {
            $store = new SessionStore(new InMemoryEventStore());
            $store->start('s', 'apply recipe demo', $mode);
            $door = GovernedDoor::open($this->kernel, $this->root, $store, $store->load('s'), 'apply recipe demo', $outer, $caller);
            $outcome = (new GovernedSequenceRunner())->run([new SequenceStep('recipe:apply', $input)], $door)->outcomes[0];
            if ($mode === AutonomyMode::Ask) {
                self::assertSame(StepStatus::Paused, $outcome->status);
            } else {
                self::assertTrue($outcome->status !== StepStatus::Executed || ($outcome->result['ok'] ?? null) === false);
            }
        }
        self::assertSame($before, $this->snapshot());
    }

    public function testAPlanThatNeedsOnlyDeclarationsReloadsTheCatalogueBeforeTheFirstMake(): void
    {
        $this->write([
            'requires' => ['capabilities' => ['milpa/devtools']],
            'work' => [['op' => 'make:entity', 'args' => ['name' => 'Reloaded']]],
        ]);
        file_put_contents($this->root . '/config/operations.php', '<?php return [\\' . RecipeOperations::class . '::class, \\' . CapabilityOperations::class . '::class];');
        file_put_contents($this->root . '/vendor/composer/installed.json', json_encode(['packages' => [[
            'name' => 'milpa/devtools', 'extra' => ['milpa' => ['capability' => ['id' => 'devtools', 'operations' => [TestRecipeSteps::class]]]],
        ]]], \JSON_THROW_ON_ERROR));
        $plan = $this->plan();
        self::assertSame('installed, not declared', $plan['capabilities'][0]['state']);
        $done = $this->signed($plan['plan_digest']);
        self::assertSame(0, $done['composer_runs']);
        self::assertSame(['milpa/devtools'], $done['capabilities_enabled']);
        self::assertSame(2, $done['executed_count']);
        self::assertSame('entity:Reloaded', file_get_contents($this->root . '/step'));
        self::assertTrue($this->plan()['ready']);
    }

    public function testARefusalStopsTheSuffixAndKeepsAllEarlierGuidance(): void
    {
        $this->write(['work' => [
            ['op' => 'make:entity', 'args' => ['name' => 'First']],
            ['op' => 'make:entity', 'args' => ['name' => 'Stop']],
            ['op' => 'make:entity', 'args' => ['name' => 'Never']],
        ]]);
        $failed = $this->signed($this->plan()['plan_digest'], false);
        self::assertFalse($failed['applied']);
        self::assertSame(1, $failed['executed_count']);
        self::assertSame(3, $failed['steps_total']);
        self::assertSame([true, false], array_column($failed['steps'], 'ok'));
        self::assertSame(['Next redaction-fixture', 'Review'], array_column($failed['remaining'], 'guidance'));
        self::assertSame('entity:First', file_get_contents($this->root . '/step'));
    }

    public function testAFiniteSignerCannotLendAMissingScopeToAWorkStep(): void
    {
        $input = ['recipe' => 'demo', 'plan' => $this->plan()['plan_digest']];
        $signed = $this->grant('recipe:apply', $input);
        $finite = new ToolContext($signed->actor, 'cli', ['recipe:apply']);
        $before = $this->snapshot();
        $refusal = ($this->apply->handler)($input, $signed, $finite);
        self::assertFalse($refusal['ok']);
        self::assertSame(0, $refusal['executed_count']);
        self::assertSame($before, $this->snapshot());
    }

    public function testTheHandlerRechecksStateEvenAfterTheConsoleReadIt(): void
    {
        $input = ['recipe' => 'demo', 'plan' => $this->plan()['plan_digest']];
        $signed = $this->grant('recipe:apply', $input);
        $this->write(['work' => [['op' => 'make:entity', 'args' => ['name' => 'Changed']]]]);
        $before = $this->snapshot();
        $answer = ($this->apply->handler)($input, $signed, ToolContext::cli());
        self::assertSame('plan_mismatch', $answer['error']);
        self::assertSame($this->plan()['plan_digest'], $answer['plan_digest']);
        self::assertSame($before, $this->snapshot());
    }

    public function testNoPlanStillUsesTheStoredAskSequence(): void
    {
        $store = new SessionStore(new InMemoryEventStore());
        $this->kernel->container()->registerService(SessionStore::class, $store);
        $outcome = ($this->apply->handler)(['recipe' => 'demo']);
        self::assertTrue($outcome['paused']);
        self::assertSame('make', $outcome['pending_operation']);
        self::assertNotNull($store->load('recipe:demo')?->pausedSequence);
        self::assertFileDoesNotExist($this->root . '/step');
    }

    /** @param array<string, mixed> $arguments */
    private function grant(string $operation, array $arguments): InvocationContext
    {
        $key = new LabSigner();
        [$payload, $signature] = $key->sign($operation, $arguments, 'lab', time());
        $grant = new GrantedAuthorization(
            OperationAuthorization::fromCanonical($payload),
            $key->verify($payload, $signature),
            $payload,
            $signature,
        );
        $this->kernel->container()->registerService(GrantedAuthorization::class, $grant);

        return new InvocationContext(actor: 'key:' . $key->fingerprint, verified: true, channel: 'cli', authorizationId: 'sha256:' . hash('sha256', $payload));
    }
}

/** Test provider with a single observable effect and confidential output. */
final class TestRecipeSteps implements CommandProvider
{
    public function __construct(private readonly DIContainerInterface $container)
    {
    }

    /** @return list<Operation> */
    public function operations(): array
    {
        return [new Operation('make', 'Write an item', function (array $input): array {
            if ($input['name'] === 'Throw') {
                throw new \RuntimeException('private fixture');
            }
            if ($input['name'] === 'Stop') {
                return ['ok' => false, 'guidance' => 'Review'];
            }
            $root = $this->container->get(AppRoot::class)->path;
            file_put_contents($root . '/step', $input['what'] . ':' . $input['name']);

            return ['ok' => true, 'guidance' => 'Next redaction-fixture', 'secret' => 'redaction-fixture'];
        }, mutating: true, scopes: ['make'], effects: new EffectProfile(Mutation::Persistent, Externality::None, Reversibility::ManualRecovery, Authority::WriteAsUser, subject: Subject::Executable))];
    }
}
