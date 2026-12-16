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

use Milpa\AppRuntime\Agent\TrialWorkspace;
use Milpa\AppRuntime\Operations\TrialOperations;
use Milpa\AppRuntime\Tests\Fixtures\ApprovedPromotion;
use Milpa\AppRuntime\Web\ComponentWordGraph;
use Milpa\AppRuntime\Web\Controllers\LiveComponentPageController;
use Milpa\AppRuntime\Web\LivePlugin;
use Milpa\AppRuntime\Web\RenderBudget;
use Milpa\AppRuntime\Web\ThemeOperations;
use Milpa\AppRuntime\Web\ThemeStore;
use Milpa\Command\Operation;
use Milpa\Container\DIContainer;
use Milpa\Runtime\Kernel;
use Milpa\ToolRuntime\Contracts\ToolContext;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Verifies Dynamic UI v2 end-to-end in `milpa/app-runtime` (greenhouse decisions/0651):
 * - Word-in-word nested composition with defaults, enums, formatted `$bind` values, and `visibleWhen`.
 * - Tarjan SCC cycle refusal and anti-Billion-Laughs expansion budget enforcement.
 * - Blast-radius (`usedBy`) reporting across dependent words and screens.
 * - Governed `ui:theme:get` / `ui:theme:set` / `ui:theme:reset` with WCAG-verified live HTML morphing
 *   and scoped trial promotion (`milpa:ui:theme`).
 */
#[CoversClass(ComponentWordGraph::class)]
#[CoversClass(RenderBudget::class)]
#[CoversClass(ThemeStore::class)]
#[CoversClass(ThemeOperations::class)]
final class DynamicUiV2Test extends TestCase
{
    /** @var list<string> */
    private array $roots = [];

    protected function tearDown(): void
    {
        foreach ($this->roots as $root) {
            self::rmrf($root);
        }
    }

