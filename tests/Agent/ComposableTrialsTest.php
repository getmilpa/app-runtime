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
use Milpa\AppRuntime\Agent\AppliedTrials;
use Milpa\AppRuntime\Agent\HouseObservedClosure;
use Milpa\AppRuntime\Agent\PluginAuthoringPolicy;
use Milpa\AppRuntime\Agent\SessionToolGate;
use Milpa\AppRuntime\Agent\TrialAwareRegistry;
use Milpa\AppRuntime\Agent\TrialRouter;
use Milpa\AppRuntime\Agent\TrialRunner;
use Milpa\AppRuntime\Agent\TrialWorkspace;
use Milpa\AppRuntime\Config\SecretFiles;
use Milpa\AppRuntime\Operations\TrialPromotionPlan;
use Milpa\AppRuntime\Support\BootCandidate;
use Milpa\Command\Effect\Authority;
use Milpa\Command\Effect\EffectProfile;
use Milpa\Command\Effect\Externality;
use Milpa\Command\Effect\Mutation;
use Milpa\Command\Effect\Reversibility;
use Milpa\Command\Effect\Subject;
use Milpa\Command\Operation;
use Milpa\DevTools\Operations\EditHandler;
use Milpa\DevTools\Operations\ImplementHandler;
use Milpa\DevTools\Operations\SourceReadHandler;
use Milpa\DevTools\Support\RootResolver;
use Milpa\EventStore\InMemoryEventStore;
use Milpa\ToolRuntime\Contracts\ToolContext;
use Milpa\ToolRuntime\ToolRegistry;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * Composable authoring trials: multiple `make`, `plugins.register`, `implement`, `edit`, and `test` steps
 * execute inside one open trial copy (`workspace="new"` -> `workspace="<id>"`), strip `workspace` before
 * reaching inner handlers, report per-step deltas for {@see HouseObservedClosure}, suppress intermediate
 * {@see AppliedTrials} auto-promotion, and fail closed on invalid, closed, stale, or cross-plugin workspaces.
 */
