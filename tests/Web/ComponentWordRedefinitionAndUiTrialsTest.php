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

namespace Milpa\AppRuntime\Tests\Web;

use Milpa\AppRuntime\Agent\TrialRouter;
use Milpa\AppRuntime\Agent\TrialRunner;
use Milpa\AppRuntime\Web\ComponentWords;
use Milpa\Command\Effect\Authority;
use Milpa\Command\Effect\EffectProfile;
use Milpa\Command\Effect\Externality;
use Milpa\Command\Effect\Mutation;
use Milpa\Command\Effect\Reversibility;
use Milpa\Command\Effect\Subject;
use Milpa\Command\Operation;
use PHPUnit\Framework\TestCase;

/**
 * Verifies Day-2 Dynamic UI v2 safety guarantees:
 * 1. Redefining a child house word re-validates every dependent parent word BEFORE writing and
 *    refuses fail-closed whenever a parent word would break at compile/render time.
 * 2. `component:define`, `screen:declare`, and `ui:theme:set` are composable inside a single open
 *    trial workspace (`TrialRouter::COMPOSABLE`) before one atomic promotion.
 */
final class ComponentWordRedefinitionAndUiTrialsTest extends TestCase
{
    /** @var list<string> */
    private array $roots = [];

    protected function tearDown(): void
    {
        foreach ($this->roots as $root) {
            self::rmrf($root);
        }
    }

    public function testRedefiningChildWordRefusesWhenDependentParentWordWouldBreak(): void
    {
        $root = $this->tempRoot();
        $words = ComponentWords::forRoot($root);
        $primitives = ['badge', 'dashboard-panel', 'stack'];

        $childOk = $words->define([
            'name' => 'status-pill',
            'summary' => 'Status badge.',
            'inputs' => [
                'label' => ['type' => 'string', 'required' => true],
                'tone' => ['type' => 'string', 'required' => true, 'enum' => ['success', 'warning', 'danger']],
            ],
            'composition' => [
                'type' => 'badge',
                'props' => ['label' => '$label', 'tone' => '$tone'],
            ],
        ], $primitives);
        self::assertTrue($childOk['ok']);

        $parentOk = $words->define([
            'name' => 'order-card',
            'summary' => 'Order card wrapping status-pill.',
            'inputs' => [
                'title' => ['type' => 'string', 'required' => true],
                'status' => ['type' => 'string', 'required' => true],
            ],
            'composition' => [
                'type' => 'dashboard-panel',
                'props' => [
                    'title' => '$title',
                    'children' => [
                        [
                            'type' => 'status-pill',
                            'props' => ['label' => '$status', 'tone' => 'success'],
                        ],
                    ],
                ],
            ],
        ], $primitives);
        self::assertTrue($parentOk['ok']);

        $snapshotBefore = (string) file_get_contents($root . '/' . ComponentWords::PATH);

        // 1) Adding a NEW required input breaks `order-card` -> refused fail-closed!
        $addRequired = $words->define([
            'name' => 'status-pill',
            'summary' => 'Status badge with required code.',
            'inputs' => [
                'label' => ['type' => 'string', 'required' => true],
                'tone' => ['type' => 'string', 'required' => true, 'enum' => ['success', 'warning', 'danger']],
                'code' => ['type' => 'string', 'required' => true],
            ],
            'composition' => [
                'type' => 'badge',
                'props' => ['label' => '$label', 'tone' => '$tone', 'size' => '$code'],
            ],
        ], $primitives);
        self::assertFalse($addRequired['ok']);
        self::assertStringContainsString('order-card', (string) $addRequired['reason']);
        self::assertStringStartsWith('dependent.order-card.', (string) $addRequired['path']);
        self::assertSame($snapshotBefore, (string) file_get_contents($root . '/' . ComponentWords::PATH));

        // 2) Removing an input (`tone`) that `order-card` passes -> refused fail-closed!
        $removeInput = $words->define([
            'name' => 'status-pill',
            'summary' => 'Status badge without tone.',
            'inputs' => [
                'label' => ['type' => 'string', 'required' => true],
            ],
            'composition' => [
                'type' => 'badge',
                'props' => ['label' => '$label'],
            ],
        ], $primitives);
        self::assertFalse($removeInput['ok']);
        self::assertStringContainsString('order-card', (string) $removeInput['reason']);
        self::assertStringContainsString('has no input «tone»', (string) $removeInput['reason']);
        self::assertSame($snapshotBefore, (string) file_get_contents($root . '/' . ComponentWords::PATH));

        // 3) Changing `label` type from string -> integer breaks parent's string `$status` binding -> refused!
        $changeType = $words->define([
            'name' => 'status-pill',
            'summary' => 'Status badge with integer label.',
            'inputs' => [
                'label' => ['type' => 'integer', 'required' => true],
                'tone' => ['type' => 'string', 'required' => true, 'enum' => ['success', 'warning', 'danger']],
            ],
            'composition' => [
                'type' => 'badge',
                'props' => ['label' => '$label', 'tone' => '$tone'],
            ],
        ], $primitives);
        self::assertFalse($changeType['ok']);
        self::assertStringContainsString('order-card', (string) $changeType['reason']);
        self::assertSame($snapshotBefore, (string) file_get_contents($root . '/' . ComponentWords::PATH));

        // 4) Narrowing `tone` enum to drop `'success'` breaks parent literal `'success'` -> refused!
        $narrowEnum = $words->define([
            'name' => 'status-pill',
            'summary' => 'Status badge without success.',
            'inputs' => [
                'label' => ['type' => 'string', 'required' => true],
                'tone' => ['type' => 'string', 'required' => true, 'enum' => ['warning', 'danger']],
            ],
            'composition' => [
                'type' => 'badge',
                'props' => ['label' => '$label', 'tone' => '$tone'],
            ],
        ], $primitives);
        self::assertFalse($narrowEnum['ok']);
        self::assertStringContainsString('order-card', (string) $narrowEnum['reason']);
        self::assertSame($snapshotBefore, (string) file_get_contents($root . '/' . ComponentWords::PATH));

        // 5) Backwards-compatible evolution (adding optional input WITH default) -> SUCCEEDS and compiles cleanly!
        $compatible = $words->define([
            'name' => 'status-pill',
            'summary' => 'Status badge with optional dot.',
            'inputs' => [
                'label' => ['type' => 'string', 'required' => true],
                'tone' => ['type' => 'string', 'required' => true, 'enum' => ['success', 'warning', 'danger']],
                'dot' => ['type' => 'boolean', 'required' => false, 'default' => true],
            ],
            'composition' => [
                'type' => 'badge',
                'props' => ['label' => '$label', 'tone' => '$tone', 'dot' => '$dot'],
            ],
        ], $primitives);
        self::assertTrue($compatible['ok']);
        self::assertSame(2, $compatible['version']);

        $compiled = $words->compile('order-card', ['title' => 'Order #1', 'status' => 'Paid']);
        self::assertSame('dashboard-panel', $compiled['type']);
        self::assertTrue($compiled['props']['children'][0]['props']['dot']);
    }

