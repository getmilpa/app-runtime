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
use Milpa\AppRuntime\Agent\AuthoringTrialExecutor;
use Milpa\AppRuntime\Agent\AuthoringWriteSetPolicy;
use Milpa\AppRuntime\Agent\OpenTrials;
use Milpa\AppRuntime\Agent\PluginAuthoringPolicy;
use Milpa\AppRuntime\Agent\SessionToolGate;
use Milpa\AppRuntime\Agent\TrialRunner;
use Milpa\AppRuntime\Agent\TrialWorkspace;
use Milpa\AppRuntime\Tests\Fixtures\AuthoringOperations;
use Milpa\AppRuntime\Tests\Fixtures\PartialFailureAuthoringOperations;
use Milpa\DevTools\Operations\DevToolsOperations;
use Milpa\DevTools\Operations\SourcePageHandler;
use Milpa\DevTools\Support\RootResolver;
use Milpa\EventStore\Event;
use Milpa\EventStore\InMemoryEventStore;
use Milpa\ToolRuntime\Contracts\ToolContext;
use PHPUnit\Framework\TestCase;

final class AuthoringTrialAutoDiscardTest extends TestCase
{
    private string $root;
    private ToolContext $context;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/milpa-auto-discard-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/src/Plugins/Owned', 0o700, true);
        mkdir($this->root . '/tests/Plugins/Owned', 0o700, true);
        mkdir($this->root . '/vendor', 0o700, true);
        mkdir($this->root . '/config', 0o700, true);
        file_put_contents($this->root . '/src/Plugins/Owned/Owned.php', "<?php\n// original\n");
        file_put_contents(
            $this->root . '/vendor/autoload.php',
            '<?php require ' . var_export(\dirname(__DIR__, 2) . '/vendor/autoload.php', true) . ';',
        );
        file_put_contents($this->root . '/config/boot.php', '<?php return ["container" => new \\Milpa\\Container\\DIContainer(), "plugins" => []];');
        file_put_contents($this->root . '/config/app.php', '<?php return [];');
        file_put_contents($this->root . '/config/operations.php', '<?php return [\\Milpa\\AppRuntime\\Tests\\Fixtures\\AuthoringOperations::class];');
        $this->context = new ToolContext(principal: 'worker', channel: 'cli', scopes: ['plugins.Owned:write']);
    }

    protected function tearDown(): void
    {
        if (!is_dir($this->root)) {
            return;
        }
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        /** @var \SplFileInfo $entry */
        foreach ($iterator as $entry) {
            if ($entry->isDir() && !$entry->isLink()) {
                @chmod($entry->getPathname(), 0o700);
                @rmdir($entry->getPathname());
            } else {
                @unlink($entry->getPathname());
            }
        }
        @rmdir($this->root);
    }

    public function testFreshFailedNoOpTrialIsAutoDiscardedUnderRealBwrapConfinement(): void
    {
        if (!(new TrialRunner())->available()) {
            self::markTestSkipped('Host cannot impose unprivileged bwrap confinement.');
        }

        $policy = new PluginAuthoringPolicy($this->root);
        $make = (new AuthoringOperations())->operations()[0];

        $failed = $policy->execute(
            $make,
            ['plugin' => 'Owned', 'fail' => true],
            $this->context,
            static fn (): never => self::fail('Host fallback must not run'),
        );

        self::assertFalse($failed['ok']);
        self::assertSame('fixture refused its behavior', $failed['error']);
        self::assertTrue($failed['workspace_discarded'] ?? false);
        self::assertIsString($failed['workspace'] ?? null);
        self::assertSame('clean_ready', $failed['staging_state']);
        self::assertSame([], $failed['allowed_next']);
        self::assertNull(TrialWorkspace::open($this->root, $failed['workspace']));
        self::assertSame([], TrialWorkspace::ids($this->root));
        self::assertDirectoryDoesNotExist($this->root . '/var/trials/' . $failed['workspace']);
        self::assertDirectoryDoesNotExist($this->root . '/var/trials');

        $sessions = new SessionStore(new InMemoryEventStore());
        $sessions->start('s1', 'authoring', AutonomyMode::Auto);
        $sessions->recordTrialRun('s1', ['workspace' => $failed['workspace'], 'operation' => 'make', 'exit' => 1, 'report' => []]);
        self::assertSame([], OpenTrials::forSession($sessions, 's1', $this->root));
    }

    public function testExplicitWorkspaceFailedNoOpPreservesWorkspaceAndPriorEditsUnderRealBwrap(): void
    {
        if (!(new TrialRunner())->available()) {
            self::markTestSkipped('Host cannot impose unprivileged bwrap confinement.');
        }

        $policy = new PluginAuthoringPolicy($this->root);
        $make = (new AuthoringOperations())->operations()[0];

        // Step 1: create an open trial with a real edit.
        $created = $policy->execute(
            $make,
            ['plugin' => 'Owned', 'workspace' => 'new'],
            $this->context,
            static fn (): never => self::fail('Host fallback must not run'),
        );
        self::assertTrue($created['ok']);
        $wsId = (string) $created['workspace'];

        // Step 2: run a failing no-op call inside that explicit workspace.
        $failed = $policy->execute(
            $make,
            ['plugin' => 'Owned', 'fail' => true, 'workspace' => $wsId],
            $this->context,
            static fn (): never => self::fail('Host fallback must not run'),
        );

        self::assertFalse($failed['ok']);
        self::assertSame($wsId, $failed['workspace']);
        self::assertArrayNotHasKey('workspace_discarded', $failed);
        $preserved = TrialWorkspace::open($this->root, $wsId);
        self::assertNotNull($preserved);
        self::assertSame('owned', file_get_contents($preserved->copy . '/src/Plugins/Owned/control.txt'));
        self::assertSame([$wsId], TrialWorkspace::ids($this->root));
    }

    public function testFreshFailedCallLeavingFilesOrStagingIsPreservedUnderRealBwrap(): void
    {
        if (!(new TrialRunner())->available()) {
            self::markTestSkipped('Host cannot impose unprivileged bwrap confinement.');
        }

        // Write a custom operation that creates a file in the copy before failing.
        file_put_contents($this->root . '/config/operations.php', '<?php return [\\' . PartialFailureAuthoringOperations::class . '::class];');
        $policy = new PluginAuthoringPolicy($this->root);
        $op = (new PartialFailureAuthoringOperations())->operations()[0];

        $failed = $policy->execute(
            $op,
            ['plugin' => 'Owned'],
            $this->context,
            static fn (): never => self::fail('Host fallback must not run'),
        );

        self::assertFalse($failed['ok']);
        self::assertSame('partial write before failure', $failed['error']);
        self::assertArrayNotHasKey('workspace_discarded', $failed);
        $preserved = TrialWorkspace::open($this->root, (string) $failed['workspace']);
        self::assertNotNull($preserved);
        self::assertSame('partial', file_get_contents($preserved->copy . '/src/Plugins/Owned/partial.txt'));
        self::assertSame([(string) $failed['workspace']], TrialWorkspace::ids($this->root));
    }

    public function testUnitAutoDiscardGuardsExplicitEmptyWorkspaceAndNonEmptyReport(): void
    {
        $bwrap = $this->root . '/fake-bwrap';
        file_put_contents($bwrap, "#!/bin/sh\nwhile [ \"\$1\" != \"--\" ] && [ \$# -gt 0 ]; do shift; done\nshift\nexec \"\$@\"\n");
        chmod($bwrap, 0o700);
        $runner = new TrialRunner(bwrap: $bwrap);
        $writeSet = new AuthoringWriteSetPolicy($this->root);
        $executor = new AuthoringTrialExecutor($this->root, $runner, null, $writeSet);
        $make = (new AuthoringOperations())->operations()[0];

        // Explicit workspace pointing at an empty open trial is NOT discarded when a call fails.
        $existing = TrialWorkspace::materialize($this->root, 'wabcdef1234567890', \dirname(__DIR__, 2) . '/resources/trial-run.php');
        $explicitFailed = $executor->run(
            $make,
            ['plugin' => 'Owned', 'fail' => true, 'workspace' => $existing->id],
            $this->context,
            'make',
            static fn (): never => self::fail('Host fallback must not run'),
        );
        self::assertFalse($explicitFailed['ok']);
        self::assertArrayNotHasKey('workspace_discarded', $explicitFailed);
        self::assertNotNull(TrialWorkspace::open($this->root, $existing->id));

        // Fresh call without workspace fails as no-op -> auto-discarded while keeping sibling $existing intact!
        $freshFailed = $executor->run(
            $make,
            ['plugin' => 'Owned', 'fail' => true],
            $this->context,
            'make',
            static fn (): never => self::fail('Host fallback must not run'),
        );
        self::assertFalse($freshFailed['ok']);
        self::assertTrue($freshFailed['workspace_discarded'] ?? false);
        self::assertNull(TrialWorkspace::open($this->root, (string) $freshFailed['workspace']));
        self::assertSame([$existing->id], TrialWorkspace::ids($this->root), 'sibling workspace remains untouched');
    }

    public function testFailedDiscardOnReadOnlyTrialsParentDoesNotClaimDiscardedAndPreservesAllowedNext(): void
    {
        $trialsDir = $this->root . '/var/trials';
        mkdir($trialsDir, 0o700, true);
        chmod($trialsDir, 0o500);
        clearstatcache(true, $trialsDir);
        $canEnforceReadOnly = !is_writable($trialsDir);
        chmod($trialsDir, 0o700);
        if (!$canEnforceReadOnly) {
            self::markTestSkipped('Requires a non-root user so chmod 0500 enforces read-only parent directory.');
        }

        // Fake launcher that passes the availability probe, then during the real trial run returns the
        // structured failure and locks var/trials read-only so discard() cannot remove the trial dir.
        $bwrap = $this->root . '/lock-after-run-bwrap';
        $quotedTrials = escapeshellarg($trialsDir);
        file_put_contents(
            $bwrap,
            "#!/bin/sh\nif ls {$quotedTrials}/w* >/dev/null 2>&1; then\n  printf '{\"ok\":false,\"error\":\"fixture refused its behavior\"}\\n'\n  chmod 0500 {$quotedTrials}\n  exit 1\nfi\nwhile [ \"\$1\" != \"--\" ] && [ \$# -gt 0 ]; do shift; done\nshift\nexec \"\$@\"\n",
        );
        chmod($bwrap, 0o700);

        $executor = new AuthoringTrialExecutor($this->root, new TrialRunner(bwrap: $bwrap), null, new AuthoringWriteSetPolicy($this->root));
        $make = (new AuthoringOperations())->operations()[0];

        try {
            $failed = $executor->run(
                $make,
                ['plugin' => 'Owned', 'fail' => true],
                $this->context,
                'make',
                static fn (): never => self::fail('Host fallback must not run'),
            );

            self::assertFalse($failed['ok']);
            self::assertSame('fixture refused its behavior', $failed['error']);
            self::assertTrue($failed['ran_in_trial'] ?? false, 'preserved trial must report ran_in_trial');
            self::assertArrayNotHasKey('workspace_discarded', $failed, 'must not claim discarded when directory remains on disk');
            self::assertDirectoryExists($trialsDir . '/' . $failed['workspace']);
            self::assertContains('sandbox:discard', array_column($failed['allowed_next'], 'tool'));
        } finally {
            @chmod($trialsDir, 0o700);
        }
    }

    public function testRealEditFailuresIntegrateWithSessionProgressRecoveryAcrossNewAutoDiscardHunkAndHomonymCases(): void
    {
        if (!(new TrialRunner())->available()) {
            self::markTestSkipped('Host cannot impose unprivileged bwrap confinement.');
        }

        mkdir($this->root . '/src/Plugins/Club/Services', 0o700, true);
        $rulesBody = "<?php\n\ndeclare(strict_types=1);\n\nnamespace App\\Plugins\\Club\\Services;\n\nfinal class Rules\n{\n"
            . "    public function alpha(): bool\n    {\n        return true;\n    }\n\n"
            . "    public function beta(): bool\n    {\n        return true;\n    }\n\n"
            . "    public function padding(): string\n    {\n        return '" . str_repeat('x', 260) . "';\n    }\n}\n";
        file_put_contents($this->root . '/src/Plugins/Club/Services/Rules.php', $rulesBody);
        file_put_contents($this->root . '/composer.json', '{"name":"test/house"}');
        file_put_contents(
            $this->root . '/config/boot.php',
            '<?php $c = new \\Milpa\\Container\\DIContainer(); $c->registerService(\\Milpa\\DevTools\\Support\\RootResolver::class, new \\Milpa\\DevTools\\Support\\RootResolver(\\dirname(__DIR__))); return ["container" => $c, "plugins" => []];',
        );
        file_put_contents($this->root . '/config/operations.php', '<?php return [\\' . DevToolsOperations::class . '::class];');

        $devOps = (new DevToolsOperations())->operations();
        $byName = [];
        foreach ($devOps as $op) {
            $byName[$op->name] = $op;
        }
        $editOp = $byName['edit'];
        $sourcePageOp = $byName['source:page'];
        $clubContext = new ToolContext(principal: 'worker', channel: 'cli', scopes: ['plugins.Club:write']);
        $policy = new PluginAuthoringPolicy($this->root);

        // Case 1: workspace="new" with bare nested class="Rules" and missing `find` preserves the trial,
        // emits ran_in_trial: true + file, and unblocks source:page ONLY on that surviving trial.
        $newFailed = $policy->execute(
            $editOp,
            ['plugin' => 'Club', 'class' => 'Rules', 'workspace' => 'new', 'edits' => [['find' => 'nonexistent_token', 'replace' => 'y']]],
            $clubContext,
            static fn (): never => self::fail('Host fallback must not run'),
        );
        self::assertFalse($newFailed['ok']);
        self::assertStringContainsString('edit #1 matches nothing', (string) $newFailed['error']);
        self::assertTrue($newFailed['ran_in_trial'] ?? false);
        self::assertArrayNotHasKey('workspace_discarded', $newFailed);
        self::assertSame('src/Plugins/Club/Services/Rules.php', $newFailed['file'] ?? null);
        $survivingWs = (string) $newFailed['workspace'];
        self::assertNotNull(TrialWorkspace::open($this->root, $survivingWs));

        $events = new InMemoryEventStore();
        $sessions = new SessionStore($events);
        $sessions->start('s-new', 'Fix Club rules.', AutonomyMode::Auto);
        $session = $sessions->load('s-new');
        self::assertNotNull($session);
        $gate = new SessionToolGate($sessions, $session, [$editOp, $sourcePageOp], houseRoot: $this->root);
        $events->append(new Event(SessionStore::PREFIX . 's-new', SessionToolGate::PROGRESS_STALLED, [], $events->nextSeq()));
        $gate->recorded(
            'edit',
            ['plugin' => 'Club', 'class' => 'Rules', 'workspace' => 'new', 'edits' => [['find' => 'nonexistent_token', 'replace' => 'y']]],
            (string) json_encode($newFailed, \JSON_THROW_ON_ERROR),
            false,
        );

        self::assertSame([], $gate->recoveryHiddenTools(['source_page']));
        self::assertNull($gate->refuse('source_page', ['workspace' => $survivingWs, 'path' => 'src/Plugins/Club/Services/Rules.php', 'offset' => 91]));
        self::assertStringStartsWith('Progress recovery:', (string) $gate->refuse('source_page', ['path' => 'src/Plugins/Club/Services/Rules.php', 'offset' => 91]));
        $page = (new SourcePageHandler(new RootResolver($this->root)))->handle([
            'workspace' => $survivingWs,
            'path' => 'src/Plugins/Club/Services/Rules.php',
            'offset' => 91,
            'max_chars' => 512,
        ]);
        self::assertTrue($page['ok'] ?? false);
        self::assertSame('var/trials/' . $survivingWs . '/copy/src/Plugins/Club/Services/Rules.php', $page['path'] ?? null);

        // Case 2: hunk ambiguity ("edit #1 is ambiguous") on surviving trial keeps source:page unblocked.
        $hunkFailed = $policy->execute(
            $editOp,
            ['plugin' => 'Club', 'class' => 'App\\Plugins\\Club\\Services\\Rules', 'workspace' => $survivingWs, 'edits' => [['find' => 'return true;', 'replace' => 'return false;']]],
            $clubContext,
            static fn (): never => self::fail('Host fallback must not run'),
        );
        self::assertFalse($hunkFailed['ok']);
        self::assertStringContainsString('edit #1 is ambiguous', (string) $hunkFailed['error']);
        self::assertTrue($hunkFailed['ran_in_trial'] ?? false);
        self::assertSame('src/Plugins/Club/Services/Rules.php', $hunkFailed['file'] ?? null);

        $events2 = new InMemoryEventStore();
        $sessions2 = new SessionStore($events2);
        $sessions2->start('s-hunk', 'Fix Club rules.', AutonomyMode::Auto);
        $gate2 = new SessionToolGate($sessions2, $sessions2->load('s-hunk') ?? self::fail('session missing'), [$editOp, $sourcePageOp], houseRoot: $this->root);
        $events2->append(new Event(SessionStore::PREFIX . 's-hunk', SessionToolGate::PROGRESS_STALLED, [], $events2->nextSeq()));
        $gate2->recorded(
            'edit',
            ['plugin' => 'Club', 'class' => 'App\\Plugins\\Club\\Services\\Rules', 'workspace' => $survivingWs, 'edits' => [['find' => 'return true;', 'replace' => 'return false;']]],
            (string) json_encode($hunkFailed, \JSON_THROW_ON_ERROR),
            false,
        );
        self::assertSame([], $gate2->recoveryHiddenTools(['source_page']));
        self::assertNull($gate2->refuse('source_page', ['workspace' => $survivingWs, 'path' => 'src/Plugins/Club/Services/Rules.php', 'offset' => 91]));

        // Case 3: omitted workspace with missing `find` auto-discards trial -> dead workspace stays refused, house opens.
        $discardedFailed = $policy->execute(
            $editOp,
            ['plugin' => 'Club', 'class' => 'Rules', 'edits' => [['find' => 'nonexistent_token', 'replace' => 'y']]],
            $clubContext,
            static fn (): never => self::fail('Host fallback must not run'),
        );
        self::assertFalse($discardedFailed['ok']);
        self::assertStringContainsString('edit #1 matches nothing', (string) $discardedFailed['error']);
        self::assertTrue($discardedFailed['workspace_discarded'] ?? false);
        self::assertArrayNotHasKey('ran_in_trial', $discardedFailed);
        self::assertSame('src/Plugins/Club/Services/Rules.php', $discardedFailed['file'] ?? null);
        $deadWs = (string) $discardedFailed['workspace'];
        self::assertNull(TrialWorkspace::open($this->root, $deadWs));

        $events3 = new InMemoryEventStore();
        $sessions3 = new SessionStore($events3);
        $sessions3->start('s-disc', 'Fix Club rules.', AutonomyMode::Auto);
        $gate3 = new SessionToolGate($sessions3, $sessions3->load('s-disc') ?? self::fail('session missing'), [$editOp, $sourcePageOp], houseRoot: $this->root);
        $events3->append(new Event(SessionStore::PREFIX . 's-disc', SessionToolGate::PROGRESS_STALLED, [], $events3->nextSeq()));
        $gate3->recorded(
            'edit',
            ['plugin' => 'Club', 'class' => 'Rules', 'edits' => [['find' => 'nonexistent_token', 'replace' => 'y']]],
            (string) json_encode($discardedFailed, \JSON_THROW_ON_ERROR),
            false,
        );
        self::assertStringStartsWith('Progress recovery:', (string) $gate3->refuse('source_page', ['workspace' => $deadWs, 'path' => 'src/Plugins/Club/Services/Rules.php', 'offset' => 91]));
        self::assertNull($gate3->refuse('source_page', ['path' => 'src/Plugins/Club/Services/Rules.php', 'offset' => 91]));

        // Case 4: ambiguous homonyms (Entities\Rules + Services\Rules) emit NO file and keep source:page hidden & refused.
        mkdir($this->root . '/src/Plugins/Club/Entities', 0o700, true);
        file_put_contents(
            $this->root . '/src/Plugins/Club/Entities/Rules.php',
            "<?php\ndeclare(strict_types=1);\nnamespace App\\Plugins\\Club\\Entities;\nfinal class Rules {}\n",
        );
        $ambigFailed = $policy->execute(
            $editOp,
            ['plugin' => 'Club', 'class' => 'Rules', 'workspace' => 'new', 'edits' => [['find' => 'return true;', 'replace' => 'return false;']]],
            $clubContext,
            static fn (): never => self::fail('Host fallback must not run'),
        );
        self::assertFalse($ambigFailed['ok']);
        self::assertStringContainsString('class «Rules» is ambiguous in plugin «Club»', (string) $ambigFailed['error']);
        self::assertArrayNotHasKey('file', $ambigFailed);
        $ambigWs = (string) $ambigFailed['workspace'];

        $events4 = new InMemoryEventStore();
        $sessions4 = new SessionStore($events4);
        $sessions4->start('s-ambig', 'Fix Club rules.', AutonomyMode::Auto);
        $gate4 = new SessionToolGate($sessions4, $sessions4->load('s-ambig') ?? self::fail('session missing'), [$editOp, $sourcePageOp], houseRoot: $this->root);
        $events4->append(new Event(SessionStore::PREFIX . 's-ambig', SessionToolGate::PROGRESS_STALLED, [], $events4->nextSeq()));
        $gate4->recorded(
            'edit',
            ['plugin' => 'Club', 'class' => 'Rules', 'workspace' => 'new', 'edits' => [['find' => 'return true;', 'replace' => 'return false;']]],
            (string) json_encode($ambigFailed, \JSON_THROW_ON_ERROR),
            false,
        );
        self::assertSame(['source_page'], $gate4->recoveryHiddenTools(['source_page']));
        self::assertStringStartsWith('Progress recovery:', (string) $gate4->refuse('source_page', ['workspace' => $ambigWs, 'path' => 'src/Plugins/Club/Services/Rules.php', 'offset' => 91]));
        self::assertStringStartsWith('Progress recovery:', (string) $gate4->refuse('source_page', ['workspace' => $ambigWs, 'path' => 'src/Plugins/Club/Entities/Rules.php', 'offset' => 91]));
    }
}
