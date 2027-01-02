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
use Milpa\AppRuntime\Agent\TrialStagingState;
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
use Milpa\DevTools\Operations\ImplementHandler;
use Milpa\EventStore\InMemoryEventStore;
use Milpa\ToolRuntime\ToolRegistry;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * End-to-end integration of `implement mode=discard` through TrialAwareRegistry, TrialRunner,
 * MultipartTrialContinuation, SterileLoopGuard, and TrialOperations promotion across both
 * discard-unsupported and discard-capable `ImplementHandler` versions.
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

    public function testInstalledProducerCapabilityGatesDiscardInLiveTrial(): void
    {
        [$door, $router] = $this->registry();

        $started = $door->call('implement', ['plugin' => 'Carts', 'class' => 'PriceService', 'mode' => 'start', 'content' => '<?php // broken']);
        self::assertTrue($started->success, (string) $started->error);
        $ws = (string) $started->data['workspace'];
        self::assertSame('active_standalone_part', $started->data['staging_state']);
        $announcedModes = array_column(array_column($started->data['allowed_next'], 'args'), 'mode');

        if (!TrialStagingState::supportsDiscard()) {
            self::assertNotContains('discard', $announcedModes);
            self::assertStringNotContainsString('mode=discard', (string) $started->data['note']);
            $refused = $door->call('implement', ['plugin' => 'Carts', 'class' => 'PriceService', 'mode' => 'discard', 'workspace' => $ws]);
            self::assertFalse($refused->success);
            self::assertSame('active_standalone_part', $refused->data['staging_state'] ?? null);
            self::assertArrayNotHasKey('trial', $refused->meta, 'unsupported mode=discard must be refused before spawning a child');
            return;
        }

        self::assertContains('discard', $announcedModes);
        $this->assertDiscardCapableFlow($door, $router, $ws);
    }

    public function testDiscardCapableProducerSupportsTrialCreatedAndHostOwnedDiscardEndToEnd(): void
    {
        if (TrialStagingState::supportsDiscard()) {
            [$door, $router] = $this->registry();
            $started = $door->call('implement', ['plugin' => 'Carts', 'class' => 'PriceService', 'mode' => 'start', 'content' => '<?php // broken']);
            self::assertTrue($started->success, (string) $started->error);
            $this->assertDiscardCapableFlow($door, $router, (string) $started->data['workspace']);
            $this->assertHostOwnedDiscardAndNoDraftRefusal();
            return;
        }

        // Verify the exact production `TrialStagingState::supportsDiscard() === true` path in an isolated subprocess
        // with a temporary ImplementHandler copy whose MODES includes 'discard'.
        $handlerFile = (new \ReflectionClass(ImplementHandler::class))->getFileName();
        self::assertIsString($handlerFile);
        $source = file_get_contents($handlerFile);
        self::assertIsString($source);
        $patched = preg_replace(
            "/const MODES = \['start', 'append', 'amend', 'reset', 'finish'\];/",
            "const MODES = ['start', 'append', 'amend', 'reset', 'finish', 'discard'];",
            $source,
            1,
            $replaced,
        );
        self::assertSame(1, $replaced, 'expected ImplementHandler::MODES declaration');
        self::assertIsString($patched);

        $shimDir = sys_get_temp_dir() . '/milpa-discard-shim-' . bin2hex(random_bytes(6));
        mkdir($shimDir, 0o700, true);
        try {
            $shimHandler = $shimDir . '/ImplementHandler.php';
            file_put_contents($shimHandler, $patched);
            $autoload = \dirname(__DIR__, 2) . '/vendor/autoload.php';
            $runner = $shimDir . '/run.php';
            file_put_contents($runner, str_replace(
                ['__AUTOLOAD__', '__SHIM__', '__ROOT__'],
                [var_export($autoload, true), var_export($shimHandler, true), var_export($this->root, true)],
                <<<'PHP'
<?php
declare(strict_types=1);
require __AUTOLOAD__;
spl_autoload_register(static function (string $class): void {
    if ($class === \Milpa\DevTools\Operations\ImplementHandler::class) {
        require __SHIM__;
    }
}, true, true);

if (!\Milpa\AppRuntime\Agent\TrialStagingState::supportsDiscard()) {
    fwrite(STDERR, "supportsDiscard() returned false with discard-capable ImplementHandler\n");
    exit(1);
}

$root = __ROOT__;
$probeFile = 'src/Plugins/Carts/Services/PriceService.php';
$otherFile = 'src/Plugins/Carts/Services/PanelDataProvider.php';
$probeSource = "<?php\ndeclare(strict_types=1);\nnamespace App\\Plugins\\Carts\\Services;\nclass PriceService {}\n";
$otherLive = "<?php\ndeclare(strict_types=1);\nnamespace App\\Plugins\\Carts\\Services;\nfinal class PanelDataProvider { public function rows(): array { return []; } }\n";

$makeDoor = static function () use ($root): array {
    $sessions = new \Milpa\Agent\SessionStore(new \Milpa\EventStore\InMemoryEventStore());
    $sessions->start('s-1', 'discard draft', \Milpa\Agent\AutonomyMode::Auto);
    $router = new \Milpa\AppRuntime\Agent\TrialRouter($root, new \Milpa\AppRuntime\Agent\TrialRunner(bwrap: $root . '/launch'), $root . '/child.php');
    $inner = new \Milpa\ToolRuntime\ToolRegistry(new \Psr\Log\NullLogger());
    $op = new \Milpa\Command\Operation('implement', 'Implement', static fn (): array => [], mutating: true, effects: new \Milpa\Command\Effect\EffectProfile(
        \Milpa\Command\Effect\Mutation::Persistent,
        \Milpa\Command\Effect\Externality::None,
        \Milpa\Command\Effect\Reversibility::Compensatable,
        \Milpa\Command\Effect\Authority::WriteAsUser,
        subject: \Milpa\Command\Effect\Subject::Executable,
    ));
    $inner->register('implement', 'Implement', ['type' => 'object'], static fn (): never => throw new \LogicException('host must not run'));
    $inner->register('sandbox_promote', 'Promote', ['type' => 'object'], static fn (): array => ['ok' => true]);

    return [new \Milpa\AppRuntime\Agent\TrialAwareRegistry($inner, $router, [$op], $sessions, 's-1'), $router];
};
$promote = static function (string $ws) use ($root): array {
    $op = (new \Milpa\AppRuntime\Operations\TrialOperations(new \Milpa\Container\DIContainer(), root: $root, bootProbe: null))->operations()[0];
    return ($op->handler)(['workspace' => $ws]);
};
$assert = static function (bool $cond, string $msg): void {
    if (!$cond) {
        fwrite(STDERR, "FAIL: {$msg}\n");
        exit(1);
    }
};

// Case A: trial-created draft -> discard -> clean_ready -> implement PanelDataProvider -> promote.
[$door, $router] = $makeDoor();
$started = $door->call('implement', ['plugin' => 'Carts', 'class' => 'PriceService', 'mode' => 'start', 'content' => '<?php // broken']);
$assert($started->success, 'start failed: ' . (string) $started->error);
$ws = (string) $started->data['workspace'];
$assert(in_array('discard', array_column(array_column($started->data['allowed_next'], 'args'), 'mode'), true), 'discard missing from allowed_next');
$assert(str_contains((string) $started->data['note'], 'mode=discard removes the unfinished draft'), 'discard missing from note');

$guard = new \Milpa\AppRuntime\Agent\SterileLoopGuard();
$blockedArgs = ['plugin' => 'Carts', 'class' => 'PriceService', 'content' => $probeSource, 'workspace' => $ws];
$guard->anota('implement', $blockedArgs, '{"ok":false,"error":"An active staged draft already exists"}', false);
$guard->anota('implement', $blockedArgs, '{"ok":false,"error":"An active staged draft already exists"}', false);
$assert($guard->motivoParaNoRepetir('implement', $blockedArgs) !== null, 'expected loop guard block');
$assert(\Milpa\AppRuntime\Agent\SterileLoopGuard::mutatesWorkspace('implement', ['mode' => 'discard', 'workspace' => $ws]), 'mutatesWorkspace false');

$discarded = $door->call('implement', ['plugin' => 'Carts', 'class' => 'PriceService', 'mode' => 'discard', 'workspace' => $ws]);
$assert($discarded->success, 'discard failed: ' . (string) $discarded->error);
$assert(($discarded->data['staging_state'] ?? null) === 'clean_ready', 'expected clean_ready');
$assert(($discarded->data['changed'] ?? null) === [$probeFile . '.milpa-part' => 'reverted'], 'expected reverted');
$assert(!array_key_exists('to_apply', $discarded->data), 'unexpected to_apply');
$guard->anota('implement', ['plugin' => 'Carts', 'class' => 'PriceService', 'mode' => 'discard', 'workspace' => $ws], json_encode($discarded->data, \JSON_THROW_ON_ERROR), true);
$assert($guard->motivoParaNoRepetir('implement', $blockedArgs) === null, 'loop guard not cleared');

$implemented = $door->call('implement', ['plugin' => 'Carts', 'class' => 'PanelDataProvider', 'content' => $otherLive, 'workspace' => $ws]);
$assert($implemented->success, 'PanelDataProvider implement failed: ' . (string) $implemented->error);
$promoted = $promote($ws);
$assert(($promoted['ok'] ?? false) === true, 'Case A promote failed: ' . json_encode($promoted));
$assert(file_get_contents($root . '/' . $otherFile) === $otherLive, 'PanelDataProvider not landed');
$assert(file_get_contents($root . '/' . $probeFile) === $probeSource, 'PriceService modified');
$assert(!file_exists($root . '/' . $probeFile . '.milpa-part'), 'host part unexpectedly exists');
$assert($router->workspace($ws) === null, 'workspace not collapsed');

// Case B: host-owned .milpa-part -> discard -> cleaned (discarded note) -> promote removes host part.
file_put_contents($root . '/' . $probeFile . '.milpa-part', '<?php // host draft');
[$door2] = $makeDoor();
$hostDiscard = $door2->call('implement', ['plugin' => 'Carts', 'class' => 'PriceService', 'mode' => 'discard', 'workspace' => 'new']);
$assert($hostDiscard->success, 'host discard failed: ' . (string) $hostDiscard->error);
$assert(($hostDiscard->data['staging_state'] ?? null) === 'cleaned', 'expected cleaned');
$assert(str_starts_with((string) $hostDiscard->data['note'], 'This staged draft was discarded and cleaned.'), 'wrong cleaned note: ' . (string) $hostDiscard->data['note']);
$assert(($hostDiscard->data['changed'] ?? null) === [$probeFile . '.milpa-part' => 'deleted'], 'expected deleted');
$promoted2 = $promote((string) $hostDiscard->data['workspace']);
$assert(($promoted2['ok'] ?? false) === true, 'Case B promote failed: ' . json_encode($promoted2));
$assert(!file_exists($root . '/' . $probeFile . '.milpa-part'), 'host part not deleted');
$assert(file_get_contents($root . '/' . $probeFile) === $probeSource, 'PriceService modified in Case B');

// No-draft refusal: refused before spawning a child.
[$door3] = $makeDoor();
$refused = $door3->call('implement', ['plugin' => 'Carts', 'class' => 'PriceService', 'mode' => 'discard', 'workspace' => 'new']);
$assert(!$refused->success, 'no-draft discard must fail');
$assert(($refused->data['staging_state'] ?? null) === 'clean_ready', 'expected clean_ready on refusal');
$assert(!array_key_exists('trial', $refused->meta), 'child should not spawn on no-draft discard');
echo "OK\n";
PHP,
            ));

            $proc = proc_open([PHP_BINARY, $runner], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            self::assertIsResource($proc);
            fclose($pipes[0]);
            $stdout = (string) stream_get_contents($pipes[1]);
            $stderr = (string) stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $code = proc_close($proc);
            self::assertSame(0, $code, "Subprocess failed (exit {$code}):\nSTDOUT: {$stdout}\nSTDERR: {$stderr}");
            self::assertSame("OK\n", $stdout);
        } finally {
            TinyHouse::remove($shimDir);
        }
    }

    public function testDiscardWithoutExistingDraftIsRefusedBeforeStartingChild(): void
    {
        [$door] = $this->registry();

        $refused = $door->call('implement', ['plugin' => 'Carts', 'class' => 'PriceService', 'mode' => 'discard', 'workspace' => 'new']);
        self::assertFalse($refused->success);
        self::assertSame('clean_ready', $refused->data['staging_state'] ?? null);
        self::assertArrayNotHasKey('trial', $refused->meta);
    }

    private function assertDiscardCapableFlow(TrialAwareRegistry $door, TrialRouter $router, string $ws): void
    {
        $guard = new SterileLoopGuard();
        $blockedArgs = ['plugin' => 'Carts', 'class' => 'PriceService', 'content' => self::PROBE_SOURCE, 'workspace' => $ws];
        $guard->anota('implement', $blockedArgs, '{"ok":false,"error":"An active staged draft already exists"}', false);
        $guard->anota('implement', $blockedArgs, '{"ok":false,"error":"An active staged draft already exists"}', false);
        self::assertNotNull($guard->motivoParaNoRepetir('implement', $blockedArgs));
        self::assertTrue(SterileLoopGuard::mutatesWorkspace('implement', ['mode' => 'discard', 'workspace' => $ws]));

        $discarded = $door->call('implement', ['plugin' => 'Carts', 'class' => 'PriceService', 'mode' => 'discard', 'workspace' => $ws]);
        self::assertTrue($discarded->success, (string) $discarded->error);
        self::assertSame('clean_ready', $discarded->data['staging_state']);
        self::assertSame([self::PROBE_FILE . '.milpa-part' => 'reverted'], $discarded->data['changed']);
        self::assertArrayNotHasKey('to_apply', $discarded->data);

        $guard->anota('implement', ['plugin' => 'Carts', 'class' => 'PriceService', 'mode' => 'discard', 'workspace' => $ws], json_encode($discarded->data, \JSON_THROW_ON_ERROR), true);
        self::assertNull($guard->motivoParaNoRepetir('implement', $blockedArgs));
        self::assertContains('implement', array_column($door->getToolSummaries(), 'name'));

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

    private function assertHostOwnedDiscardAndNoDraftRefusal(): void
    {
        file_put_contents($this->root . '/' . self::PROBE_FILE . '.milpa-part', '<?php // host draft');
        [$door] = $this->registry();

        $discarded = $door->call('implement', ['plugin' => 'Carts', 'class' => 'PriceService', 'mode' => 'discard', 'workspace' => 'new']);
        self::assertTrue($discarded->success, (string) $discarded->error);
        $ws = (string) $discarded->data['workspace'];
        self::assertSame('cleaned', $discarded->data['staging_state']);
        self::assertStringStartsWith('This staged draft was discarded and cleaned.', (string) $discarded->data['note']);
        self::assertSame([self::PROBE_FILE . '.milpa-part' => 'deleted'], $discarded->data['changed']);
        self::assertSame($ws, $discarded->data['to_apply']['arguments']['workspace'] ?? null);

        $promoted = $this->promote($ws);
        self::assertTrue($promoted['ok'] ?? false, (string) json_encode($promoted));
        self::assertFileDoesNotExist($this->root . '/' . self::PROBE_FILE . '.milpa-part');
        self::assertSame(self::PROBE_SOURCE, file_get_contents($this->root . '/' . self::PROBE_FILE));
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
