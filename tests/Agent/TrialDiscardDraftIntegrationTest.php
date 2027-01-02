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
use Milpa\Agent\SessionStore;
use Milpa\AppRuntime\Agent\SterileLoopGuard;
use Milpa\AppRuntime\Agent\TrialAwareRegistry;
use Milpa\AppRuntime\Agent\TrialRouter;
use Milpa\AppRuntime\Agent\TrialRunner;
use Milpa\AppRuntime\Operations\TrialOperations;
use Milpa\AppRuntime\Tests\Fixtures\TinyHouse;
use Milpa\Command\Effect\Authority;
use Milpa\Command\Effect\EffectProfile;
use Milpa\Command\Effect\Externality;
use Milpa\Command\Effect\Mutation;
use Milpa\Command\Effect\Reversibility;
use Milpa\Command\Effect\Subject;
use Milpa\Command\Operation;
use Milpa\Container\DIContainer;
use Milpa\EventStore\InMemoryEventStore;
use Milpa\ToolRuntime\ToolRegistry;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * End-to-end integration of `implement mode=discard` through TrialAwareRegistry, TrialRunner,
 * MultipartTrialContinuation, SterileLoopGuard, and TrialOperations promotion for both
 * trial-created and host-owned `.milpa-part` siblings.
 */
final class TrialDiscardDraftIntegrationTest extends TestCase
{
    private const PROBE_FILE = 'src/Plugins/Carts/Services/PriceService.php';
    private const OTHER_FILE = 'src/Plugins/Carts/Services/PanelDataProvider.php';
    private const PROBE_SOURCE = "<?php\ndeclare(strict_types=1);\nnamespace App\\Plugins\\Carts\\Services;\nclass PriceService {}\n";
    private const OTHER_SOURCE = "<?php\ndeclare(strict_types=1);\nnamespace App\\Plugins\\Carts\\Services;\nclass PanelDataProvider {}\n";
    private const OTHER_LIVE = "<?php\ndeclare(strict_types=1);\nnamespace App\\Plugins\\Carts\\Services;\nfinal class PanelDataProvider { public function rows(): array { return []; } }\n";

    private string $root = '';

