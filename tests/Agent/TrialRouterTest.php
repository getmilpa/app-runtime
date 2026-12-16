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
use PHPUnit\Framework\TestCase;

/**
 * ONE source decides whether a call goes to trial (greenhouse decisions/0069 §10): the gate and the
 * executor both ask this router, and it answers the same thing to both because it remembers.
 */
final class TrialRouterTest extends TestCase
{
    /** @var list<string> */
    private array $roots = [];

    protected function tearDown(): void
    {
        foreach ($this->roots as $root) {
            self::rmrf($root);
        }
    }

    public function testOnlyAConfinableMutationIsEligible(): void
    {
        $router = $this->router($this->root());

        self::assertTrue($router->eligible($this->op('config:set')));
        self::assertFalse($router->eligible($this->op('config:get', mutating: false)), 'a read has nothing to confine');
        self::assertFalse($router->eligible($this->op('mail:send', externality: Externality::ThirdParty)), 'a third party is not inside the copy');
        self::assertFalse($router->eligible($this->op('config:set', requiresConfirmation: true)), 'a signed consent is never pre-empted by a trial');
        self::assertFalse($router->eligible($this->op('plugins:disable', externality: Externality::Unknown)), 'unclassified externality is not None');
    }

    public function testTheHousesOwnOperationsNeverGoToTrial(): void
    {
        $router = $this->router($this->root());

        foreach (['agent:run', 'session:grant', 'capabilities:adopt', 'sandbox:promote', 'foundation:found', 'proposal:raise', 'proposal:resolve', 'screen:draft', 'screen:promote', 'screen:rollback'] as $name) {
            self::assertFalse($router->eligible($this->op($name)), $name);
        }
        foreach (['screen:declare', 'component:define', 'ui:theme:set', 'screen:draft-other', 'make', 'implement'] as $name) {
            self::assertTrue($router->eligible($this->op($name)), $name);
        }
    }

    public function testAPlanIsRememberedByArgumentsAndCarriesItsConfinement(): void
    {
        $root = $this->root();
        $router = $this->router($root);
        $op = $this->op('config:set');

        $plan = $router->planFor($op, ['key' => 'a', 'value' => 1]);
        self::assertNotNull($plan);
        self::assertSame($plan, $router->planFor($op, ['value' => 1, 'key' => 'a']), 'same call, same plan — key order is not identity');
        self::assertNotSame($plan, $router->planFor($op, ['key' => 'a', 'value' => 2]), 'a different call is a different trial');

        self::assertSame($plan->workspace->id, $plan->confinement->workspaceId);
        self::assertSame(TrialWorkspace::BOUNDS, $plan->confinement->bounds);
        self::assertStringStartsWith('trial:' . $plan->workspace->id, $plan->confinement->provenance());
        self::assertDirectoryExists($plan->workspace->copy);
        self::assertContains($plan->workspace->id, TrialWorkspace::ids($root));
    }

    public function testAnIneligibleOperationHasNoPlanAndMaterialisesNothing(): void
    {
        $root = $this->root();
        $router = $this->router($root);

        self::assertNull($router->planFor($this->op('mail:send', externality: Externality::ThirdParty), []));
        self::assertNull($router->planFor($this->op('agent:run'), []));
        self::assertSame([], TrialWorkspace::ids($root));
    }