    public function testNestedWordsFormattedBindingsVisibleWhenAndBlastRadiusWorkEndToEnd(): void
    {
        $root = $this->house();
        $session = $this->session($root);

        // 1. Define leaf house word with enum, default, and badgeMap formatter.
        $pill = $this->call($session, 'component:define', [
            'name' => 'status-pill',
            'summary' => 'Semantic status badge mapped from raw status key.',
            'inputs' => [
                'status' => ['type' => 'string', 'enum' => ['active', 'overdue', 'paused']],
                'tone' => ['type' => 'string', 'default' => 'accent', 'enum' => ['accent', 'success', 'warning', 'danger']],
            ],
            'composition' => [
                'type' => 'badge',
                'props' => [
                    'label' => [
                        '$bind' => 'status',
                        'format' => 'badgeMap',
                        'options' => [
                            'map' => ['active' => 'Active', 'overdue' => 'Overdue', 'paused' => 'Paused'],
                        ],
                    ],
                    'tone' => '$tone',
                    'dot' => true,
                ],
            ],
        ]);
        self::assertTrue($pill['ok'], json_encode($pill) ?: '');

        // 2. Define composite house word nesting `status-pill` + formatted currency + conditional callout.
        $card = $this->call($session, 'component:define', [
            'name' => 'billing-summary',
            'summary' => 'Account billing card combining MRR, status pill, and conditional overdue warning.',
            'inputs' => [
                'account' => ['type' => 'string'],
                'mrr' => ['type' => 'number'],
                'status' => ['type' => 'string', 'enum' => ['active', 'overdue', 'paused']],
                'overdue' => ['type' => 'boolean', 'default' => false],
            ],
            'composition' => [
                'type' => 'stack',
                'props' => [
                    'direction' => 'vertical',
                    'gap' => 'md',
                    'children' => [
                        [
                            'type' => 'metric-card',
                            'props' => [
                                'title' => '$account',
                                'value' => ['$bind' => 'mrr', 'format' => 'currency', 'options' => ['currency' => 'USD']],
                            ],
                        ],
                        [
                            'type' => 'status-pill',
                            'props' => [
                                'status' => '$status',
                            ],
                        ],
                        [
                            'type' => 'callout',
                            'visibleWhen' => ['eq' => [['var' => 'overdue'], true]],
                            'props' => [
                                'title' => 'Payment overdue',
                                'body' => 'Update payment method.',
                                'tone' => 'danger',
                            ],
                        ],
                    ],
                ],
            ],
        ]);
        self::assertTrue($card['ok'], json_encode($card) ?: '');
        self::assertSame(2, $card['metrics']['depth']);
        self::assertSame(4, $card['metrics']['expandedNodes']);

        // 3. Declare screens with overdue=true and overdue=false (using default).
        $overdueScreen = $this->call($session, 'screen:declare', [
            'name' => 'acct-late',
            'type' => 'billing-summary',
            'props' => ['account' => 'Iron Gym', 'mrr' => 1250.5, 'status' => 'overdue', 'overdue' => true],
        ]);
        self::assertTrue($overdueScreen['ok'], json_encode($overdueScreen) ?: '');
        $lateHtml = $this->html($session, 'acct-late');
        self::assertStringContainsString('$1,250.50', $lateHtml);
        self::assertStringContainsString('Overdue', $lateHtml);
        self::assertStringContainsString('Payment overdue', $lateHtml);
        self::assertStringContainsString('role="alert"', $lateHtml);

        $healthyScreen = $this->call($session, 'screen:declare', [
            'name' => 'acct-ok',
            'type' => 'billing-summary',
            'props' => ['account' => 'Peak Club', 'mrr' => 890, 'status' => 'active'],
        ]);
        self::assertTrue($healthyScreen['ok'], json_encode($healthyScreen) ?: '');
        $okHtml = $this->html($session, 'acct-ok');
        self::assertStringContainsString('$890.00', $okHtml);
        self::assertStringContainsString('Active', $okHtml);
        self::assertStringNotContainsString('Payment overdue', $okHtml, 'visibleWhen=false omits conditional child');

        // 4. Enum violation refused cleanly at screen:declare.
        $badEnum = $this->call($session, 'screen:declare', [
            'name' => 'acct-bad',
            'type' => 'billing-summary',
            'props' => ['account' => 'Bad', 'mrr' => 10, 'status' => 'unknown'],
        ]);
        self::assertFalse($badEnum['ok']);
        self::assertSame('props.status', $badEnum['path']);

        // 5. Blast radius reports dependent word and both screens when forgetting status-pill.
        $forgotten = $this->call($session, 'component:forget', ['name' => 'status-pill']);
        self::assertTrue($forgotten['ok']);
        self::assertSame(['billing-summary'], $forgotten['usedBy']['words']);
        self::assertSame(['acct-late', 'acct-ok'], $forgotten['usedBy']['screens']);
    }