    public function testDynamicUiOperationsAreComposableInsideOneOpenTrialWorkspace(): void
    {
        $root = $this->tempRoot();
        $fakeBwrap = $root . '/fake-bwrap';
        file_put_contents($fakeBwrap, "#!/bin/sh\nexit 0\n");
        chmod($fakeBwrap, 0o755);
        $router = new TrialRouter($root, new TrialRunner($fakeBwrap), __FILE__);

        $defineOp = $this->uiOp('component:define');
        $declareOp = $this->uiOp('screen:declare');
        $themeOp = $this->uiOp('ui:theme:set');

        self::assertTrue($router->isComposable($defineOp));
        self::assertTrue($router->isComposable($declareOp));
        self::assertTrue($router->isComposable($themeOp));

        // Step 1: open composable trial via component:define(workspace="new")
        $plan1 = $router->planFor($defineOp, ['name' => 'pill', 'workspace' => 'new']);
        self::assertNotNull($plan1);
        $wsId = $plan1->workspace->id;

        // Step 2: reuse same workspace for screen:declare
        self::assertNull($router->workspaceError($declareOp, ['name' => 'board', 'workspace' => $wsId]));
        $plan2 = $router->planFor($declareOp, ['name' => 'board', 'workspace' => $wsId]);
        self::assertNotNull($plan2);
        self::assertSame($wsId, $plan2->workspace->id);

        // Step 3: reuse same workspace for ui:theme:set
        self::assertNull($router->workspaceError($themeOp, ['mode' => 'dark', 'workspace' => $wsId]));
        $plan3 = $router->planFor($themeOp, ['mode' => 'dark', 'workspace' => $wsId]);
        self::assertNotNull($plan3);
        self::assertSame($wsId, $plan3->workspace->id);
    }

    private function uiOp(string $name): Operation
    {
        return new Operation(
            name: $name,
            description: 'Test UI op',
            handler: static fn (): array => ['ok' => true],
            mutating: true,
            effects: new EffectProfile(
                Mutation::Persistent,
                Externality::None,
                Reversibility::Guaranteed,
                Authority::WriteAsUser,
                subject: Subject::Configuration,
                rollbackContract: 'reset',
            ),
        );
    }

    private function tempRoot(): string
    {
        $dir = sys_get_temp_dir() . '/milpa-ui-day2-' . bin2hex(random_bytes(5));
        mkdir($dir . '/config', 0o775, true);
        mkdir($dir . '/src', 0o775, true);
        file_put_contents($dir . '/composer.json', '{"name":"demo/app"}');
        $this->roots[] = $dir;

        return $dir;
    }

    private static function rmrf(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $entries = scandir($dir);
        if (!\is_array($entries)) {
            return;
        }
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $dir . '/' . $entry;
            if (is_dir($path)) {
                self::rmrf($path);
            } else {
                @unlink($path);
            }
        }
        @rmdir($dir);
    }
}