    public function testChangedInputsRenewThePlanAndKeepPendingProposals(): void
    {
        $root = $this->root();
        $router = $this->router($root);
        $op = $this->op('implement');
        $first = $router->planFor($op, ['class' => 'A']);
        file_put_contents($first->workspace->copy . '/src/A.php', '<?php // pending proposal');
        $diff = $first->workspace->diff();
        file_put_contents($root . '/src/B.php', '<?php // added input');

        $second = $router->planFor($op, ['class' => 'A']);
        self::assertNotSame($first, $second);
        self::assertSame('<?php // added input', file_get_contents($second->workspace->copy . '/src/B.php'));
        self::assertSame($diff, $first->workspace->diff(), 'renewal must not rewrite the pending proposal');
        self::assertSame([], $first->workspace->stale(), 'an unrelated input change is not a promotion conflict');
        self::assertSame($second, $router->planFor($op, ['class' => 'A']));

        file_put_contents($root . '/src/A.php', '<?php // newer host content');
        $third = $router->planFor($op, ['class' => 'A']);
        self::assertNotSame($second, $third);
        self::assertSame('<?php // newer host content', file_get_contents($third->workspace->copy . '/src/A.php'));
        self::assertSame($diff, $first->workspace->diff());
        self::assertSame(['src/A.php'], $first->workspace->stale(), 'renewal never rebases the old proposal');

        unlink($root . '/src/B.php');
        $fourth = $router->planFor($op, ['class' => 'A']);
        self::assertNotSame($third, $fourth);
        self::assertFileDoesNotExist($fourth->workspace->copy . '/src/B.php');
        self::assertSame($fourth, $router->planFor($op, ['class' => 'A']));
    }

    public function testLiveMountsSecretsAndMtimeAreNotCopiedInputChanges(): void
    {
        $root = $this->root();
        $router = $this->router($root);
        $op = $this->op('implement');
        $plan = $router->planFor($op, []);
        mkdir($root . '/vendor');
        file_put_contents($root . '/var/events', 'new session event');
        file_put_contents($root . '/vendor/live', 'mounted at execution');
        file_put_contents($root . '/.env', 'private host settings');
        touch($root . '/src/A.php', time() + 10);
        self::assertSame($plan, $router->planFor($op, []));
        self::assertFileDoesNotExist($plan->workspace->copy . '/.env');

        mkdir($root . '/src/var');
        file_put_contents($root . '/src/var/input.php', '<?php // copied nested input');
        self::assertNotSame($plan, $router->planFor($op, []), 'only top-level live mounts are excluded');
    }

    public function testAnInvalidManifestCannotKeepAPlanCurrent(): void
    {
        $root = $this->root();
        $router = $this->router($root);
        $op = $this->op('implement');
        $first = $router->planFor($op, []);
        file_put_contents($first->workspace->baseDirectory() . '/manifest.json', '{invalid');
        $second = $router->planFor($op, []);
        self::assertNotSame($first, $second);
        self::assertDirectoryExists($first->workspace->copy, 'unreadable provenance is retained, never silently erased');
        self::assertSame($second, $router->planFor($op, []));
    }

    public function testDiscardedAndCollapsedCopiesDoNotSurviveInThePlanCache(): void
    {
        $root = $this->root();
        $router = $this->router($root);
        $op = $this->op('implement');
        $first = $router->planFor($op, ['class' => 'Example']);
        $first->workspace->discard();
        file_put_contents($root . '/src/A.php', '<?php // new host state');
        $second = $router->planFor($op, ['class' => 'Example']);
        self::assertNotSame($first, $second);
        self::assertNotSame($first->workspace->id, $second->workspace->id);
        self::assertSame('<?php // new host state', file_get_contents($second->workspace->copy . '/src/A.php'));
        self::assertSame($second, $router->planFor($op, ['class' => 'Example']));
        $second->workspace->collapse();
        $retained = $second->workspace->baseDirectory() . '/retained-preimage';
        file_put_contents($retained, 'promotion history');
        $third = $router->planFor($op, ['class' => 'Example']);
        self::assertNotSame($second, $third);
        self::assertDirectoryExists($third->workspace->copy);
        self::assertSame('promotion history', file_get_contents($retained));
    }

    public function testPlanningBoundsUndecidedTrialsToTheCap(): void
    {
        $root = $this->root();
        $router = $this->router($root);
        // plan more distinct calls than the cap keeps; each materialises an undecided trial
        for ($i = 0; $i < TrialRouter::KEEP + 3; $i++) {
            $router->planFor($this->op('config:set'), ['key' => 'k' . $i, 'value' => $i]);
        }

        self::assertLessThanOrEqual(TrialRouter::KEEP, \count(TrialWorkspace::ids($root)), 'the count cap bounds var/trials/ so it cannot fill the disk it shares with the session');
    }