    public function testRefusesSelfCyclesTransitiveCyclesAndBillionLaughsBombsAtDefineTime(): void
    {
        $root = $this->house();
        $session = $this->session($root);

        // 1. Self-cycle refused with witness.
        $selfCycle = $this->call($session, 'component:define', [
            'name' => 'self-loop',
            'summary' => 'Attempted direct self-cycle.',
            'inputs' => ['title' => ['type' => 'string']],
            'composition' => [
                'type' => 'stack',
                'props' => [
                    'children' => [
                        ['type' => 'self-loop', 'props' => ['title' => '$title']],
                    ],
                ],
            ],
        ]);
        self::assertFalse($selfCycle['ok']);
        self::assertStringContainsString('cyclic component word reference', (string) ($selfCycle['reason'] ?? ''));

        // 2. Transitive cycle (word-a -> word-b -> word-a) refused cleanly.
        self::assertTrue($this->call($session, 'component:define', [
            'name' => 'word-b',
            'summary' => 'Leaf B.',
            'inputs' => ['label' => ['type' => 'string']],
            'composition' => ['type' => 'badge', 'props' => ['label' => '$label']],
        ])['ok']);

        self::assertTrue($this->call($session, 'component:define', [
            'name' => 'word-a',
            'summary' => 'Composes word-b.',
            'inputs' => ['label' => ['type' => 'string']],
            'composition' => [
                'type' => 'stack',
                'props' => ['children' => [['type' => 'word-b', 'props' => ['label' => '$label']]]],
            ],
        ])['ok']);

        $cycle = $this->call($session, 'component:define', [
            'name' => 'word-b',
            'summary' => 'Now tries to compose word-a.',
            'inputs' => ['label' => ['type' => 'string']],
            'composition' => [
                'type' => 'stack',
                'props' => ['children' => [['type' => 'word-a', 'props' => ['label' => '$label']]]],
            ],
        ]);
        self::assertFalse($cycle['ok']);
        self::assertStringContainsString('cyclic component word reference', (string) ($cycle['reason'] ?? ''));

        // 3. Anti-Billion-Laughs: doubling chain hits > 2500 nodes at level 12 and is refused.
        self::assertTrue($this->call($session, 'component:define', [
            'name' => 'bomb-0',
            'summary' => 'Base leaf.',
            'inputs' => ['x' => ['type' => 'string']],
            'composition' => ['type' => 'badge', 'props' => ['label' => '$x']],
        ])['ok']);

        $refusedAt = null;
        for ($i = 1; $i <= 13; $i++) {
            $prev = 'bomb-' . ($i - 1);
            $res = $this->call($session, 'component:define', [
                'name' => 'bomb-' . $i,
                'summary' => 'Doubles previous level.',
                'inputs' => ['x' => ['type' => 'string']],
                'composition' => [
                    'type' => 'stack',
                    'props' => [
                        'children' => [
                            ['type' => $prev, 'props' => ['x' => '$x']],
                            ['type' => $prev, 'props' => ['x' => '$x']],
                        ],
                    ],
                ],
            ]);
            if (!$res['ok']) {
                $refusedAt = $res;
                break;
            }
        }
        self::assertNotNull($refusedAt, 'Exponential word expansion must be refused before exhausting memory');
        self::assertStringContainsString('exceeding maximum budget', (string) ($refusedAt['reason'] ?? ''));
    }

    public function testSafeThemeMorphingRendersLayeredTokensAndPromotesOnlyWithThemeScope(): void
    {
        $root = $this->house();
        $session = $this->session($root);

        // Declare a screen exercising all 6 new primitives.
        $declared = $this->call($session, 'screen:declare', [
            'name' => 'showcase',
            'type' => 'stack',
            'props' => [
                'direction' => 'vertical',
                'children' => [
                    ['type' => 'badge', 'props' => ['label' => 'Beta', 'tone' => 'info']],
                    ['type' => 'callout', 'props' => ['title' => 'Tip', 'body' => 'All primitives wired.', 'tone' => 'tip']],
                    ['type' => 'progress', 'props' => ['label' => 'Completion', 'value' => 80, 'max' => 100]],
                    ['type' => 'tabs', 'props' => ['tabs' => [['id' => 'a', 'label' => 'A', 'content' => 'Tab A']]]],
                    ['type' => 'disclosure', 'props' => ['title' => 'Details', 'body' => 'Extra details', 'open' => true]],
                ],
            ],
        ]);
        self::assertTrue($declared['ok'], json_encode($declared) ?: '');

        // Default page: data-theme="dark", zero theme morph style tag.
        $defaultHtml = $this->html($session, 'showcase');
        self::assertStringContainsString('data-theme="dark"', $defaultHtml);
        self::assertStringNotContainsString('id="milpa-theme-morph"', $defaultHtml);
        self::assertStringContainsString('role="progressbar"', $defaultHtml);
        self::assertStringContainsString('role="tablist"', $defaultHtml);

        // Morph theme via ui:theme:set.
        $morphed = $this->call($session, 'ui:theme:set', [
            'mode' => 'light',
            'density' => 'compact',
            'contrast' => 'high',
            'palette' => ['accentHue' => 150, 'accentChroma' => 'vivid'],
            'chrome' => ['reducedMotion' => true],
        ]);
        self::assertTrue($morphed['ok'], json_encode($morphed) ?: '');
        self::assertFileExists($root . '/' . ThemeStore::PATH);
        foreach ($morphed['contrastReport'] as $pair) {
            self::assertTrue($pair['passes']);
        }

        // Live page immediately renders light mode + layered WCAG-verified tokens.
        $morphedHtml = $this->html($session, 'showcase');
        self::assertStringContainsString('data-theme="light"', $morphedHtml);
        self::assertStringContainsString('<style id="milpa-theme-morph">@layer milpa.tokens {', $morphedHtml);
        self::assertStringContainsString('--dur-base: 0ms;', $morphedHtml);

        // Raw CSS injection via unknown key is refused.
        $refused = $this->call($session, 'ui:theme:set', ['rawCss' => 'body{background:red}']);
        self::assertFalse($refused['ok']);
        self::assertSame('invalid_theme', $refused['error']);

        // Reset restores default dark mode and removes style tag.
        $reset = $this->call($session, 'ui:theme:reset', []);
        self::assertTrue($reset['ok']);
        self::assertFalse(is_file($root . '/' . ThemeStore::PATH));
        self::assertStringContainsString('data-theme="dark"', $this->html($session, 'showcase'));
        self::assertStringNotContainsString('id="milpa-theme-morph"', $this->html($session, 'showcase'));

        // Trial promotion of config/theme.json enforces milpa:ui:theme scope.
        $trial = TrialWorkspace::materialize($root, 'theme', \dirname(__DIR__) . '/Fixtures/trial-stub-runner.php');
        $this->call($this->session($trial->copy), 'ui:theme:set', ['mode' => 'light', 'palette' => ['accentHue' => 210]]);
        self::assertSame([ThemeStore::PATH], array_keys($trial->diff()));

        $promote = (new TrialOperations(new DIContainer(), root: $root))->operations()[0];
        try {
            ($promote->handler)(
                ['workspace' => $trial->id],
                null,
                ApprovedPromotion::of(new ToolContext(principal: 'agent', channel: 'cli', scopes: ['milpa:component:define']), $root, $trial->id),
            );
            self::fail('Expected theme promotion without milpa:ui:theme scope to be refused.');
        } catch (\RuntimeException $error) {
            self::assertStringContainsString(ThemeOperations::SCOPE, $error->getMessage());
        }

        $promoted = ($promote->handler)(
            ['workspace' => $trial->id],
            null,
            ApprovedPromotion::of(new ToolContext(principal: 'agent', channel: 'cli', scopes: [ThemeOperations::SCOPE]), $root, $trial->id),
        );
        self::assertTrue($promoted['ok'], json_encode($promoted) ?: '');
        self::assertSame('light', ThemeStore::forRoot($root)->current()->mode);
    }

