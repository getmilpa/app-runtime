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
use Milpa\ToolRuntime\Contracts\CallPolicy;
use Milpa\ToolRuntime\Contracts\ToolContext;
use Milpa\ToolRuntime\Identity\GrantedAuthorization;
use Milpa\ToolRuntime\Identity\OperationAuthorization;
use Milpa\ToolRuntime\Policy\AuthorizationResult;
use Milpa\ToolRuntime\ToolDefinition;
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

    /** What a recipe leaves is said before it is signed, by each door, and again when it is done. */
    public function testEveryDoorSaysWhatTheRecipeDelivers(): void
    {
        $scaffold = 'Skeleton scaffold — creates structure and unfilled operation stubs (run implement before calling them).';
        foreach (['starter' => 'Working starter — ready to use immediately after recipe:apply.', 'scaffold' => $scaffold] as $kind => $delivery) {
            $this->write(['kind' => $kind, 'work' => [['op' => 'make:entity', 'args' => ['name' => 'Item']]]]);
            $plan = $this->plan();
            $trial = $this->terminal(true, 'recipe:try', '--recipe=demo');
            $preview = json_decode((string) file_get_contents($this->root . '/' . $trial['previewFile']), true, flags: \JSON_THROW_ON_ERROR);
            $done = $this->signed($plan['plan_digest']);
            foreach ([$plan, $this->terminal(true, 'recipe:list')['recipes'][0], $trial, $preview, $done] as $said) {
                self::assertSame([$kind, $delivery], [$said['kind'], $said['delivery']]);
            }
            self::assertSame($kind === 'scaffold' ? $scaffold : null, $done['note'] ?? null);
        }

        $this->write(['kind' => 'starter', 'work' => [['op' => 'make:operation', 'args' => ['name' => 'Item']]]]);
        self::assertSame('scaffold', $this->plan()['kind'], 'nobody declares away an operation that is not written');

        $this->write(['kind' => 'starter', 'work' => [['op' => 'make:entity', 'args' => ['name' => 'Stop']]]]);
        $stopped = $this->signed($this->plan()['plan_digest'], false);
        self::assertSame('starter', $stopped['kind']);
        self::assertArrayNotHasKey('delivery', $stopped, 'a run that stopped delivered nothing that is ready to use');
    }

    public function testWhatTheRunRegisteredIsNotLeftToThePersonWhoSigned(): void
    {
        $notice = static fn (string $plugin): string => "New plugin — register it so the kernel boots it: run `plugins.register` with name={$plugin} (it lists {$plugin}::class in config/plugins.php).";
        $make = ['op' => 'make', 'args' => ['what' => 'crud', 'name' => 'Item', 'says' => $notice('Shop') . ' Its boot() is yours.']];
        foreach ([
            [['name' => 'Shop'], 'Its boot() is yours.'],
            [['name' => 'App\\Plugins\\Shop\\Shop'], 'Its boot() is yours.'],
            [['name' => 'Desk'], $notice('Shop') . ' Its boot() is yours.'],
        ] as [$register, $left]) {
            $this->write(['work' => [$make, ['op' => 'plugins.register', 'args' => $register]]]);
            self::assertSame([['operation' => 'make', 'guidance' => $left]], $this->signed($this->plan()['plan_digest'])['remaining']);
        }

        $this->write(['work' => [['op' => 'make', 'args' => ['what' => 'crud', 'name' => 'Item', 'says' => $notice('Refused')]], ['op' => 'plugins.register', 'args' => ['name' => 'Refused']]]]);
        self::assertSame([['operation' => 'make', 'guidance' => $notice('Refused')]], $this->signed($this->plan()['plan_digest'], false)['remaining']);

        $this->write(['work' => [['op' => 'make', 'args' => ['what' => 'crud', 'name' => 'Item', 'says' => $notice('Shop')]], ['op' => 'plugins.register', 'args' => ['name' => 'Shop']]]]);
        self::assertSame([], $this->signed($this->plan()['plan_digest'])['remaining']);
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
            ['kind' => 'working'],
            ['kind' => null],
            ['kind' => ['starter']],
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
        self::assertSame([['operation' => 'make', 'ok' => false]], $result['steps'], 'which step it was is not private');
        self::assertStringStartsWith('«make» ended in RuntimeException.', $result['reason']);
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

    /** What the plan prints is copied as it is, so each command carries the signature it will be asked for. */
    public function testEveryCommandOfThePlanCarriesItsSignature(): void
    {
        $this->write(['requires' => ['capabilities' => ['milpa/devtools', 'milpa/data']]]);
        self::assertSame(
            ['php bin/coa capabilities:enable milpa/devtools --sign', 'php bin/coa capabilities:enable milpa/data --sign'],
            array_column($this->plan()['capabilities'], 'command'),
        );
    }

    /** The batch is what the machine can refuse, so it goes first: a house it stopped is not half founded. */
    public function testABatchThisMachineRefusesLeavesTheHouseUnfoundedAndSaysWhy(): void
    {
        $this->write([
            'foundation' => ['domain' => 'Catalog', 'objective' => 'Track catalog items'],
            'requires' => ['capabilities' => ['milpa/devtools']],
            'work' => [['op' => 'make:entity', 'args' => ['name' => 'Item']]],
        ]);
        file_put_contents($this->root . '/config/operations.php', '<?php return ' . var_export([RecipeOperations::class, CapabilityOperations::class, TestFoundation::class], true) . ';');
        $path = (string) getenv('PATH');
        mkdir($this->root . '/tools');
        file_put_contents($this->root . '/tools/bwrap', "#!/bin/sh\nexit 1\n");
        chmod($this->root . '/tools/bwrap', 0o755);
        $digest = $this->plan()['plan_digest'];
        putenv('PATH=' . $this->root . '/tools:' . $path);
        try {
            $refused = $this->signed($digest, false);
        } finally {
            putenv('PATH=' . $path);
        }

        self::assertFileDoesNotExist($this->root . '/.milpa/foundation.json');
        self::assertFileDoesNotExist($this->root . '/step');
        self::assertSame([0, 0, 3, []], [$refused['composer_runs'], $refused['executed_count'], $refused['steps_total'], $refused['steps']]);
        self::assertStringContainsString('bwrap is installed, and is refused a namespace here', $refused['error']);
        self::assertStringContainsString('Nothing was written', $refused['error']);
        self::assertStringContainsString('--accept-unconfined', $refused['error'], 'and the way on');
        self::assertSame($digest, $this->plan()['plan_digest'], 'the same plan can be applied where it can be confined');
    }

    public function testTheHouseIsFoundedOnceItsCapabilitiesAreInAndBeforeTheWork(): void
    {
        $this->needsAnUndeclaredCapability(['domain' => 'Catalog', 'objective' => 'Track catalog items']);
        $done = $this->signed($this->plan()['plan_digest']);
        self::assertSame(['capabilities:enable', 'foundation:found', 'make'], array_column($done['steps'], 'operation'));
        self::assertSame([3, 3], [$done['executed_count'], $done['steps_total']]);
        self::assertFileExists($this->root . '/.milpa/foundation.json');
    }

    /** What is known to be refused is refused before anything is installed for it. */
    public function testAFoundationThisCallMayNotWriteInstallsNothing(): void
    {
        $this->needsAnUndeclaredCapability(['domain' => 'Catalog', 'objective' => 'Track catalog items']);
        $input = ['recipe' => 'demo', 'plan' => $this->plan()['plan_digest']];
        $signed = $this->grant('recipe:apply', $input);
        $this->kernel->container()->registerService(CallPolicy::class, new class () implements CallPolicy {
            public function authorize(ToolContext $context, ToolDefinition $tool, array $arguments): AuthorizationResult
            {
                return $tool->name === 'foundation_found' ? AuthorizationResult::denied('This host is founded by hand.') : AuthorizationResult::allowed();
            }
        });
        $before = $this->snapshot();
        $refused = ($this->apply->handler)($input, $signed, ToolContext::cli());
        self::assertSame('Recipe step unavailable or refused: foundation:found: This host is founded by hand.', $refused['error']);
        self::assertSame($before, $this->snapshot());
    }

    /** A recipe applied twice is the ordinary case: what is there already has to be said, without the secrets of the house. */
    public function testAStepThatRefusesSaysWhyWithTheSecretsTakenOut(): void
    {
        file_put_contents($this->root . '/.env', "LAB_SECRET=redaction-fixture\n");
        $this->write(['work' => [['op' => 'make:entity', 'args' => ['name' => 'Exists']]]]);
        $refused = $this->signed($this->plan()['plan_digest'], false);
        self::assertSame(
            'Recipe step failed: make: src/Item.php already exists [secret]; use another name; name: taken',
            $refused['error'],
        );
        self::assertSame([['operation' => 'make', 'ok' => false]], $refused['steps']);
    }

    /** A long answer is cut after the secrets are out of it: half a secret is one nothing recognizes. */
    public function testALongReasonIsCutWithoutLeavingHalfASecret(): void
    {
        file_put_contents($this->root . '/.env', "LAB_SECRET=redaction-fixture\n");
        $this->write(['work' => [['op' => 'make:entity', 'args' => ['name' => 'Long']]]]);
        $error = $this->signed($this->plan()['plan_digest'], false)['error'];
        self::assertStringEndsWith('…', $error);
        self::assertLessThan(1100, mb_strlen($error));
        self::assertStringNotContainsString('redaction', $error);
    }

    public function testAStepThatGivesNoReasonIsSaidToGiveNone(): void
    {
        $this->write(['work' => [['op' => 'make:entity', 'args' => ['name' => 'Stop']]]]);
        self::assertSame('Recipe step failed: make: it gave no reason', $this->signed($this->plan()['plan_digest'], false)['error']);
    }

    public function testAStepThatIsNotOfferedSaysWhichNameARecipeUses(): void
    {
        foreach ([
            'lab:none' => 'this house offers no operation by that name',
            'lab:dotted' => 'a recipe names it «lab.dotted»',
            'lab.web' => 'the terminal does not offer it',
            'lab.wide' => 'it can do more than a signed recipe:apply may',
        ] as $operation => $why) {
            $this->write(['work' => [['op' => $operation]]]);
            $refused = $this->signed($this->plan()['plan_digest'], false);
            self::assertSame("Recipe step unavailable or refused: {$operation}: {$why}", $refused['error']);
        }
    }

    /** The plan is read before the signature is spent, and it is when a plugin that is there already can be seen. */
    public function testThePlanWarnsOfAPluginTheHouseAlreadyHas(): void
    {
        $this->write(['work' => [
            ['op' => 'make:entity', 'args' => ['name' => 'Item', 'plugin' => 'Catalog']],
            ['op' => 'make:entity', 'args' => ['name' => 'Price', 'plugin' => 'Catalog']],
            ['op' => 'make:entity', 'args' => ['name' => 'Other', 'plugin' => '../Plugins/Catalog']],
        ]]);
        $fresh = $this->plan();
        self::assertArrayNotHasKey('warning', $fresh);
        TinyHouse::plugin($this->root, 'Catalog');
        $again = $this->plan();
        self::assertSame(
            'src/Plugins/Catalog is already in this house. A step that would make a file it holds fails there, and leaves that file as it is.',
            $again['warning'],
        );
        unset($again['warning']);
        self::assertSame($fresh, $again, 'it warns, and signs the same plan');
    }

    /** @param array<string, string> $foundation */
    private function needsAnUndeclaredCapability(array $foundation): void
    {
        $this->write([
            'foundation' => $foundation,
            'requires' => ['capabilities' => ['milpa/devtools']],
            'work' => [['op' => 'make:entity', 'args' => ['name' => 'Item']]],
        ]);
        file_put_contents($this->root . '/config/operations.php', '<?php return [\\' . RecipeOperations::class . '::class, \\' . CapabilityOperations::class . '::class, \\' . TestFoundation::class . '::class];');
        file_put_contents($this->root . '/vendor/composer/installed.json', json_encode(['packages' => [[
            'name' => 'milpa/devtools', 'extra' => ['milpa' => ['capability' => ['id' => 'devtools', 'operations' => [TestRecipeSteps::class]]]],
        ]]], \JSON_THROW_ON_ERROR));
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

/** Founds the house under test. The shipped operation finds its root from vendor/, which here is this package. */
final class TestFoundation implements CommandProvider
{
    public function __construct(private readonly DIContainerInterface $container)
    {
    }

    /** @return list<Operation> */
    public function operations(): array
    {
        return [new Operation(
            'foundation:found',
            'Found the house under test',
            fn (array $input): array => Foundation::found($input, $this->container->get(AppRoot::class)->path),
            mutating: true,
            effects: new EffectProfile(Mutation::Persistent, Externality::None, Reversibility::ManualRecovery, Authority::Privileged, subject: Subject::Configuration),
        )];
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
            if ($input['name'] === 'Exists') {
                return ['ok' => false, 'error' => 'src/Item.php already exists redaction-fixture', 'reason' => ' use another name ',
                    'message' => 'use another name', 'errors' => [['name: taken'], 7, '']];
            }
            if ($input['name'] === 'Long') {
                return ['ok' => false, 'error' => str_repeat('x', 990) . 'redaction-fixture' . str_repeat('y', 200)];
            }
            $root = $this->container->get(AppRoot::class)->path;
            file_put_contents($root . '/step', $input['what'] . ':' . $input['name']);

            return ['ok' => true, 'guidance' => $input['says'] ?? 'Next redaction-fixture', 'secret' => 'redaction-fixture'];
        }, mutating: true, scopes: ['make'], effects: new EffectProfile(Mutation::Persistent, Externality::None, Reversibility::ManualRecovery, Authority::WriteAsUser, subject: Subject::Executable)),
            new Operation('plugins.register', 'List a plugin', static fn (array $input): array => ['ok' => $input['name'] !== 'Refused'], effects: EffectProfile::readOnly()),
            new Operation('lab.dotted', 'Named with a dot, typed with a colon', static fn (): array => ['ok' => true], effects: EffectProfile::readOnly()),
            new Operation('lab.web', 'Offered over HTTP alone', static fn (): array => ['ok' => true], surfaces: ['http'], effects: EffectProfile::readOnly()),
            new Operation('lab.wide', 'Reaches further than the recipe that calls it', static fn (): array => ['ok' => true], mutating: true),
        ];
    }
}
