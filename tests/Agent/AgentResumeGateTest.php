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
use Milpa\Agent\PendingQuestion;
use Milpa\Agent\Principal;
use Milpa\Agent\SessionStore;
use Milpa\AppRuntime\Agent\ConsentBridge;
use Milpa\AppRuntime\Agent\SessionToolGate;
use Milpa\AppRuntime\Agent\SubAgentSpawner;
use Milpa\AppRuntime\Agent\TrialWorkspace;
use Milpa\AppRuntime\Sequence\GovernedDoor;
use Milpa\AppRuntime\Tests\Fixtures\AgentHouse;
use Milpa\Runtime\Kernel;
use Milpa\ToolRuntime\ConfirmationTokenStore;
use Milpa\ToolRuntime\Contracts\ToolContext;
use Milpa\ToolRuntime\Gate\GatedToolCalls;
use Milpa\ToolRuntime\Gate\ToolCallRefused;
use Milpa\ToolRuntime\ToolRegistry;
use Milpa\ValueObjects\Tooling\ToolOptions;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * Pre-confirmation validation for `agent_resume` (ADR 0571 / getmilpa/framework#307):
 * invalid, workspace-shaped, waiting, or already-ended `sub_session` calls refuse immediately
 * without pausing for a human permission prompt or issuing a `confirm_token`.
 */
final class AgentResumeGateTest extends TestCase
{
    /** @var list<AgentHouse> */
    private array $houses = [];

    protected function tearDown(): void
    {
        foreach ($this->houses as $house) {
            $house->demolish();
        }
    }

    public function testInvalidWorkspaceWaitingAndEndedSubSessionsRefuseBeforePermissionOrConfirmToken(): void
    {
        $house = $this->house();

        // Waiting child with a live non-empty open trial.
        $house->sessions->start('camino.sub-wait', 'Build Blog', AutonomyMode::Auto, parentId: 'camino');
        $waitTrial = $this->openTrial($house->root, 'w1111111111111111', ['src/Plugins/Blog/Blog.php' => "<?php\n"]);
        $this->recordTrialRun($house->sessions, 'camino.sub-wait', $waitTrial->id);
        $house->sessions->ask('camino.sub-wait', new PendingQuestion('perm:promote', 'Promote Blog?', ['yes', 'no']));

        // Ended child with a live non-empty open trial.
        $house->sessions->start('camino.sub-done', 'Build Shop', AutonomyMode::Auto, parentId: 'camino');
        $doneTrial = $this->openTrial($house->root, 'w2222222222222222', ['src/Plugins/Shop/Shop.php' => "<?php\n"]);
        $this->recordTrialRun($house->sessions, 'camino.sub-done', $doneTrial->id);
        $house->sessions->end('camino.sub-done', 'delivered its report');

        // Unrelated session (not a direct child of camino).
        $house->sessions->start('other.sub-1', 'Other work', AutonomyMode::Auto, parentId: 'other');

        $cases = [
            'missing' => [[], ['sub_session']],
            'empty' => [['sub_session' => '   '], ['sub_session']],
            'workspace-id' => [['sub_session' => 'w1111111111111111'], ['trial workspace ID', 'sandbox:promote', 'sandbox:discard', 'agent_spawn']],
            'unknown' => [['sub_session' => 'camino.sub-missing'], ['no es un sub-agente de esta sesión']],
            'non-child' => [['sub_session' => 'other.sub-1'], ['no es un sub-agente de esta sesión']],
            'waiting' => [['sub_session' => 'camino.sub-wait'], ['Promote Blog?', 'A person has to answer that question', 'w1111111111111111', 'src/Plugins/Blog/Blog.php']],
            'ended' => [['sub_session' => 'camino.sub-done'], ['ya terminó', 'delivered its report', 'w2222222222222222', 'src/Plugins/Shop/Shop.php']],
        ];

        $tokensProp = new \ReflectionProperty(ConfirmationTokenStore::class, 'tokens');
        foreach (['before-grant' => false, 'after-grant' => true] as $stage => $granted) {
            if ($granted) {
                $house->sessions->grant('camino', 'agent_resume');
            }
            [$bridge, $gate, $registry, $ran] = $this->wiredBridge($house);

            foreach ($cases as $label => [$args, $expectedSubstrings]) {
                try {
                    $bridge->callTool('agent_resume', $args);
                    self::fail("{$stage}/{$label}: expected foreknown refusal before permission/confirmation");
                } catch (ToolCallRefused $refused) {
                    self::assertTrue($refused->optionRemoved, "{$stage}/{$label}: foreknown refusal returns to the model without ending the leg");
                    self::assertTrue($gate->refusalWasForeknown('agent_resume'), "{$stage}/{$label}: marked as foreknown refusal");
                    self::assertStringNotContainsString('confirm_token', $refused->getMessage(), "{$stage}/{$label}: never emits a confirm_token");
                    foreach ($expectedSubstrings as $needle) {
                        self::assertStringContainsString($needle, $refused->getMessage(), "{$stage}/{$label}: missing expected guidance '{$needle}'");
                    }
                    self::assertNull($house->sessions->load('camino')?->question, "{$stage}/{$label}: must never ask a human permission prompt");
                    self::assertSame([], $tokensProp->getValue($registry->getConfirmationStore()), "{$stage}/{$label}: must never issue a confirm_token");
                }
            }

            self::assertSame(0, $ran['count'], "{$stage}: handler must never execute on foreknown refusals");
        }
    }

    public function testGenuineResumableDirectChildStillReachesConfirmationAndResumesCleanly(): void
    {
        $house = $this->house();
        $house->sessions->start('camino.sub-ok', 'Build Blog', AutonomyMode::Auto, parentId: 'camino');
        $house->sessions->recordTurn('camino.sub-ok', 'user', 'Build Blog');
        $house->sessions->ask('camino.sub-ok', new PendingQuestion('perm:make', 'Allow make?', ['yes', 'no']));
        $house->sessions->answer('camino.sub-ok', 'perm:make', 'yes', new Principal('cli:owner'), 'owner');

        $gate = $this->gate($house);
        $refusal = $gate->refuse('agent_resume', ['sub_session' => 'camino.sub-ok']);
        self::assertNotNull($refusal);
        self::assertFalse($gate->refusalWasForeknown('agent_resume'), 'resumable child is not foreknown-refused');
        self::assertSame('perm:agent_resume', $house->sessions->load('camino')?->question?->id);

        // Once answered and granted, gate admits the call and SubAgentSpawner::resume() executes cleanly.
        $house->sessions->answer('camino', 'perm:agent_resume', 'yes', new Principal('cli:owner'), 'owner');
        $house->sessions->grant('camino', 'agent_resume');
        $gateAfterGrant = $this->gate($house);
        self::assertNull($gateAfterGrant->refuse('agent_resume', ['sub_session' => 'camino.sub-ok']));

        $spawner = new SubAgentSpawner(
            $house->sessions,
            'camino',
            static fn (string $brief, string $childId, array $history): array => [
                'answer' => 'resumed with ' . \count($history) . ' turns',
                'steps' => 1,
            ],
            root: $house->root,
        );
        $resumed = $spawner->resume(['sub_session' => 'camino.sub-ok']);
        self::assertTrue($resumed['ok']);
        self::assertStringContainsString('resumed with', (string) ($resumed['report'] ?? ''));
    }

    public function testDirectResumeGivesWorkspaceHintAndAttachesOpenTrialsOnEndedChild(): void
    {
        $house = $this->house();
        $house->sessions->start('camino.sub-ended', 'Build Blog', AutonomyMode::Auto, parentId: 'camino');
        $ws = $this->openTrial($house->root, 'w3333333333333333', ['src/Plugins/Blog/Blog.php' => "<?php\n"]);
        $this->recordTrialRun($house->sessions, 'camino.sub-ended', $ws->id);
        $house->sessions->end('camino.sub-ended', 'budget exhausted');

        $spawner = new SubAgentSpawner(
            $house->sessions,
            'camino',
            static fn (): array => self::fail('runner must not run'),
            root: $house->root,
        );

        $workspaceId = $spawner->resume(['sub_session' => 'w3333333333333333']);
        self::assertFalse($workspaceId['ok']);
        self::assertStringContainsString('trial workspace ID', (string) ($workspaceId['error'] ?? ''));
        self::assertStringContainsString('sandbox:promote', (string) ($workspaceId['error'] ?? ''));
        self::assertStringContainsString('sandbox:discard', (string) ($workspaceId['error'] ?? ''));

        $ended = $spawner->resume(['sub_session' => 'camino.sub-ended']);
        self::assertFalse($ended['ok']);
        self::assertStringContainsString('ya terminó: budget exhausted', (string) ($ended['error'] ?? ''));
        self::assertSame('camino.sub-ended', $ended['sub_session'] ?? null);
        self::assertSame([[
            'workspace' => $ws->id,
            'files' => ['src/Plugins/Blog/Blog.php'],
        ]], $ended['trials'] ?? null);
    }

    public function testGovernedDoorAlsoRefusesEndedChildWithOpenTrialsBeforeAsking(): void
    {
        $house = $this->house();
        $house->sessions->start('camino.sub-seq', 'Build Blog', AutonomyMode::Auto, parentId: 'camino');
        $ws = $this->openTrial($house->root, 'w4444444444444444', ['src/Plugins/Blog/Seq.php' => "<?php\n"]);
        $this->recordTrialRun($house->sessions, 'camino.sub-seq', $ws->id);
        $house->sessions->end('camino.sub-seq', 'finished');

        $session = $house->sessions->load('camino');
        $kernel = $house->container->get(Kernel::class);
        self::assertNotNull($session);
        self::assertInstanceOf(Kernel::class, $kernel);

        $door = GovernedDoor::open($kernel, $house->root, $house->sessions, $session, 'continue');
        $gate = (new \ReflectionProperty(GatedToolCalls::class, 'gate'))->getValue($door);
        self::assertInstanceOf(SessionToolGate::class, $gate);

        $refusal = $gate->refuse('agent_resume', ['sub_session' => 'camino.sub-seq']);
        self::assertNotNull($refusal);
        self::assertTrue($gate->refusalWasForeknown('agent_resume'));
        self::assertStringContainsString('w4444444444444444', $refusal);
        self::assertStringContainsString('src/Plugins/Blog/Seq.php', $refusal);
        self::assertNull($house->sessions->load('camino')?->question);
    }

    private function house(): AgentHouse
    {
        $house = $this->houses[] = new AgentHouse();
        $house->sessions->start('camino', 'Coordinate plugin work.', AutonomyMode::Ask);

        return $house;
    }

    private function gate(AgentHouse $house): SessionToolGate
    {
        $session = $house->sessions->load('camino');
        $kernel = $house->container->get(Kernel::class);
        self::assertNotNull($session);
        self::assertInstanceOf(Kernel::class, $kernel);

        return $house->parts()->gates()->gate($house->sessions, $kernel, $session, 'continue', []);
    }

    /**
     * @return array{0: ConsentBridge, 1: SessionToolGate, 2: ToolRegistry, 3: array{count: int}}
     */
    private function wiredBridge(AgentHouse $house): array
    {
        $ran = ['count' => 0];
        $registry = new ToolRegistry(new NullLogger());
        $registry->register(
            'agent_resume',
            'Resume a paused sub-agent.',
            ['type' => 'object'],
            static function () use (&$ran): array {
                ++$ran['count'];

                return ['ok' => true];
            },
            new ToolOptions(requiresConfirmation: true),
        );
        $gate = $this->gate($house);
        $bridge = new ConsentBridge(
            $registry,
            gate: $gate,
            recorder: $gate,
            authority: new ToolContext(principal: 'local-owner', channel: 'cli', scopes: ['*']),
        );

        return [$bridge, $gate, $registry, $ran];
    }

    /** @param array<string, string> $files */
    private function openTrial(string $root, string $id, array $files): TrialWorkspace
    {
        $ws = TrialWorkspace::materialize($root, $id, \dirname(__DIR__) . '/Fixtures/trial-stub-runner.php');
        foreach ($files as $rel => $bytes) {
            @mkdir(\dirname($ws->copy . '/' . $rel), 0o777, true);
            file_put_contents($ws->copy . '/' . $rel, $bytes);
        }

        return $ws;
    }

    private function recordTrialRun(SessionStore $sessions, string $sessionId, string $workspace): void
    {
        $sessions->recordTrialRun($sessionId, [
            'workspace' => $workspace,
            'operation' => 'make',
            'arguments_digest' => str_repeat('a', 64),
            'bounds' => TrialWorkspace::BOUNDS,
            'exit' => 0,
            'report' => [],
            'output_digest' => str_repeat('b', 64),
        ]);
    }
}