final class ComposableTrialsTest extends TestCase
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

    public function testGetToolSummariesExposesOptionalWorkspaceOnlyOnComposableOperations(): void
    {
        $root = $this->root();
        $runner = new TrialRunner(bwrap: $this->fakeExecBwrap());
        [$registry] = $this->buildRegistry($root, $runner);

        $byName = [];
        foreach ($registry->getToolSummaries() as $tool) {
            $byName[$tool['name']] = $tool;
        }

        foreach (['make', 'implement', 'edit', 'test', 'plugins_register', 'entity_seed'] as $composable) {
            $schema = $byName[$composable]['inputSchema'];
            self::assertArrayHasKey('workspace', $schema['properties'] ?? [], "{$composable} exposes optional workspace");
            self::assertSame('string', $schema['properties']['workspace']['type'] ?? null);
            self::assertNotContains('workspace', $schema['required'] ?? [], "{$composable} keeps workspace optional");
        }
        self::assertArrayNotHasKey('workspace', $byName['config_set']['inputSchema']['properties'] ?? [], 'non-composable operations never gain workspace');
    }

    public function testMultiStepComposableTrialStripsWorkspaceTracksPerStepDeltasAndSuppressesAutoPromote(): void
    {
        $root = $this->root();
        $runner = new TrialRunner(bwrap: $this->fakeExecBwrap());
        $events = new InMemoryEventStore();
        $sessions = new SessionStore($events);
        $sessions->start('s-1', 'build plugin Alpha', AutonomyMode::Ask);
        [$registry, $router, $hostCalls] = $this->buildRegistry($root, $runner, $sessions, 's-1');

        // Admit `make what=operation` and `plugins.register` in AppliedTrials to prove `workspace` suppresses auto-promote.
        $applied = AppliedTrials::forRoot($root);
        $applied->admit('make what=operation', 'rod', '2026-12-12T00:00:00+00:00');
        $applied->admit('plugins.register', 'rod', '2026-12-12T00:00:01+00:00');
        $registry->houseApplies($applied);

        // Step 1: open composable trial with workspace="new".
        $step1 = $registry->call('make', ['what' => 'operation', 'plugin' => 'Alpha', 'name' => 'CreateItem', 'workspace' => 'new']);
        self::assertTrue($step1->success, (string) $step1->error);
        $ws = (string) ($step1->data['workspace'] ?? '');
        self::assertMatchesRegularExpression(TrialRouter::WORKSPACE_PATTERN, $ws);
        self::assertArrayNotHasKey('workspace', $step1->data['output']['received'] ?? [], 'workspace is stripped before inner handler');
        self::assertSame(['src/Plugins/Alpha/Operations/CreateItem.php' => 'added'], $step1->data['changed']);
        self::assertArrayNotHasKey('workspace_changed', $step1->data, 'first step had no prior diff');
        self::assertArrayNotHasKey('applies', $step1->data, 'AppliedTrials auto-promote is suppressed when workspace="new" is passed');
        self::assertNull($registry->saidItApplies($ws));
        self::assertSame($ws, $step1->data['to_apply']['arguments']['workspace'] ?? null);

        // Record step 1 in the session stream so HouseObservedClosure folds it later.
        $this->recordCall($sessions, 's-1', 'make', ['what' => 'operation', 'plugin' => 'Alpha', 'name' => 'CreateItem', 'workspace' => 'new'], $step1->data);

        // Step 2: reuse the open workspace for plugins.register.
        $step2 = $registry->call('plugins_register', ['name' => 'Alpha', 'workspace' => $ws]);
        self::assertTrue($step2->success, (string) $step2->error);
        self::assertSame($ws, $step2->data['workspace']);
        self::assertSame(['config/plugins.php' => 'modified'], $step2->data['changed'], 'per-step delta excludes CreateItem.php');
        self::assertSame([
            'config/plugins.php' => 'modified',
            'src/Plugins/Alpha/Operations/CreateItem.php' => 'added',
        ], $step2->data['workspace_changed']);
        self::assertArrayNotHasKey('applies', $step2->data, 'AppliedTrials auto-promote stays suppressed inside workspace');

        // Step 3: add a second operation scaffold inside the same workspace.
        $step3 = $registry->call('make', ['what' => 'operation', 'plugin' => 'Alpha', 'name' => 'DeleteItem', 'workspace' => $ws]);
        self::assertTrue($step3->success, (string) $step3->error);
        self::assertSame(['src/Plugins/Alpha/Operations/DeleteItem.php' => 'added'], $step3->data['changed']);
        $this->recordCall($sessions, 's-1', 'make', ['what' => 'operation', 'plugin' => 'Alpha', 'name' => 'DeleteItem', 'workspace' => $ws], $step3->data);

        // Step 4: implement ONLY CreateItem inside the same workspace; DeleteItem remains unfilled.
        $step4 = $registry->call('implement', ['plugin' => 'Alpha', 'class' => 'CreateItem', 'content' => '<?php // filled', 'workspace' => $ws]);
        self::assertTrue($step4->success, (string) $step4->error);
        self::assertSame(['src/Plugins/Alpha/Operations/CreateItem.php' => 'added'], $step4->data['changed'], 'per-step delta contains only the file modified in this step');
        self::assertArrayHasKey('src/Plugins/Alpha/Operations/DeleteItem.php', $step4->data['workspace_changed']);
        $this->recordCall($sessions, 's-1', 'implement', ['plugin' => 'Alpha', 'class' => 'CreateItem', 'workspace' => $ws], $step4->data);

        // Step 5: run `test` inside the same workspace (writes no files); pending promotion must stay advertised!
        $step5 = $registry->call('test', ['path' => 'tests/Plugins/Alpha', 'workspace' => $ws]);
        self::assertTrue($step5->success, (string) $step5->error);
        self::assertSame([], $step5->data['changed']);
        self::assertCount(3, $step5->data['workspace_changed']);
        self::assertSame($ws, $step5->data['to_apply']['arguments']['workspace'] ?? null);
        self::assertStringContainsString('still holds pending changes', (string) ($step5->data['note'] ?? ''));

        // Verify HouseObservedClosure accurately sees DeleteItem still unfilled when the workspace lands in one promote!
        $promotePayload = [
            'ok' => true,
            'workspace' => $ws,
            'promoted' => array_keys($step5->data['workspace_changed']),
            'evidence' => ['predicate' => 'promoted', 'from' => ['workspace' => $ws]],
            'capabilities' => [[
                'predicate' => 'declared',
                'subject' => 'Alpha',
                'environment' => ['kind' => 'house'],
                'operations' => [
                    ['name' => 'alpha:create', 'file' => 'src/Plugins/Alpha/Operations/CreateItem.php', 'effects' => true, 'scoped' => true],
                    ['name' => 'alpha:delete', 'file' => 'src/Plugins/Alpha/Operations/DeleteItem.php', 'effects' => true, 'scoped' => true],
                ],
            ]],
        ];
        $this->recordCall($sessions, 's-1', 'sandbox_promote', ['workspace' => $ws], $promotePayload);
        $closure = HouseObservedClosure::of($sessions->stream('s-1'), $sessions->facts('s-1'));
        self::assertFalse($closure['derived'], 'DeleteItem was never implemented, so the single promotion must not falsely mark both scaffolds filled');
        self::assertStringContainsString('alpha:delete', (string) $closure['reason']);
        self::assertStringNotContainsString('alpha:create', (string) $closure['reason']);

        // Control: omitting `workspace` still triggers AppliedTrials auto-promote identically to before.
        $standalone = $registry->call('plugins_register', ['name' => 'Alpha']);
        self::assertTrue($standalone->success, (string) $standalone->error);
        self::assertSame('plugins.register', $registry->saidItApplies((string) $standalone->data['workspace']));
        self::assertArrayHasKey('applies', $standalone->data);

        self::assertSame(0, $hostCalls->count, 'no trial call ever fell through to the host handler');
        self::assertNotNull($router->workspace($ws));
    }

    public function testInvalidClosedStaleCrossPluginAndUnavailableWorkspacesFailClosed(): void
    {
        $root = $this->root();
        $runner = new TrialRunner(bwrap: $this->fakeExecBwrap());
        [$registry, $router, $hostCalls] = $this->buildRegistry($root, $runner, withAuthoringPolicy: true);
        $ctx = new ToolContext(principal: 'test-seat', channel: 'cli', scopes: ['plugins.Alpha:write', 'plugins.Beta:write', 'plugins.config:write']);

        // 1. Invalid format / empty / non-string fail closed.
        foreach (['', '../escape', 'bad-id', 123] as $bad) {
            $res = $registry->call('make', ['what' => 'operation', 'plugin' => 'Alpha', 'name' => 'Op', 'workspace' => $bad], $ctx);
            self::assertFalse($res->success);
            self::assertStringContainsString('Invalid workspace', (string) $res->error);
        }

        // 2. Unknown / discarded workspace fails closed.
        $missing = $registry->call('make', ['what' => 'operation', 'plugin' => 'Alpha', 'name' => 'Op', 'workspace' => 'wdeadbeefdeadbeef'], $ctx);
        self::assertFalse($missing->success);
        self::assertStringContainsString('does not exist or was discarded', (string) $missing->error);

        // 3. Open a real workspace bound to plugin Alpha via authoring.json.
        $opened = $registry->call('make', ['what' => 'operation', 'plugin' => 'Alpha', 'name' => 'Op', 'workspace' => 'new'], $ctx);
        self::assertTrue($opened->success, (string) $opened->error);
        $ws = (string) $opened->data['workspace'];
        $openWs = $router->workspace($ws);
        self::assertNotNull($openWs);
        self::assertSame('Alpha', TrialRouter::boundPlugin($openWs));

        // 4. Cross-plugin reuse is refused by router, policy, and runner alike.
        $cross = $registry->call('make', ['what' => 'operation', 'plugin' => 'Beta', 'name' => 'Other', 'workspace' => $ws], $ctx);
        self::assertFalse($cross->success);
        self::assertStringContainsString('bound to plugin «Alpha»', (string) $cross->error);

        $policy = new PluginAuthoringPolicy($root, $runner);
        try {
            $policy->writePaths($ctx, 'make', ['plugin' => 'Beta', 'workspace' => $ws]);
            self::fail('PluginAuthoringPolicy::writePaths must refuse cross-plugin workspace reuse');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('bound to plugin «Alpha»', $e->getMessage());
        }

        try {
            $runner->run($openWs, 'make', ['plugin' => 'Beta'], ['src/Plugins/Beta', 'tests/Plugins/Beta']);
            self::fail('TrialRunner::run must refuse cross-plugin writePaths over a bound workspace');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('bound to plugin «Alpha»', $e->getMessage());
        }

        // 5. Stale workspace (host modified after creation) fails closed.
        file_put_contents($root . '/src/A.php', "<?php // changed on host\n");
        $stale = $registry->call('implement', ['plugin' => 'Alpha', 'class' => 'Op', 'content' => '<?php', 'workspace' => $ws], $ctx);
        self::assertFalse($stale->success);
        self::assertSame(
            "Trial workspace «{$ws}» is stale because the host changed since it was created; discard it or pass workspace=\"new\" to start a fresh trial. "
            . "Its files can still be read (source_read or source_page with workspace=\"{$ws}\"), to carry over what is needed. Nothing ran.",
            $stale->error,
        );
        $read = (new SourceReadHandler(new RootResolver($root)))->handle(['path' => 'src/Plugins/Alpha/Operations/Op.php', 'workspace' => $ws]);
        self::assertTrue($read['ok'], (string) ($read['error'] ?? ''));
        self::assertSame(file_get_contents($openWs->copy . '/src/Plugins/Alpha/Operations/Op.php'), $read['content'] ?? null, 'and they can: a stale trial is closed to writing alone');

        // 6. Already-promoted workspace fails closed with explicit message.
        $promotedId = 'w1111222233334444';
        mkdir($root . '/var/trials/' . $promotedId, 0o777, true);
        file_put_contents($root . '/var/trials/' . $promotedId . '/promoted.json', '{"src/Plugins/Alpha/Op.php":"added"}');
        $promoted = $registry->call('make', ['what' => 'operation', 'plugin' => 'Alpha', 'name' => 'Op', 'workspace' => $promotedId], $ctx);
        self::assertFalse($promoted->success);
        self::assertStringContainsString('already promoted', (string) $promoted->error);

        // 7. Unavailable TrialRunner fails closed when workspace is explicitly requested.
        [$noSandboxRegistry, , $noSandboxHostCalls] = $this->buildRegistry($root, new TrialRunner(bwrap: '/nonexistent/bwrap'));
        $unavail = $noSandboxRegistry->call('make', ['what' => 'operation', 'plugin' => 'Alpha', 'name' => 'Op', 'workspace' => 'new']);
        self::assertFalse($unavail->success);
        self::assertStringContainsString('confined trial runner', (string) $unavail->error);
        self::assertSame(0, $noSandboxHostCalls->count, 'explicit workspace must fail closed and never fall back to host');

        self::assertSame(0, $hostCalls->count, 'zero rejected calls ever touched the host handler');
    }

    public function testSessionToolGateResolvesScaffoldsInsideOpenWorkspaceAndRefusesBadWorkspacesEarly(): void
    {
        $root = $this->root();
        mkdir($root . '/src/Plugins/Alpha', 0o777, true);
        $runner = new TrialRunner(bwrap: $this->fakeExecBwrap());
        $router = new TrialRouter($root, $runner, $this->composableRunnerScript(), confinedTesting: true);

        $ws = TrialWorkspace::materialize($root, 'wabcdef1234567890', $this->composableRunnerScript());
        mkdir($ws->copy . '/src/Plugins/Alpha/Operations', 0o777, true);
        file_put_contents($ws->copy . '/src/Plugins/Alpha/Operations/CreateItem.php', "<?php\n// scaffold\n");

        $implement = new Operation(
            name: 'implement',
            description: 'fills a class',
            handler: [ImplementHandler::class, 'handle'],
            mutating: true,
            effects: new EffectProfile(mutation: Mutation::Persistent, externality: Externality::None, reversibility: Reversibility::Compensatable, authority: Authority::WriteAsUser, subject: Subject::Executable),
        );
        $events = new InMemoryEventStore();
        $sessions = new SessionStore($events);
        $sessions->start('s-gate', 'implement CreateItem in Alpha', AutonomyMode::Auto);
        $session = $sessions->load('s-gate');
        self::assertNotNull($session);
        $gate = new SessionToolGate($sessions, $session, [$implement], trialRouter: $router);

        // Inside the open workspace where CreateItem.php exists, foreknownRefusal allows the call!
        self::assertNull($gate->refuse('implement', ['plugin' => 'Alpha', 'class' => 'CreateItem', 'workspace' => $ws->id]));

        // Inside the open workspace where MissingOp.php does NOT exist, foreknownRefusal rejects cleanly without asking a human.
        $missing = $gate->refuse('implement', ['plugin' => 'Alpha', 'class' => 'MissingOp', 'workspace' => $ws->id]);
        self::assertNotNull($missing);
        self::assertStringContainsString('in trial «' . $ws->id . '»', $missing);

        // Bad workspace is refused immediately before intent/policy gates.
        $bad = $gate->refuse('implement', ['plugin' => 'Alpha', 'class' => 'CreateItem', 'workspace' => 'w0000000000000000']);
        self::assertNotNull($bad);
        self::assertStringContainsString('does not exist or was discarded', $bad);
    }

    public function testEphemeralAuthorizationsAreWithheldFromCopiesAndDoNotStaleOpenWorkspaces(): void
    {
        $root = $this->root();
        mkdir($root . '/storage/authorizations', 0o777, true);
        file_put_contents($root . '/storage/authorizations/old-token', '{"sig":"a"}');

        self::assertTrue(SecretFiles::withheldFromCopy('storage/authorizations'));
        self::assertTrue(SecretFiles::withheldFromCopy('storage/authorizations/old-token'));
        self::assertTrue(SecretFiles::withheldFromCopy('STORAGE\\Authorizations\\Token'));
        self::assertContains('storage/authorizations', SecretFiles::withheldUnder($root));

        $ws = TrialWorkspace::materialize($root, 'w9999888877776666', $this->composableRunnerScript());
        self::assertFileDoesNotExist($ws->copy . '/storage/authorizations/old-token', 'one-time signed authorizations never travel into trial copies');
        self::assertTrue($ws->hasCurrentInputs());

        // Rotating files under storage/authorizations/ (as `--sign` does on every host CLI act) must NOT stale the workspace.
        unlink($root . '/storage/authorizations/old-token');
        file_put_contents($root . '/storage/authorizations/new-token', '{"sig":"b"}');
        self::assertTrue($ws->hasCurrentInputs(), 'rotating storage/authorizations/ must never falsely stale an open composable trial');
    }

    public function testSignedEffectAuditLogIsWithheldFromCopiesAndDoesNotStaleOpenWorkspaces(): void
    {
        $root = $this->root();
        mkdir($root . '/storage/audit', 0o777, true);
        mkdir($root . '/storage/audit-backup', 0o777, true);
        file_put_contents($root . '/storage/audit/signed-effects.jsonl', "{\"id\":\"sea-1\"}\n");
        file_put_contents($root . '/storage/audit-backup/signed-effects.jsonl', "{\"id\":\"bk-1\"}\n");

        self::assertTrue(SecretFiles::withheldFromCopy('storage/audit'));
        self::assertTrue(SecretFiles::withheldFromCopy('storage/audit/'));
        self::assertTrue(SecretFiles::withheldFromCopy('/storage/audit/signed-effects.jsonl'));
        self::assertTrue(SecretFiles::withheldFromCopy('./storage//./audit/signed-effects.jsonl'));
        self::assertTrue(SecretFiles::withheldFromCopy('storage/x/../audit/signed-effects.jsonl'));
        self::assertTrue(SecretFiles::withheldFromCopy('STORAGE\\Audit\\signed-effects.jsonl'));
        self::assertFalse(SecretFiles::withheldFromCopy('storage/audit-backup/signed-effects.jsonl'), 'sibling directory must not be matched by prefix');
        self::assertFalse(SecretFiles::withheldFromCopy('storage/audit.jsonl'), 'sibling file must not be matched by prefix');
        self::assertContains('storage/audit/signed-effects.jsonl', SecretFiles::withheldUnder($root));
        self::assertContains($root . '/storage/audit/signed-effects.jsonl', SecretFiles::existingUnder($root), 'confined process mask must cover host signed-effect audit log (ADR 0625)');

        $ws = TrialWorkspace::materialize($root, 'w8888777766665555', $this->composableRunnerScript());
        self::assertFileDoesNotExist($ws->copy . '/storage/audit/signed-effects.jsonl', 'host signed-effect audit log must never travel into trial copies');
        self::assertFileExists($ws->copy . '/storage/audit-backup/signed-effects.jsonl', 'non-withheld sibling directory still travels into trial copies');
        self::assertTrue($ws->hasCurrentInputs());

        // Appending signed-effect audit records (as `coa agent --sign` does on every leg boundary) must NOT stale the workspace.
        file_put_contents($root . '/storage/audit/signed-effects.jsonl', "{\"id\":\"sea-2\"}\n", \FILE_APPEND);
        self::assertTrue($ws->hasCurrentInputs(), 'appending to storage/audit/signed-effects.jsonl must never falsely stale an open composable trial');

        // Fail-closed promotion refusal: a trial that creates storage/audit/signed-effects.jsonl can never promote it.
        mkdir($ws->copy . '/storage/audit', 0o777, true);
        file_put_contents($ws->copy . '/storage/audit/signed-effects.jsonl', "{\"forged\":true}\n");
        $plan = TrialPromotionPlan::prepare($ws, $ws->diff(), null);
        self::assertIsArray($plan);
        self::assertFalse($plan['ok'] ?? true);
        self::assertStringContainsString('storage/audit/signed-effects.jsonl', (string) ($plan['error'] ?? ''));

        // Fail-closed BootCandidate refusal on storage/audit paths.
        try {
            BootCandidate::of($root, ['storage/audit/signed-effects.jsonl' => '{}']);
            self::fail('BootCandidate must refuse writes inside storage/audit');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('audit', $e->getMessage());
        }

        // Single-fault negative control: mutating the non-withheld sibling DOES stale the open workspace.
        file_put_contents($root . '/storage/audit-backup/signed-effects.jsonl', "{\"id\":\"bk-2\"}\n");
        self::assertFalse($ws->hasCurrentInputs(), 'mutating a non-withheld sibling must still flip hasCurrentInputs() to false');
    }

    /** What `capabilities:enable` says of itself: either file it writes closes the trials opened before it. */
    public function testWhatEnablingACapabilityWritesStalesTheTrialsAlreadyOpen(): void
    {
        foreach (['composer.lock' => '{"packages":[{"name":"milpa/live"}]}', 'config/operations.php' => "<?php return ['Provider'];\n"] as $written => $content) {
            $root = $this->root();
            file_put_contents($root . '/composer.lock', '{"packages":[]}');
            [$registry, $router] = $this->buildRegistry($root, new TrialRunner(bwrap: $this->fakeExecBwrap()));
            $ws = (string) ($registry->call('make', ['what' => 'operation', 'plugin' => 'Alpha', 'name' => 'Op', 'workspace' => 'new'])->data['workspace'] ?? '');
            self::assertTrue($router->workspace($ws)?->hasCurrentInputs(), 'the control: open, and current');

            file_put_contents($root . '/' . $written, $content);

            $after = $registry->call('make', ['what' => 'operation', 'plugin' => 'Alpha', 'name' => 'Second', 'workspace' => $ws]);
            self::assertFalse($after->success, $written);
            self::assertStringContainsString("Trial workspace «{$ws}» is stale", (string) $after->error);
        }
    }

    public function testEditOnTrialBornClassInThisSessionsWorkspaceDoesNotPauseForIntentWhilePreExistingHostClassStillDoes(): void
    {
        $root = $this->root();
        mkdir($root . '/src/Plugins/Alpha/Operations', 0o777, true);
        file_put_contents($root . '/src/Plugins/Alpha/Operations/LegacyOp.php', "<?php\n// pre-existing host class\n");
        $runner = new TrialRunner(bwrap: $this->fakeExecBwrap());
        $router = new TrialRouter($root, $runner, $this->composableRunnerScript(), confinedTesting: true);

        $ws = TrialWorkspace::materialize($root, 'w1234abcd5678ef90', $this->composableRunnerScript());
        file_put_contents($ws->copy . '/src/Plugins/Alpha/Operations/BrandNewTest.php', "<?php\n// trial-born class\n");
        file_put_contents($ws->copy . '/src/Plugins/Alpha/Operations/LegacyOp.php', "<?php\n// modified pre-existing class\n");

        $edit = new Operation(
            name: 'edit',
            description: 'edits a class',
            handler: [EditHandler::class, 'handle'],
            mutating: true,
            effects: new EffectProfile(mutation: Mutation::Persistent, externality: Externality::None, reversibility: Reversibility::Compensatable, authority: Authority::WriteAsUser, subject: Subject::Executable),
            namedTarget: 'class',
            amendsNamedTarget: true,
        );
        $events = new InMemoryEventStore();
        $sessions = new SessionStore($events);
        $sessions->start('s-edit', 'build the capability', AutonomyMode::Auto);
        $sessions->recordTrialRun('s-edit', [
            'workspace' => $ws->id,
            'operation' => 'make',
            'arguments_digest' => str_repeat('a', 64),
            'bounds' => TrialWorkspace::BOUNDS,
            'exit' => 0,
            'report' => [],
            'output_digest' => str_repeat('b', 64),
        ]);
        $session = $sessions->load('s-edit');
        self::assertNotNull($session);
        $gate = new SessionToolGate($sessions, $session, [$edit], petition: 'build the capability', trialRouter: $router);

        // 1. Trial-born class added inside THIS session's workspace: no intent pause!
        self::assertNull(
            $gate->refuse('edit', ['plugin' => 'Alpha', 'class' => 'BrandNewTest', 'workspace' => $ws->id]),
            'decisions/0596 parity: editing a class newly added inside this session\'s open trial must not pause for intent',
        );

        // 2. Pre-existing host class (status=modified, not added): STILL pauses for intent!
        $paused = $gate->refuse('edit', ['plugin' => 'Alpha', 'class' => 'LegacyOp', 'workspace' => $ws->id]);
        self::assertNotNull($paused, 'editing a pre-existing host class not named in the request must still pause for intent');
        self::assertStringContainsString('LegacyOp', $paused);
    }

    public function testTrialRunRepairsStillDispatchWhenARegisteredUserPluginFailsToBoot(): void
    {
        $root = $this->root();
        symlink(\dirname(__DIR__, 2) . '/vendor', $root . '/vendor');
        mkdir($root . '/var', 0o777, true);
        file_put_contents($root . '/config/app.php', "<?php return [];\n");
        file_put_contents($root . '/config/boot.php', <<<'PHP'
<?php
declare(strict_types=1);
if (! class_exists('BrokenUserPlugin', false)) {
    #[Milpa\Attributes\PluginMetadata(version: '0.0.1', author: 'test', site: 'https://example.com', name: 'BrokenUserPlugin', type: 'Service')]
    final class BrokenUserPlugin implements Milpa\Interfaces\Plugin\PluginInterface, Milpa\Command\CommandProvider {
        public function __construct(Milpa\Interfaces\Di\DIContainerInterface $container) {}
        public function boot(): void {}
        public function install(): void {}
        public function uninstall(): void {}
        public function enable(): void {}
        public function disable(): void {}
        public function operations(): array {
            throw new RuntimeException('broken user plugin declaration');
        }
    }
    final class StubRepairProvider implements Milpa\Command\CommandProvider {
        public function operations(): array {
            return [
                new Milpa\Command\Operation(
                    name: 'implement',
                    description: 'Stub repair operation',
                    handler: static fn (array $in): array => ['ok' => true, 'repaired' => $in['class'] ?? null],
                ),
            ];
        }
    }
}
return [
    'container' => new Milpa\Container\DIContainer(),
    'plugins' => [BrokenUserPlugin::class],
];
PHP);
        file_put_contents($root . '/config/operations.php', "<?php return [StubRepairProvider::class];\n");
        copy(\dirname(__DIR__, 2) . '/resources/trial-run.php', $root . '/trial-run.php');

        // 1. Repair operation (`implement`) succeeds via boot fallback despite BrokenUserPlugin!
        $repairOut = [];
        $repairCode = 0;
        exec(escapeshellarg(\PHP_BINARY) . ' ' . escapeshellarg($root . '/trial-run.php') . ' implement ' . escapeshellarg('{"class":"BrokenOp"}'), $repairOut, $repairCode);
        self::assertSame(0, $repairCode, implode("\n", $repairOut));
        $repairJson = json_decode((string) end($repairOut), true);
        self::assertSame(['ok' => true, 'repaired' => 'BrokenOp'], $repairJson);

        // 2. Non-repair operation (`plugins.register`) MUST still fail closed on BrokenUserPlugin!
        $otherOut = [];
        $otherCode = 0;
        exec(escapeshellarg(\PHP_BINARY) . ' ' . escapeshellarg($root . '/trial-run.php') . ' plugins.register ' . escapeshellarg('{}'), $otherOut, $otherCode);
        self::assertSame(1, $otherCode);
        self::assertStringContainsString('broken user plugin declaration', implode("\n", $otherOut));
    }

    public function testScopedTestInfersPluginPathFromBoundWorkspaceAndPluginArgWhileFailingClosedOtherwise(): void
    {
        $root = $this->root();
        $runner = new TrialRunner(bwrap: $this->fakeExecBwrap());
        [$registry] = $this->buildRegistry($root, $runner, withAuthoringPolicy: true);
        $ctx = new ToolContext(principal: 'test-seat', channel: 'cli', scopes: ['plugins.Alpha:write', 'plugins.config:write']);

        // Open a composable workspace bound to Alpha.
        $opened = $registry->call('make', ['what' => 'operation', 'plugin' => 'Alpha', 'name' => 'CreateItem', 'workspace' => 'new'], $ctx);
        self::assertTrue($opened->success, (string) $opened->error);
        $ws = (string) ($opened->data['workspace'] ?? '');
        self::assertMatchesRegularExpression(TrialRouter::WORKSPACE_PATTERN, $ws);

        // 1. Omitting `path` when passing bound `workspace` + `filter` infers `tests/Plugins/Alpha` and passes it to PHPUnit!
        $inferredWs = $registry->call('test', ['filter' => 'AlphaTest', 'workspace' => $ws], $ctx);
        self::assertTrue($inferredWs->success, (string) $inferredWs->error);
        self::assertSame('tests/Plugins/Alpha', $inferredWs->data['output']['received']['path'] ?? null);
        self::assertSame('AlphaTest', $inferredWs->data['output']['received']['filter'] ?? null);
        self::assertArrayNotHasKey('plugin', $inferredWs->data['output']['received'] ?? []);

        // 2. Omitting `path` when passing `plugin` + `filter` infers `tests/Plugins/Alpha`.
        $inferredPlugin = $registry->call('test', ['plugin' => 'Alpha', 'filter' => 'AlphaTest'], $ctx);
        self::assertTrue($inferredPlugin->success, (string) $inferredPlugin->error);
        self::assertSame('tests/Plugins/Alpha', $inferredPlugin->data['output']['received']['path'] ?? null);

        // 3. Negative controls: unscoped `filter` alone, foreign `plugin`, or cross-plugin `plugin` + `workspace` all fail closed.
        $unscoped = $registry->call('test', ['filter' => 'AlphaTest'], $ctx);
        self::assertFalse($unscoped->success);
        self::assertStringContainsString('Scoped test requires a path under tests/Plugins/<Plugin>.', (string) $unscoped->error);

        $foreign = $registry->call('test', ['plugin' => 'Beta', 'workspace' => $ws], $ctx);
        self::assertFalse($foreign->success);

        $disagree = $registry->call('test', ['path' => 'tests/Plugins/Alpha', 'plugin' => 'Beta', 'workspace' => $ws], $ctx);
        self::assertFalse($disagree->success);
        self::assertStringContainsString('disagree', (string) $disagree->error);
    }

    public function testEntitySeedTargetPluginAndCrossPluginWorkspaceRefusal(): void
    {
        $seedOp = new Operation(
            'entity:seed',
            'Seeds an entity',
            static fn (): array => ['ok' => true],
            mutating: true,
            effects: new EffectProfile(Mutation::Persistent, Externality::None, Reversibility::ManualRecovery, Authority::WriteAsUser, subject: Subject::Data),
        );
        self::assertSame('Athletes', TrialRouter::targetPlugin($seedOp, ['entity' => 'Athletes/Athlete']));
        self::assertSame('Athletes', TrialRouter::targetPlugin($seedOp, ['entity' => 'Athletes\\Athlete']));
        self::assertSame('Athletes', TrialRouter::targetPlugin($seedOp, ['entity' => 'App\\Plugins\\Athletes\\Entities\\Athlete']));
        self::assertSame('Athletes', TrialRouter::targetPlugin($seedOp, ['entity' => '\\App\\Plugins\\Athletes\\Entities\\Athlete']));
        self::assertSame('Athletes', TrialRouter::targetPlugin($seedOp, ['entity' => 'App/Plugins/Athletes/Entities/Athlete']));
        self::assertNull(TrialRouter::targetPlugin($seedOp, ['entity' => 'Athlete']), 'bare entity name must never guess a plugin');
        self::assertNull(TrialRouter::targetPlugin($seedOp, ['entity' => '../Evil/Athlete']));
        self::assertNull(TrialRouter::targetPlugin($seedOp, ['entity' => '']));
        self::assertNull(TrialRouter::targetPlugin($seedOp, ['entity' => 123]));

        $root = $this->root();
        $runner = new TrialRunner(bwrap: $this->fakeExecBwrap());
        [$registry, $router] = $this->buildRegistry($root, $runner, withAuthoringPolicy: true);
        $ctx = new ToolContext(principal: 'test-seat', channel: 'cli', scopes: ['plugins.Alpha:write', 'plugins.config:write', 'plugins:write']);

        $opened = $registry->call('make', ['what' => 'operation', 'plugin' => 'Alpha', 'name' => 'Op', 'workspace' => 'new'], $ctx);
        self::assertTrue($opened->success, (string) $opened->error);
        $ws = (string) $opened->data['workspace'];
        $openWs = $router->workspace($ws);
        self::assertNotNull($openWs);
        self::assertSame('Alpha', TrialRouter::boundPlugin($openWs));

        $cross = $registry->call('entity_seed', ['entity' => 'Beta/Item', 'rows' => [['name' => 'x']], 'workspace' => $ws], $ctx);
        self::assertFalse($cross->success);
        self::assertStringContainsString('bound to plugin «Alpha»', (string) $cross->error);

        $same = $registry->call('entity_seed', ['entity' => 'Alpha/Item', 'rows' => [['name' => 'x']], 'workspace' => $ws], $ctx);
        self::assertTrue($same->success, (string) $same->error);
        self::assertArrayNotHasKey('workspace', $same->data['output']['received'] ?? []);

        $bare = $registry->call('entity_seed', ['entity' => 'Item', 'rows' => [['name' => 'x']], 'workspace' => $ws], $ctx);
        self::assertTrue($bare->success, (string) $bare->error);
    }

    /**
     * @return array{0: TrialAwareRegistry, 1: TrialRouter, 2: object{count: int}}
     */
    private function buildRegistry(
        string $root,
        TrialRunner $runner,
        ?SessionStore $sessions = null,
        ?string $sessionId = null,
        bool $withAuthoringPolicy = false,
    ): array {
        $hostCalls = new class () {
            public int $count = 0;
        };
        $inner = new ToolRegistry(new NullLogger());
        if ($withAuthoringPolicy) {
            $inner->getPolicyGate()->setCallPolicy(new PluginAuthoringPolicy($root, $runner));
        }
        $mutating = new EffectProfile(mutation: Mutation::Persistent, externality: Externality::None, reversibility: Reversibility::Compensatable, authority: Authority::WriteAsUser, subject: Subject::Executable);
        $config = new EffectProfile(mutation: Mutation::Persistent, externality: Externality::None, reversibility: Reversibility::Compensatable, authority: Authority::WriteAsUser, subject: Subject::Configuration);

        $operations = [
            new Operation('make', 'Scaffolds a file', static fn (): array => ['ok' => true], mutating: true, effects: $mutating),
            new Operation('implement', 'Implements a file', static fn (): array => ['ok' => true], mutating: true, effects: $mutating),
            new Operation('edit', 'Edits a file', static fn (): array => ['ok' => true], mutating: true, effects: $mutating),
            new Operation('test', 'Runs PHPUnit', static fn (): array => ['ok' => true], mutating: true, effects: new EffectProfile(mutation: Mutation::Persistent, externality: Externality::SamePrincipal, reversibility: Reversibility::Compensatable, authority: Authority::WriteAsUser, subject: Subject::Executable)),
            new Operation('plugins.register', 'Registers a plugin', static fn (): array => ['ok' => true], mutating: true, effects: $config),
            new Operation('entity:seed', 'Seeds an entity', static fn (): array => ['ok' => true], mutating: true, scopes: ['plugins:write'], effects: new EffectProfile(mutation: Mutation::Persistent, externality: Externality::None, reversibility: Reversibility::ManualRecovery, authority: Authority::WriteAsUser, subject: Subject::Data)),
            new Operation('config:set', 'Sets config', static fn (): array => ['ok' => true], mutating: true, effects: $config),
        ];
        foreach ($operations as $op) {
            $toolName = \Milpa\Console\McpProjector::toolName($op->name);
            $inner->register(
                $toolName,
                $op->description,
                ['type' => 'object', 'properties' => ['plugin' => ['type' => 'string']]],
                static function (array $args) use ($hostCalls): array {
                    ++$hostCalls->count;

                    return ['host' => $args];
                },
                new \Milpa\ValueObjects\Tooling\ToolOptions(scopes: $op->scopes, mutating: true),
            );
        }

        $router = new TrialRouter($root, $runner, $this->composableRunnerScript(), confinedTesting: true);

        return [new TrialAwareRegistry($inner, $router, $operations, $sessions, $sessionId), $router, $hostCalls];
    }

    /** @param array<string, mixed> $args
     * @param array<string, mixed> $result
     */
    private function recordCall(SessionStore $sessions, string $sessionId, string $tool, array $args, array $result): void
    {
        $raw = json_encode($result, \JSON_THROW_ON_ERROR);
        $sessions->recordToolCall($sessionId, $tool, $args, $raw, true, true, \strlen($raw), false);
    }

    private function composableRunnerScript(): string
    {
        $path = sys_get_temp_dir() . '/composable-trial-runner-' . bin2hex(random_bytes(4)) . '.php';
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
if ($op === 'plugins.register') {
    @mkdir(__DIR__ . '/config', 0o777, true);
    file_put_contents(__DIR__ . '/config/plugins.php', "<?php return ['" . ($input['name'] ?? 'Alpha') . "'];\n");
    echo json_encode(['ok' => true, 'verified' => true, 'received' => $input]), "\n";
    exit(0);
}
if ($op === 'implement') {
    $plugin = (string) ($input['plugin'] ?? 'Alpha');
    $class = (string) ($input['class'] ?? 'Op');
    $dir = __DIR__ . "/src/Plugins/{$plugin}/Operations";
    @mkdir($dir, 0o777, true);
    file_put_contents("{$dir}/{$class}.php", (string) ($input['content'] ?? "<?php // implemented\n"));
    echo json_encode(['ok' => true, 'verified' => true, 'received' => $input]), "\n";
    exit(0);
}
if ($op === 'test') {
    echo json_encode(['ok' => true, 'passed' => true, 'received' => $input]), "\n";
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
        $path = sys_get_temp_dir() . '/fake-exec-bwrap-composable-' . bin2hex(random_bytes(4));
        file_put_contents($path, "#!/bin/sh\nwhile [ \"$1\" != \"--\" ] && [ $# -gt 0 ]; do shift; done\nshift\nexec \"$@\"\n");
        chmod($path, 0o755);
        $this->stubs[] = $path;

        return $path;
    }

    private function root(): string
    {
        $root = sys_get_temp_dir() . '/milpa-composable-trial-' . bin2hex(random_bytes(4));
        mkdir($root . '/src', 0o777, true);
        mkdir($root . '/config', 0o777, true);
        file_put_contents($root . '/src/A.php', "<?php // a\n");
        file_put_contents($root . '/config/plugins.php', "<?php return [];\n");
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
