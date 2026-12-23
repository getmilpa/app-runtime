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
use Milpa\AppRuntime\Agent\PluginAuthoringPolicy;
use Milpa\AppRuntime\Agent\SessionToolGate;
use Milpa\AppRuntime\Agent\TrialAwareRegistry;
use Milpa\AppRuntime\Agent\TrialRouter;
use Milpa\AppRuntime\Agent\TrialRunner;
use Milpa\AppRuntime\Agent\TrialWorkspace;
use Milpa\Command\Effect\Authority;
use Milpa\Command\Effect\EffectProfile;
use Milpa\Command\Effect\Externality;
use Milpa\Command\Effect\Mutation;
use Milpa\Command\Effect\Reversibility;
use Milpa\Command\Effect\Subject;
use Milpa\Command\Operation;
use Milpa\EventStore\InMemoryEventStore;
use Milpa\ToolRuntime\Contracts\ToolContext;
use Milpa\ToolRuntime\ToolRegistry;
use Milpa\ValueObjects\Tooling\ToolOptions;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * Fail-closed open-trial guard when `make` omits `workspace` in an active session (greenhouse evidence/1317).
 *
 * In 1317 R4 omitted `workspace` on 13 `make` calls (9 in a row) while open trials for `Rental`
 * already existed, producing 12 distinct workspace IDs (11 successes, 2 failures; 9 surviving among
 * 18 open copies in `var/trials/`). Refusing fail-closed with the open workspace ID stops
 * fragmentation while preserving standalone calls (0 open trials), explicit `workspace="new"`,
 * explicit `workspace="<id>"`, different plugins, failed/empty trials, stale/promoted/discarded
 * trials, cross-session isolation, and sessionless callers.
 */