    public function testWithoutASandboxThereIsNoTrialAtAll(): void
    {
        $root = $this->root();
        $router = new TrialRouter($root, new TrialRunner(bwrap: '/nonexistent/bwrap'), $this->stub());

        self::assertTrue($router->eligible($this->op('config:set')), 'eligibility is about the operation');
        self::assertNull($router->planFor($this->op('config:set'), ['key' => 'a']), 'but a plan needs a real confinement: fail closed');
        self::assertSame([], TrialWorkspace::ids($root));
    }

    /**
     * The router hands the gate a promotion's subject attestation, naming the workspace as producer
     * and the diff it classified as provenance (greenhouse decisions/0080) — or nothing, when the
     * workspace does not exist or attests nothing.
     */
    public function testItAttestsAPromotionsSubjectWithTheDiffDigestAsProvenance(): void
    {
        $root = $this->root();
        mkdir($root . '/storage');
        file_put_contents($root . '/storage/plugins.json', "{\"probe\": 1}\n");
        // The router first: it writes its fake bwrap into the host, and a host file written AFTER the
        // copy shows up in the diff as deleted — which the allowlist rightly refuses to vouch for.
        $router = $this->router($root);
        $ws = TrialWorkspace::materialize($root, 'w-att', $this->stub());
        file_put_contents($ws->copy . '/storage/plugins.json', "{\"probe\": 2}\n");

        $a = $router->subjectAttestationFor('w-att');

        self::assertNotNull($a);
        self::assertSame(Subject::Configuration, $a->subject);
        self::assertSame('trial-workspace', $a->producer);
        self::assertSame('diff:' . hash('sha256', (string) json_encode($ws->diff(), \JSON_UNESCAPED_SLASHES)), $a->provenance, 'the same digest TrialPromoted records — receipt and promotion correlate without names');

        self::assertNull($router->subjectAttestationFor('no-such-trial'));
        $code = TrialWorkspace::materialize($root, 'w-code', $this->stub());
        file_put_contents($code->copy . '/src/B.php', "<?php\n");
        self::assertNull($router->subjectAttestationFor('w-code'), 'code attests nothing');
    }

    private function router(string $root): TrialRouter
    {
        return new TrialRouter($root, new TrialRunner(bwrap: $this->fakeBwrap($root)), $this->stub());
    }

    private function op(
        string $name,
        bool $mutating = true,
        bool $requiresConfirmation = false,
        Externality $externality = Externality::None,
    ): Operation {
        return new Operation(
            name: $name,
            description: 'a probe',
            handler: static fn (array $i): array => ['ok' => true],
            mutating: $mutating,
            requiresConfirmation: $requiresConfirmation,
            effects: new EffectProfile(
                mutation: $mutating ? Mutation::Persistent : Mutation::None,
                externality: $externality,
                reversibility: Reversibility::Compensatable,
                authority: Authority::WriteAsUser,
                subject: $mutating ? Subject::Configuration : Subject::None,
            ),
        );
    }

    private function fakeBwrap(string $root): string
    {
        $path = $root . '/fake-bwrap';
        file_put_contents($path, "#!/bin/sh\nexit 0\n");
        chmod($path, 0o755);

        return $path;
    }

    private function root(): string
    {
        $root = sys_get_temp_dir() . '/milpa-trial-' . bin2hex(random_bytes(4));
        mkdir($root . '/src', 0o777, true);
        file_put_contents($root . '/src/A.php', "<?php // a\n");
        $this->roots[] = $root;

        return $root;
    }

    private function stub(): string
    {
        return \dirname(__DIR__) . '/Fixtures/trial-stub-runner.php';
    }

    private static function rmrf(string $path): void
    {
        if (! is_dir($path)) {
            return;
        }
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $f) {
            $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
        }
        rmdir($path);
    }
}
