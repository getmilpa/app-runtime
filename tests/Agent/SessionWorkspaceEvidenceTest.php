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
use Milpa\AppRuntime\Agent\SessionWorkspaceEvidence;
use Milpa\AppRuntime\Agent\TrialRouter;
use Milpa\AppRuntime\Agent\TrialRunner;
use Milpa\AppRuntime\Agent\TrialWorkspace;
use Milpa\Command\Operation;
use Milpa\DevTools\Operations\ImplementHandler;
use Milpa\EventStore\InMemoryEventStore;
use PHPUnit\Framework\TestCase;

/**
 * Only a recorded trial can establish where a proposed source file came from.
 */
final class SessionWorkspaceEvidenceTest extends TestCase
{
    public function testWithoutARouterThereIsNoWorkspaceEvidence(): void
    {
        $store = new SessionStore(new InMemoryEventStore());
        $store->start('s', 'Build Blog.', AutonomyMode::Ask);
        $session = $store->load('s');
        self::assertNotNull($session);
        $evidence = new SessionWorkspaceEvidence($store, $session, null);
        $operation = new Operation('implement', 'Fill a class.', [ImplementHandler::class, 'handle'], mutating: true);
        $args = ['workspace' => 'w1', 'plugin' => 'Blog', 'class' => 'Post'];

        self::assertNull($evidence->foreknownRefusal($operation, $args));
        self::assertFalse($evidence->ownsNamedSource($operation, $args, 'Post'));
        self::assertFalse($evidence->hasOpenedWorks($operation, $args));
    }

    public function testOnlyTheSessionThatRecordedAnAddedFileCanClaimItInTheOpenTrial(): void
    {
        $store = new SessionStore(new InMemoryEventStore());
        $store->start('owner', 'Create a post.', AutonomyMode::Ask);
        $store->start('other', 'Edit a post.', AutonomyMode::Ask);
        $owner = $store->load('owner');
        $other = $store->load('other');
        self::assertNotNull($owner);
        self::assertNotNull($other);

        $root = sys_get_temp_dir() . '/milpa-workspace-evidence-' . bin2hex(random_bytes(6));
        mkdir($root, 0o700);
        $router = new TrialRouter($root, new TrialRunner(), __FILE__);
        $trial = TrialWorkspace::materialize($root, 'w1', __FILE__);
        try {
            $path = 'src/Plugins/Blog/Post.php';
            mkdir(\dirname($trial->copy . '/' . $path), 0o700, true);
            file_put_contents($trial->copy . '/' . $path, "<?php\n");
            $operation = new Operation('implement', 'Fill a class.', [ImplementHandler::class, 'handle'], mutating: true);
            $args = ['workspace' => 'w1', 'plugin' => 'Blog', 'class' => 'Post'];
            $evidence = new SessionWorkspaceEvidence($store, $owner, $router);
            self::assertFalse($evidence->ownsNamedSource($operation, $args, 'Post'));
            $store->recordTrialRun('owner', ['workspace' => 'w1', 'operation' => 'make', 'report' => [$path => 'added']]);

            self::assertSame(\is_callable([ImplementHandler::class, 'scaffold']), $evidence->ownsNamedSource($operation, $args, 'Post'));
            self::assertFalse((new SessionWorkspaceEvidence($store, $other, $router))->ownsNamedSource($operation, $args, 'Post'));
            self::assertFalse($evidence->hasOpenedWorks($operation, $args));
            self::assertFalse($evidence->ownsNamedSource($operation, ['plugin' => 'Blog'], 'Post'));
        } finally {
            $trial->discard();
            rmdir($root . '/var/trials');
            rmdir($root . '/var');
            rmdir($root);
        }
    }
}