final class OpenPluginTrialGuardTest extends TestCase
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

    public function testMakeOmittingWorkspaceFailsClosedWhenOpenTrialForSamePluginExistsWithoutAuthoringJson(): void
    {
        $root = $this->root();
        [$registry, , $hostCalls] = $this->buildRegistry($root);

        // 1. First standalone `make` with 0 open trials succeeds cleanly.
        $first = $registry->call('make', ['what' => 'service', 'plugin' => 'Rental', 'name' => 'RentalStore']);
        self::assertTrue($first->success, (string) $first->error);
        $ws = (string) ($first->data['workspace'] ?? '');
        self::assertMatchesRegularExpression(TrialRouter::WORKSPACE_PATTERN, $ws);
        self::assertFileDoesNotExist($root . '/var/trials/' . $ws . '/authoring.json', 'matches real full-privilege resident seat');
        self::assertCount(1, TrialWorkspace::ids($root));

        // 2. Second `make` for the SAME plugin omitting `workspace` MUST fail closed and materialize 0 new trials!
        $omitted = $registry->call('make', ['what' => 'operation', 'plugin' => 'Rental', 'name' => 'BookReservation']);
        self::assertFalse($omitted->success, 'omitting workspace while an open trial for Rental exists must fail closed');
        self::assertStringContainsString('Rental', (string) $omitted->error);
        self::assertStringContainsString($ws, (string) $omitted->error);
        self::assertStringContainsString('workspace="new"', (string) $omitted->error);
        self::assertStringContainsString('Nothing ran.', (string) $omitted->error);
        self::assertSame([$ws], TrialWorkspace::ids($root), 'refusal must materialize zero new trial copies');

        // 3. Passing the open workspace id reuses it with 0 new copies.
        $reused = $registry->call('make', ['what' => 'operation', 'plugin' => 'Rental', 'name' => 'BookReservation', 'workspace' => $ws]);
        self::assertTrue($reused->success, (string) $reused->error);
        self::assertSame($ws, $reused->data['workspace']);
        self::assertSame([$ws], TrialWorkspace::ids($root));

        // 4. Passing explicit workspace="new" is still allowed when the caller genuinely wants a separate trial.
        $explicitNew = $registry->call('make', ['what' => 'operation', 'plugin' => 'Rental', 'name' => 'CancelReservation', 'workspace' => 'new']);
        self::assertTrue($explicitNew->success, (string) $explicitNew->error);
        $ws2 = (string) ($explicitNew->data['workspace'] ?? '');
        self::assertNotSame($ws, $ws2);
        self::assertCount(2, TrialWorkspace::ids($root));

        // 5. Omitting `workspace` for a DIFFERENT plugin (`Billing`) is unaffected and succeeds cleanly.
        $otherPlugin = $registry->call('make', ['what' => 'service', 'plugin' => 'Billing', 'name' => 'Ledger']);
        self::assertTrue($otherPlugin->success, (string) $otherPlugin->error);
        self::assertCount(3, TrialWorkspace::ids($root));

        self::assertSame(0, $hostCalls->count);
    }

    public function testMakeOmittingWorkspaceFailsClosedViaAuthoringJsonAndClearsOnDiscardCollapseOrStale(): void
    {
        $root = $this->root();
        [$registry, $router, $hostCalls] = $this->buildRegistry($root, withAuthoringPolicy: true);
        $ctx = new ToolContext(principal: 'test-seat', channel: 'cli', scopes: ['plugins.Rental:write', 'plugins.config:write']);

        // Open a trial bound via authoring.json.
        $opened = $registry->call('make', ['what' => 'operation', 'plugin' => 'Rental', 'name' => 'OpOne', 'workspace' => 'new'], $ctx);
        self::assertTrue($opened->success, (string) $opened->error);
        $ws = (string) ($opened->data['workspace'] ?? '');
        self::assertSame('Rental', TrialRouter::boundPlugin($router->workspace($ws)));

        // Omitting workspace fails closed.
        $blocked = $registry->call('make', ['what' => 'operation', 'plugin' => 'Rental', 'name' => 'OpTwo'], $ctx);
        self::assertFalse($blocked->success);
        self::assertStringContainsString($ws, (string) $blocked->error);

        // Once the open trial becomes stale (host changed), omitting workspace succeeds cleanly.
        file_put_contents($root . '/src/A.php', "<?php // host moved on\n");
        $afterStale = $registry->call('make', ['what' => 'operation', 'plugin' => 'Rental', 'name' => 'OpTwo'], $ctx);
        self::assertTrue($afterStale->success, (string) $afterStale->error);
        $wsFresh = (string) ($afterStale->data['workspace'] ?? '');
        self::assertNotSame($ws, $wsFresh);

        // Once collapsed (promoted) or discarded, omitting workspace succeeds cleanly again.
        $router->workspace($wsFresh)?->collapse();
        $afterCollapse = $registry->call('make', ['what' => 'operation', 'plugin' => 'Rental', 'name' => 'OpThree'], $ctx);
        self::assertTrue($afterCollapse->success, (string) $afterCollapse->error);
        $wsThird = (string) ($afterCollapse->data['workspace'] ?? '');

        $router->workspace($wsThird)?->discard();
        $afterDiscard = $registry->call('make', ['what' => 'operation', 'plugin' => 'Rental', 'name' => 'OpFour'], $ctx);
        self::assertTrue($afterDiscard->success, (string) $afterDiscard->error);

        self::assertSame(0, $hostCalls->count);
    }

    public function testSessionToolGateReturnsForeknownRefusalWithoutEndingLegWhenMakeOmitsWorkspace(): void
    {
        $root = $this->root();
        [$registry, $router, , $makeOp, $sessions] = $this->buildRegistry($root);

        $first = $registry->call('make', ['what' => 'service', 'plugin' => 'Rental', 'name' => 'RentalStore']);
        self::assertTrue($first->success, (string) $first->error);
        $ws = (string) ($first->data['workspace'] ?? '');

        $session = $sessions->load('s-guard');
        self::assertNotNull($session);

        $gate = new SessionToolGate($sessions, $session, [$makeOp], petition: 'build Rental', trialRouter: $router, houseRoot: $root);
        $refusal = $gate->refuse('make', ['what' => 'operation', 'plugin' => 'Rental', 'name' => 'BookReservation']);

        self::assertNotNull($refusal);
        self::assertStringContainsString($ws, $refusal);
        self::assertTrue($gate->refusalWasForeknown('make'), 'refusal must stay foreknown so the model corrects workspace on the next step without terminating the leg');
    }

    public function testGuardIgnoresFailedEmptyOtherSessionSessionlessAndCorruptTrials(): void
    {
        $root = $this->root();
        $sessions = new SessionStore(new InMemoryEventStore());
        $sessions->start('s-guard', 'build Rental', AutonomyMode::Auto);
        $sessions->start('s-other', 'other session', AutonomyMode::Auto);

        [$registry, $router, $hostCalls, $makeOp] = $this->buildRegistry($root, sessions: $sessions, sessionId: 's-guard');

        // 1. Failed trial (`exit !== 0`) in THIS session does not block subsequent `make`.
        $failed = $registry->call('make', ['what' => 'operation', 'plugin' => 'Rental', 'name' => 'Broken', 'fail' => true]);
        self::assertFalse($failed->success);

        // 2. Empty no-op trial (`exit === 0`, diff === []) in THIS session does not block subsequent `make`.
        $empty = $registry->call('make', ['what' => 'operation', 'plugin' => 'Rental', 'name' => 'Noop', 'empty' => true]);
        self::assertTrue($empty->success, (string) $empty->error);

        // 3. Another session's open trial for `Rental` does NOT block `s-guard` (cross-session isolation).
        [$otherRegistry] = $this->buildRegistry($root, sessions: $sessions, sessionId: 's-other', router: $router);
        $otherSessionTrial = $otherRegistry->call('make', ['what' => 'service', 'plugin' => 'Rental', 'name' => 'OtherStore']);
        self::assertTrue($otherSessionTrial->success, (string) $otherSessionTrial->error);

        // 4. Corrupt manifest recorded in `s-guard` is skipped safely without crashing.
        $sessions->recordTrialRun('s-guard', [
            'workspace' => 'wdeadbeef00000001',
            'operation' => 'make',
            'arguments_digest' => 'x',
            'bounds' => [],
            'exit' => 0,
            'report' => [],
            'output_digest' => 'y',
        ]);
        mkdir($root . '/var/trials/wdeadbeef00000001/copy', 0o777, true);
        file_put_contents($root . '/var/trials/wdeadbeef00000001/manifest.json', '{not-json');

        // `s-guard` still succeeds on its first real `make` omitting `workspace`.
        $allowed = $registry->call('make', ['what' => 'service', 'plugin' => 'Rental', 'name' => 'RealStore']);
        self::assertTrue($allowed->success, (string) $allowed->error);
        $ws = (string) ($allowed->data['workspace'] ?? '');
        self::assertNotSame('', $ws);

        // 5. Sessionless caller on the same router/root is unaffected.
        [$sessionlessRegistry] = $this->buildRegistry($root, sessions: null, sessionId: null, router: $router);
        $sessionless = $sessionlessRegistry->call('make', ['what' => 'operation', 'plugin' => 'Rental', 'name' => 'Standalone']);
        self::assertTrue($sessionless->success, (string) $sessionless->error);

        // Control: `s-guard` itself IS now blocked because `$ws` succeeded with a real Rental diff.
        $blocked = $registry->call('make', ['what' => 'operation', 'plugin' => 'Rental', 'name' => 'SecondOp']);
        self::assertFalse($blocked->success);
        self::assertStringContainsString($ws, (string) $blocked->error);

        self::assertSame(0, $hostCalls->count);
    }

    /**
     * @return array{0: TrialAwareRegistry, 1: TrialRouter, 2: object{count: int}, 3: Operation, 4: SessionStore}
     */
    private function buildRegistry(
        string $root,
        bool $withAuthoringPolicy = false,
        ?SessionStore $sessions = null,
        ?string $sessionId = 's-guard',
        ?TrialRouter $router = null,
    ): array {
        $hostCalls = new class () {
            public int $count = 0;
        };
        if ($sessions === null && $sessionId !== null) {
            $sessions = new SessionStore(new InMemoryEventStore());
            $sessions->start($sessionId, 'build Rental', AutonomyMode::Auto);
        }

        $runner = new TrialRunner(bwrap: $this->fakeExecBwrap());
        $inner = new ToolRegistry(new NullLogger());
        if ($withAuthoringPolicy) {
            $inner->getPolicyGate()->setCallPolicy(new PluginAuthoringPolicy($root, $runner));
        }

        $makeOp = new Operation(
            name: 'make',
            description: 'Scaffolds a file',
            handler: static fn (): array => ['ok' => true],
            mutating: true,
            effects: new EffectProfile(
                mutation: Mutation::Persistent,
                externality: Externality::None,
                reversibility: Reversibility::Compensatable,
                authority: Authority::WriteAsUser,
                subject: Subject::Executable,
            ),
        );

        $inner->register(
            'make',
            $makeOp->description,
            [
                'type' => 'object',
                'properties' => [
                    'what' => ['type' => 'string'],
                    'plugin' => ['type' => 'string'],
                    'name' => ['type' => 'string'],
                    'fail' => ['type' => 'boolean'],
                    'empty' => ['type' => 'boolean'],
                ],
            ],
            static function (array $args) use ($hostCalls): array {
                ++$hostCalls->count;

                return ['host' => $args];
            },
            new ToolOptions(mutating: true),
        );

        $router ??= new TrialRouter($root, $runner, $this->runnerScript(), confinedTesting: true);

        return [
            new TrialAwareRegistry($inner, $router, [$makeOp], $sessions, $sessionId),
            $router,
            $hostCalls,
            $makeOp,
            $sessions ?? new SessionStore(new InMemoryEventStore()),
        ];
    }

    private function runnerScript(): string
    {
        $path = sys_get_temp_dir() . '/open-trial-guard-runner-' . bin2hex(random_bytes(4)) . '.php';
        $script = <<<'PHP'
<?php
declare(strict_types=1);
chdir(__DIR__);
$input = json_decode($argv[2] ?? '{}', true) ?: [];
if (($input['fail'] ?? false) === true) {
    fwrite(STDERR, "simulated failure\n");
    exit(1);
}
if (($input['empty'] ?? false) === true) {
    echo json_encode(['ok' => true, 'verified' => true, 'empty' => true]), "\n";
    exit(0);
}
$plugin = (string) ($input['plugin'] ?? 'Rental');
$name = (string) ($input['name'] ?? 'Item');
$dir = __DIR__ . "/src/Plugins/{$plugin}/Operations";
@mkdir($dir, 0o777, true);
file_put_contents("{$dir}/{$name}.php", "<?php\n// scaffold {$name}\n");
echo json_encode(['ok' => true, 'verified' => true, 'received' => $input]), "\n";
PHP;
        file_put_contents($path, $script);
        $this->stubs[] = $path;

        return $path;
    }

    private function fakeExecBwrap(): string
    {
        $path = sys_get_temp_dir() . '/fake-exec-bwrap-guard-' . bin2hex(random_bytes(4));
        file_put_contents($path, "#!/bin/sh\nwhile [ \"$1\" != \"--\" ] && [ $# -gt 0 ]; do shift; done\nshift\nexec \"$@\"\n");
        chmod($path, 0o755);
        $this->stubs[] = $path;

        return $path;
    }

    private function root(): string
    {
        $root = sys_get_temp_dir() . '/milpa-open-trial-guard-' . bin2hex(random_bytes(4));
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
