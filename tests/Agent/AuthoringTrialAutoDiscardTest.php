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
use Milpa\AppRuntime\Agent\TrialRunner;
use Milpa\AppRuntime\Agent\TrialWorkspace;
use Milpa\AppRuntime\Tests\Fixtures\AuthoringOperations;
use Milpa\AppRuntime\Tests\Fixtures\PartialFailureAuthoringOperations;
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
            self::assertArrayNotHasKey('workspace_discarded', $failed, 'must not claim discarded when directory remains on disk');
            self::assertDirectoryExists($trialsDir . '/' . $failed['workspace']);
            self::assertContains('sandbox:discard', array_column($failed['allowed_next'], 'tool'));
        } finally {
            @chmod($trialsDir, 0o700);
        }
    }
}