    private function house(): string
    {
        $root = sys_get_temp_dir() . '/milpa-dynamic-ui-v2-' . bin2hex(random_bytes(8));
        mkdir($root, 0o777, true);
        $this->roots[] = $root;

        return $root;
    }

    private function session(string $root): DIContainer
    {
        $container = new DIContainer();
        $kernel = Kernel::boot([
            'root' => $root,
            'container' => $container,
            'config' => ['live' => ['secret' => str_repeat('m', 32)]],
            'plugins' => [LivePlugin::class],
        ]);
        $container->registerService(Kernel::class, $kernel);

        return $container;
    }

    /**
     * @param array<string, mixed> $arguments
     *
     * @return array<string, mixed>
     */
    private function call(DIContainer $container, string $operationName, array $arguments): array
    {
        $kernel = $container->get(Kernel::class);
        self::assertInstanceOf(Kernel::class, $kernel);
        foreach ($kernel->plugins() as $plugin) {
            if (!$plugin instanceof LivePlugin) {
                continue;
            }
            foreach ($plugin->operations() as $operation) {
                if ($operation instanceof Operation && $operation->name === $operationName) {
                    $result = ($operation->handler)($arguments);

                    return \is_array($result) ? $result : [];
                }
            }
        }

        self::fail("Operation '{$operationName}' not found on LivePlugin.");
    }

    private function html(DIContainer $container, string $screen): string
    {
        $controller = $container->get(LiveComponentPageController::class);
        self::assertInstanceOf(LiveComponentPageController::class, $controller);
        $response = $controller->show(
            (new ServerRequest('GET', '/live/page?component=' . rawurlencode($screen)))
                ->withQueryParams(['component' => $screen]),
        );
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());

        return (string) $response->getBody();
    }

    private static function rmrf(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($it as $entry) {
            if ($entry->isDir()) {
                @rmdir($entry->getPathname());
            } else {
                @unlink($entry->getPathname());
            }
        }
        @rmdir($dir);
    }
}