    protected function setUp(): void
    {
        $this->root = TinyHouse::create('Carts');
        mkdir($this->root . '/src/Plugins/Carts/Services', 0o777, true);
        file_put_contents($this->root . '/' . self::PROBE_FILE, self::PROBE_SOURCE);
        file_put_contents($this->root . '/' . self::OTHER_FILE, self::OTHER_SOURCE);
        file_put_contents($this->root . '/launch', <<<'SH'
#!/bin/sh
while [ "$1" != "--" ] && [ $# -gt 0 ]; do shift; done
shift
exec "$@"
SH);
        chmod($this->root . '/launch', 0o700);
        file_put_contents($this->root . '/child.php', <<<'PHP'
<?php
declare(strict_types=1);
chdir(__DIR__);
[, $op, $json] = $argv;
$input = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
$class = (string) ($input['class'] ?? '');
$short = basename(strtr($class, '\\', '/'));
$file = "src/Plugins/Carts/Services/{$short}.php";
$part = $file . '.milpa-part';
$mode = $input['mode'] ?? null;
if ($mode === 'start') {
    $bytes = (string) ($input['content'] ?? '');
    file_put_contents($part, $bytes);
    $out = ['ok' => true, 'file' => $file, 'staging' => $part, 'sha256' => hash('sha256', $bytes), 'staged' => true, 'verified' => false, 'phase' => 'start', 'max_inline_bytes' => 32768, 'partial' => 'Draft only.'];
} elseif ($mode === 'discard') {
    $before = is_file($part) ? hash_file('sha256', $part) : null;
    if ($before === null) {
        $out = ['ok' => false, 'error' => 'no staged draft'];
    } else {
        unlink($part);
        $out = ['ok' => true, 'file' => $file, 'staging' => $part, 'before_sha256' => $before, 'staged' => false, 'discarded' => true, 'verified' => false, 'phase' => 'discard'];
    }
} else {
    $bytes = (string) ($input['content'] ?? '');
    file_put_contents($file, $bytes);
    $out = ['ok' => true, 'file' => $file, 'class' => 'App\\Plugins\\Carts\\Services\\' . $short, 'verified' => 'syntax, strict_types, class, namespace'];
}
echo json_encode($out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), "\n";
exit($out['ok'] ? 0 : 1);
PHP);
    }

    protected function tearDown(): void
    {
        if ($this->root !== '') {
            TinyHouse::remove($this->root);
        }
    }

    public function testTrialCreatedDraftDiscardClearsMultipartOfferAndUnblocksOtherClassAndPromotion(): void
    {
        [$door, $router] = $this->registry();

        // 1. Start a draft (opens standalone handoff narrowed to sandbox_promote if uncomposed, or composable via start).
        $started = $door->call('implement', ['plugin' => 'Carts', 'class' => 'PriceService', 'mode' => 'start', 'content' => '<?php // broken']);
        self::assertTrue($started->success, (string) $started->error);
        $ws = (string) $started->data['workspace'];
        self::assertSame('active_standalone_part', $started->data['staging_state']);
        self::assertContains('discard', array_column(array_column($started->data['allowed_next'], 'args'), 'mode'));

        // SterileLoopGuard recognizes mode=discard as a workspace mutation that clears prior blocked-call counters.
        $guard = new SterileLoopGuard();
        $blockedArgs = ['plugin' => 'Carts', 'class' => 'PriceService', 'content' => self::PROBE_SOURCE, 'workspace' => $ws];
        $guard->anota('implement', $blockedArgs, '{"ok":false,"error":"An active staged draft already exists"}', false);
        $guard->anota('implement', $blockedArgs, '{"ok":false,"error":"An active staged draft already exists"}', false);
        self::assertNotNull($guard->motivoParaNoRepetir('implement', $blockedArgs));
        self::assertTrue(SterileLoopGuard::mutatesWorkspace('implement', ['mode' => 'discard', 'workspace' => $ws]));

        // 2. Discard the trial-created draft inside the same workspace.
        $discarded = $door->call('implement', ['plugin' => 'Carts', 'class' => 'PriceService', 'mode' => 'discard', 'workspace' => $ws]);
        self::assertTrue($discarded->success, (string) $discarded->error);
        self::assertSame('clean_ready', $discarded->data['staging_state']);
        self::assertSame([self::PROBE_FILE . '.milpa-part' => 'reverted'], $discarded->data['changed']);
        self::assertArrayNotHasKey('to_apply', $discarded->data, 'empty diff after discard offers no promote yet');

        $guard->anota('implement', ['plugin' => 'Carts', 'class' => 'PriceService', 'mode' => 'discard', 'workspace' => $ws], json_encode($discarded->data, \JSON_THROW_ON_ERROR), true);
        self::assertNull($guard->motivoParaNoRepetir('implement', $blockedArgs), 'succeeding mode=discard invalidates prior blocked failures in the same workspace');

        // Multipart continuation offer is clear so all tools remain offered.
        $offered = array_column($door->getToolSummaries(), 'name');
        self::assertContains('implement', $offered);

        // 3. Implement another class (PanelDataProvider) in the SAME workspace and promote cleanly!
        $implemented = $door->call('implement', ['plugin' => 'Carts', 'class' => 'PanelDataProvider', 'content' => self::OTHER_LIVE, 'workspace' => $ws]);
        self::assertTrue($implemented->success, (string) $implemented->error);
        self::assertSame('clean_ready', $implemented->data['staging_state']);
        self::assertSame($ws, $implemented->data['to_apply']['arguments']['workspace'] ?? null);

        $promoted = $this->promote($ws);
        self::assertTrue($promoted['ok'] ?? false, (string) json_encode($promoted));
        self::assertSame(self::OTHER_LIVE, file_get_contents($this->root . '/' . self::OTHER_FILE));
        self::assertSame(self::PROBE_SOURCE, file_get_contents($this->root . '/' . self::PROBE_FILE));
        self::assertFileDoesNotExist($this->root . '/' . self::PROBE_FILE . '.milpa-part');
        self::assertNull($router->workspace($ws));
    }

    public function testHostOwnedDraftDiscardTransitionsToCleanedAndRemovesHostPartOnPromote(): void
    {
        file_put_contents($this->root . '/' . self::PROBE_FILE . '.milpa-part', '<?php // host draft');
        [$door] = $this->registry();

        $discarded = $door->call('implement', ['plugin' => 'Carts', 'class' => 'PriceService', 'mode' => 'discard', 'workspace' => 'new']);
        self::assertTrue($discarded->success, (string) $discarded->error);
        $ws = (string) $discarded->data['workspace'];
        self::assertSame('cleaned', $discarded->data['staging_state']);
        self::assertSame([self::PROBE_FILE . '.milpa-part' => 'deleted'], $discarded->data['changed']);
        self::assertSame($ws, $discarded->data['to_apply']['arguments']['workspace'] ?? null);
        self::assertFileExists($this->root . '/' . self::PROBE_FILE . '.milpa-part', 'host part stays until promote');

        $promoted = $this->promote($ws);
        self::assertTrue($promoted['ok'] ?? false, (string) json_encode($promoted));
        self::assertFileDoesNotExist($this->root . '/' . self::PROBE_FILE . '.milpa-part');
        self::assertSame(self::PROBE_SOURCE, file_get_contents($this->root . '/' . self::PROBE_FILE));
    }

    public function testDiscardWithoutExistingDraftIsRefusedBeforeStartingChild(): void
    {
        [$door] = $this->registry();

        $refused = $door->call('implement', ['plugin' => 'Carts', 'class' => 'PriceService', 'mode' => 'discard', 'workspace' => 'new']);
        self::assertFalse($refused->success);
        self::assertSame('clean_ready', $refused->data['staging_state'] ?? null);
        self::assertArrayNotHasKey('trial', $refused->meta);
    }

    /** @return array{0: TrialAwareRegistry, 1: TrialRouter} */
    private function registry(): array
    {
        $sessions = new SessionStore(new InMemoryEventStore());
        $sessions->start('s-1', 'discard draft', AutonomyMode::Auto);
        $router = new TrialRouter($this->root, new TrialRunner(bwrap: $this->root . '/launch'), $this->root . '/child.php');
        $inner = new ToolRegistry(new NullLogger());
        $op = new Operation('implement', 'Implement', static fn (): array => [], mutating: true, effects: new EffectProfile(
            Mutation::Persistent,
            Externality::None,
            Reversibility::Compensatable,
            Authority::WriteAsUser,
            subject: Subject::Executable,
        ));
        $inner->register('implement', 'Implement', ['type' => 'object'], static fn (): never => throw new \LogicException('host must not run'));
        $inner->register('sandbox_promote', 'Promote', ['type' => 'object'], static fn (): array => ['ok' => true]);

        return [new TrialAwareRegistry($inner, $router, [$op], $sessions, 's-1'), $router];
    }

    /** @return array<string, mixed> */
    private function promote(string $workspace): array
    {
        $op = (new TrialOperations(new DIContainer(), root: $this->root, bootProbe: null))->operations()[0];
        self::assertIsCallable($op->handler);
        /** @var array<string, mixed> */
        return ($op->handler)(['workspace' => $workspace]);
    }
}
