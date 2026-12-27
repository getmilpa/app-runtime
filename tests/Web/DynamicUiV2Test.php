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

use Milpa\AppRuntime\Agent\PluginAuthoringPolicy;
use Milpa\AppRuntime\Agent\TrialWorkspace;
use Milpa\AppRuntime\Identity\ResidentSeat;
use Milpa\AppRuntime\Operations\TrialOperations;
use Milpa\AppRuntime\Tests\Fixtures\ApprovedPromotion;
use Milpa\AppRuntime\Web\ComponentWordGraph;
use Milpa\AppRuntime\Web\ComponentWordOperations;
use Milpa\AppRuntime\Web\ComponentWords;
use Milpa\AppRuntime\Web\Controllers\LiveAssetsController;
use Milpa\AppRuntime\Web\Controllers\LiveComponentPageController;
use Milpa\AppRuntime\Web\DeclaredScreensPageProvider;
use Milpa\AppRuntime\Web\LivePlugin;
use Milpa\AppRuntime\Web\RenderBudget;
use Milpa\AppRuntime\Web\ScreenStore;
use Milpa\AppRuntime\Web\ThemeOperations;
use Milpa\AppRuntime\Web\ThemeStore;
use Milpa\AppRuntime\Web\WebAssets;
use Milpa\Auth\Actor;
use Milpa\Auth\ActorType;
use Milpa\Auth\AuthContext;
use Milpa\Command\Operation;
use Milpa\Container\DIContainer;
use Milpa\Runtime\Kernel;
use Milpa\ToolRuntime\Contracts\ToolContext;
use Milpa\ToolRuntime\ToolDefinition;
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
#[CoversClass(DeclaredScreensPageProvider::class)]
#[CoversClass(RenderBudget::class)]
#[CoversClass(ScreenStore::class)]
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

        // Default page: canonical <html> theme attributes, zero theme morph style tag.
        $defaultHtml = $this->html($session, 'showcase');
        self::assertStringContainsString('data-theme="dark"', $defaultHtml);
        self::assertStringContainsString('data-density="comfortable"', $defaultHtml);
        self::assertStringContainsString('data-contrast="standard"', $defaultHtml);
        self::assertStringContainsString('data-nav-style="sidebar"', $defaultHtml);
        self::assertStringContainsString('data-reduced-motion="false"', $defaultHtml);
        self::assertStringNotContainsString('/theme.css', $defaultHtml);
        self::assertStringContainsString('role="progressbar"', $defaultHtml);
        self::assertStringContainsString('role="tablist"', $defaultHtml);

        // Morph theme via ui:theme:set.
        $morphed = $this->call($session, 'ui:theme:set', [
            'mode' => 'light',
            'density' => 'compact',
            'contrast' => 'high',
            'palette' => ['accentHue' => 150, 'accentChroma' => 'vivid'],
            'chrome' => ['navStyle' => 'rail', 'reducedMotion' => true],
        ]);
        self::assertTrue($morphed['ok'], json_encode($morphed) ?: '');
        self::assertFileExists($root . '/' . ThemeStore::PATH);
        foreach ($morphed['contrastReport'] as $pair) {
            self::assertTrue($pair['passes']);
        }

        // Live page immediately renders light mode + all five <html> attributes + layered WCAG-verified tokens.
        $morphedHtml = $this->html($session, 'showcase');
        self::assertStringContainsString('data-theme="light"', $morphedHtml);
        self::assertStringContainsString('data-density="compact"', $morphedHtml);
        self::assertStringContainsString('data-contrast="high"', $morphedHtml);
        self::assertStringContainsString('data-nav-style="rail"', $morphedHtml);
        self::assertStringContainsString('data-reduced-motion="true"', $morphedHtml);
        $css = ThemeStore::forRoot($root)->current()->toCss();
        self::assertStringContainsString('@layer milpa.tokens {', $css);
        self::assertStringContainsString('--dur-base: 0ms;', $css);
        self::assertStringContainsString('--stagger-base: 0ms;', $css);
        self::assertStringContainsString('/live/assets/theme.css?v=' . WebAssets::mark($css) . '"', $morphedHtml, 'a theme that changes is another file to the browser');
        self::assertSame($css, (string) (new LiveAssetsController(ThemeStore::forRoot($root)))->theme(new ServerRequest('GET', '/live/assets/theme.css'))->getBody());

        // Raw CSS injection via unknown key is refused.
        $refused = $this->call($session, 'ui:theme:set', ['rawCss' => 'body{background:red}']);
        self::assertFalse($refused['ok']);
        self::assertSame('invalid_theme', $refused['error']);

        // Reset restores default dark mode and removes the theme's file from the page.
        $reset = $this->call($session, 'ui:theme:reset', []);
        self::assertTrue($reset['ok']);
        self::assertFalse(is_file($root . '/' . ThemeStore::PATH));
        self::assertStringContainsString('data-theme="dark"', $this->html($session, 'showcase'));
        self::assertStringNotContainsString('/theme.css', $this->html($session, 'showcase'));

        // Trial promotion of config/theme.json enforces milpa:ui:theme scope.
        $trial = TrialWorkspace::materialize($root, 'theme', \dirname(__DIR__) . '/Fixtures/trial-stub-runner.php');
        $this->call($this->session($trial->copy), 'ui:theme:set', ['mode' => 'light', 'palette' => ['accentHue' => 210]]);
        self::assertEqualsCanonicalizing([ThemeStore::PATH, ThemeStore::PREVIOUS_PATH], array_keys($trial->diff()));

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

    public function testCoversGraphDepthBudgetThemeStoreEdgeCasesAndWordValidationPaths(): void
    {
        // 1. RenderBudget depth, node cap, and counter.
        $budget = new RenderBudget(maxDepth: 2, maxNodes: 2);
        $budget->enter(1);
        $budget->enter(2);
        self::assertSame(2, $budget->count());
        try {
            $budget->enter(3, 'deep');
            self::fail('Expected maxDepth failure.');
        } catch (\Milpa\AppRuntime\Web\InvalidScreenTree $e) {
            self::assertStringContainsString('maximum nesting depth', $e->getMessage());
        }
        try {
            $budget->enter(1, 'wide');
            self::fail('Expected maxNodes failure.');
        } catch (\Milpa\AppRuntime\Web\InvalidScreenTree $e) {
            self::assertStringContainsString('maximum expanded node budget', $e->getMessage());
        }

        // 2. ComponentWordGraph transitive 3-node cycle witness & MAX_DEPTH overflow.
        $threeCycle = [
            'w1' => ['composition' => ['type' => 'stack', 'props' => ['children' => [['type' => 'w2', 'props' => []]]]]],
            'w2' => ['composition' => ['type' => 'stack', 'props' => ['children' => [['type' => 'w3', 'props' => []]]]]],
            'w3' => ['composition' => ['type' => 'stack', 'props' => ['children' => [['type' => 'w1', 'props' => []]]]]],
        ];
        try {
            ComponentWordGraph::assertAcyclicAndBounded($threeCycle);
            self::fail('Expected 3-node cycle refusal.');
        } catch (\Milpa\AppRuntime\Web\InvalidScreenTree $e) {
            self::assertStringContainsString('->', $e->getMessage());
        }

        $deepWords = ['d0' => ['composition' => ['type' => 'badge', 'props' => ['label' => 'x']]]];
        for ($i = 1; $i <= 17; $i++) {
            $deepWords['d' . $i] = [
                'composition' => ['type' => 'stack', 'props' => ['children' => [['type' => 'd' . ($i - 1), 'props' => []]]]],
            ];
        }
        try {
            ComponentWordGraph::assertAcyclicAndBounded($deepWords);
            self::fail('Expected MAX_DEPTH refusal.');
        } catch (\Milpa\AppRuntime\Web\InvalidScreenTree $e) {
            self::assertStringContainsString('exceeding maximum depth', $e->getMessage());
        }
        self::assertContains('d2', ComponentWordGraph::dependentsOf('d0', array_slice($deepWords, 0, 3, true)));

        // 3. ThemeStore edge cases: summary, reset when absent, empty/corrupt file fallback, ui:theme:get.
        $root = $this->house();
        $store = ThemeStore::forRoot($root);
        self::assertFalse($store->reset());
        self::assertFalse($store->summary()['customized']);
        mkdir($root . '/config', 0o755, true);
        file_put_contents($root . '/config/theme.json', '');
        self::assertSame('dark', $store->current()->mode);
        file_put_contents($root . '/config/theme.json', '{invalid-json');
        self::assertSame('dark', $store->current()->mode);
        unlink($root . '/config/theme.json');

        $session = $this->session($root);
        $got = $this->call($session, 'ui:theme:get', []);
        self::assertTrue($got['ok']);
        self::assertFalse($got['customized']);
        self::assertArrayHasKey('tuiPalette', $got);

        // 4. ComponentWords validation edge cases: root visibleWhen, bad bindings/formatters/enums/defaults, raw $bind, usedBy.
        $invalidWords = [
            [
                'name' => 'bad-root-vis',
                'summary' => 'Invalid root visibleWhen.',
                'inputs' => ['a' => ['type' => 'string']],
                'composition' => ['type' => 'badge', 'visibleWhen' => ['isEmpty' => ''], 'props' => ['label' => '$a']],
            ],
            [
                'name' => 'bad-enum-empty',
                'summary' => 'Empty enum.',
                'inputs' => ['a' => ['type' => 'string', 'enum' => []]],
                'composition' => ['type' => 'badge', 'props' => ['label' => '$a']],
            ],
            [
                'name' => 'bad-enum-type',
                'summary' => 'Wrong enum type.',
                'inputs' => ['a' => ['type' => 'integer', 'enum' => ['str']]],
                'composition' => ['type' => 'badge', 'props' => ['label' => '$a']],
            ],
            [
                'name' => 'bad-default-type',
                'summary' => 'Wrong default type.',
                'inputs' => ['a' => ['type' => 'integer', 'default' => 'nope']],
                'composition' => ['type' => 'badge', 'props' => ['label' => '$a']],
            ],
            [
                'name' => 'bad-default-enum',
                'summary' => 'Default outside enum.',
                'inputs' => ['a' => ['type' => 'string', 'enum' => ['x'], 'default' => 'y']],
                'composition' => ['type' => 'badge', 'props' => ['label' => '$a']],
            ],
            [
                'name' => 'bad-bind-id',
                'summary' => 'Bad bind name.',
                'inputs' => ['a' => ['type' => 'string']],
                'composition' => ['type' => 'badge', 'props' => ['label' => ['$bind' => '123-bad']]],
            ],
            [
                'name' => 'bad-bind-key',
                'summary' => 'Unknown bind prop.',
                'inputs' => ['a' => ['type' => 'string']],
                'composition' => ['type' => 'badge', 'props' => ['label' => ['$bind' => 'a', 'extra' => 1]]],
            ],
            [
                'name' => 'bad-bind-fmt',
                'summary' => 'Unknown formatter.',
                'inputs' => ['a' => ['type' => 'string']],
                'composition' => ['type' => 'badge', 'props' => ['label' => ['$bind' => 'a', 'format' => 'eval']]],
            ],
            [
                'name' => 'bad-bind-opts',
                'summary' => 'Options not object.',
                'inputs' => ['a' => ['type' => 'string']],
                'composition' => ['type' => 'badge', 'props' => ['label' => ['$bind' => 'a', 'format' => 'upper', 'options' => ['list']]]],
            ],
            [
                'name' => 'bad-vis-pred',
                'summary' => 'Invalid predicate.',
                'inputs' => ['a' => ['type' => 'string']],
                'composition' => [
                    'type' => 'stack',
                    'props' => [
                        'children' => [
                            ['type' => 'badge', 'visibleWhen' => ['eval' => ['x']], 'props' => ['label' => '$a']],
                        ],
                    ],
                ],
            ],
            [
                'name' => 'bad-vis-shape',
                'summary' => 'Non-object predicate.',
                'inputs' => ['a' => ['type' => 'string']],
                'composition' => [
                    'type' => 'stack',
                    'props' => [
                        'children' => [
                            ['type' => 'badge', 'visibleWhen' => ['not-assoc'], 'props' => ['label' => '$a']],
                        ],
                    ],
                ],
            ],
            [
                'name' => 'bad-bind-array-prop',
                'summary' => 'Scalar bind into array prop.',
                'inputs' => ['a' => ['type' => 'string']],
                'composition' => ['type' => 'tabs', 'props' => ['tabs' => ['$bind' => 'a']]],
            ],
        ];

        foreach ($invalidWords as $bad) {
            $res = $this->call($session, 'component:define', $bad);
            self::assertFalse($res['ok'], $bad['name']);
        }

        // Raw $bind (without format) + numeric enum + usedBy().
        $rawBind = $this->call($session, 'component:define', [
            'name' => 'tier-metric',
            'summary' => 'Metric with raw $bind and numeric enum.',
            'inputs' => [
                'title' => ['type' => 'string'],
                'level' => ['type' => 'number', 'enum' => [1, 2, 3], 'default' => 1],
            ],
            'composition' => [
                'type' => 'metric-card',
                'props' => [
                    'title' => ['$bind' => 'title'],
                    'value' => ['$bind' => 'level'],
                ],
            ],
        ]);
        self::assertTrue($rawBind['ok'], json_encode($rawBind) ?: '');
        $compiled = \Milpa\AppRuntime\Web\ComponentWords::forRoot($root)->compile('tier-metric', ['title' => 'Tier', 'level' => 2.0]);
        self::assertSame(2.0, $compiled['props']['value']);
        self::assertSame(['words' => [], 'screens' => []], \Milpa\AppRuntime\Web\ComponentWords::forRoot($root)->usedBy('tier-metric'));

        // 5. CompositeHtmlRenderer evaluates live child visibleWhen against layoutState and request principal scopes.
        $declared = $this->call($session, 'screen:declare', [
            'name' => 'cond-live',
            'type' => 'stack',
            'props' => [
                'children' => [
                    ['type' => 'badge', 'visibleWhen' => ['eq' => [['var' => 'role'], 'coach']], 'props' => ['label' => 'CoachOnly']],
                    ['type' => 'badge', 'visibleWhen' => ['hasScope' => 'billing:admin'], 'props' => ['label' => 'AdminScopeOnly']],
                    ['type' => 'badge', 'props' => ['label' => 'AlwaysVisible']],
                ],
            ],
        ]);
        self::assertTrue($declared['ok'], json_encode($declared) ?: '');
        $anonHtml = $this->html($session, 'cond-live');
        self::assertStringContainsString('AlwaysVisible', $anonHtml);
        self::assertStringNotContainsString('CoachOnly', $anonHtml);
        self::assertStringNotContainsString('AdminScopeOnly', $anonHtml);

        if (class_exists(\Milpa\Auth\AuthContext::class)) {
            $controller = $session->get(LiveComponentPageController::class);
            self::assertInstanceOf(LiveComponentPageController::class, $controller);
            $adminRequest = (new ServerRequest('GET', '/live/page?component=cond-live'))
                ->withQueryParams(['component' => 'cond-live'])
                ->withAttribute('milpa.auth', \Milpa\Auth\AuthContext::authenticated(new \Milpa\Auth\Actor('admin-1', \Milpa\Auth\ActorType::User, ['billing:admin'])));
            $adminHtml = (string) $controller->show($adminRequest)->getBody();
            self::assertStringContainsString('AlwaysVisible', $adminHtml);
            self::assertStringContainsString('AdminScopeOnly', $adminHtml);
        }
    }

    public function testResidentSeatHoldsWordAndThemeScopesAndCanPromoteBothTrials(): void
    {
        self::assertContains(ComponentWordOperations::SCOPE, ResidentSeat::SCOPES);
        self::assertContains(ThemeOperations::SCOPE, ResidentSeat::SCOPES);

        $root = $this->house();
        $seatContext = new ToolContext('key:CCCC3333DDDD4444EEEE5555FFFF6666AAAA7777', 'cli', ResidentSeat::SCOPES);
        $policy = new PluginAuthoringPolicy($root);

        foreach ([
            ['component_define', [ComponentWordOperations::SCOPE]],
            ['component_forget', [ComponentWordOperations::SCOPE]],
            ['ui_theme_set', [ThemeOperations::SCOPE]],
            ['ui_theme_reset', [ThemeOperations::SCOPE]],
        ] as [$toolName, $scopes]) {
            $tool = new ToolDefinition($toolName, 'Dynamic UI v2 tool', [], static fn (): array => ['ok' => true], scopes: $scopes, mutating: true);
            self::assertTrue($policy->authorize($seatContext, $tool, [])->allowed, "{$toolName} must be allowed for a seated resident");
        }

        // Rehearse a house word + theme morph in trials and promote both using ONLY ResidentSeat::SCOPES.
        $wordTrial = TrialWorkspace::materialize($root, 'seatword', \dirname(__DIR__) . '/Fixtures/trial-stub-runner.php');
        $this->call($this->session($wordTrial->copy), 'component:define', [
            'name' => 'seat-badge',
            'summary' => 'Badge defined by seated resident.',
            'inputs' => ['label' => ['type' => 'string']],
            'composition' => ['type' => 'badge', 'props' => ['label' => '$label', 'tone' => 'accent']],
        ]);
        self::assertSame([ComponentWords::PATH], array_keys($wordTrial->diff()));

        $promote = (new TrialOperations(new DIContainer(), root: $root))->operations()[0];
        $wordPromoted = ($promote->handler)(
            ['workspace' => $wordTrial->id],
            null,
            ApprovedPromotion::of($seatContext, $root, $wordTrial->id),
        );
        self::assertTrue($wordPromoted['ok'], json_encode($wordPromoted) ?: '');

        $themeTrial = TrialWorkspace::materialize($root, 'seattheme', \dirname(__DIR__) . '/Fixtures/trial-stub-runner.php');
        $this->call($this->session($themeTrial->copy), 'ui:theme:set', ['mode' => 'light', 'palette' => ['accentHue' => 195]]);
        self::assertEqualsCanonicalizing([ThemeStore::PATH, ThemeStore::PREVIOUS_PATH], array_keys($themeTrial->diff()));

        $themePromoted = ($promote->handler)(
            ['workspace' => $themeTrial->id],
            null,
            ApprovedPromotion::of($seatContext, $root, $themeTrial->id),
        );
        self::assertTrue($themePromoted['ok'], json_encode($themePromoted) ?: '');
        self::assertSame('light', ThemeStore::forRoot($root)->current()->mode);
    }

    /**
     * An ordinary (non-reading-bound) house word that uses `visibleWhen: {"hasScope": ...}` evaluates
     * scopes per HTTP request instead of dropping the scoped child at `screen:declare` time, and fails
     * closed with 422 when the underlying house word changes version.
     */
    public function testOrdinaryHouseWordEvaluatesHasScopePerRequestAndFailsClosedOnWordVersionDrift(): void
    {
        $root = $this->house();
        $session = $this->session($root);

        $defined = $this->call($session, 'component:define', [
            'name' => 'claim-banner',
            'summary' => 'Claim header with an audit-only badge.',
            'inputs' => [
                'title' => ['type' => 'string'],
                'escalated' => ['type' => 'boolean', 'default' => false],
            ],
            'composition' => [
                'type' => 'stack',
                'props' => [
                    'direction' => 'vertical',
                    'gap' => 'sm',
                    'children' => [
                        [
                            'type' => 'badge',
                            'props' => ['label' => '$title', 'tone' => 'accent'],
                        ],
                        [
                            'type' => 'badge',
                            'visibleWhen' => ['hasScope' => 'claims:audit'],
                            'props' => ['label' => 'Audit Trail', 'tone' => 'warning'],
                        ],
                        [
                            'type' => 'badge',
                            'visibleWhen' => ['and' => [
                                ['hasScope' => 'claims:audit'],
                                ['eq' => [['var' => 'escalated'], true]],
                            ]],
                            'props' => ['label' => 'Escalated Audit', 'tone' => 'danger'],
                        ],
                    ],
                ],
            ],
        ]);
        self::assertTrue($defined['ok'], json_encode($defined) ?: '');

        $declared = $this->call($session, 'screen:declare', [
            'name' => 'claim-view',
            'type' => 'claim-banner',
            'props' => ['title' => 'Claim #42', 'escalated' => true],
        ]);
        self::assertTrue($declared['ok'], json_encode($declared) ?: '');

        // 1. Anonymous request hides audit badges.
        $anonHtml = $this->html($session, 'claim-view');
        self::assertStringContainsString('Claim #42', $anonHtml);
        self::assertStringNotContainsString('Audit Trail', $anonHtml);
        self::assertStringNotContainsString('Escalated Audit', $anonHtml);

        // 2. Member without `claims:audit` hides audit badges.
        $memberHtml = $this->htmlWithScopes($session, 'claim-view', ['claims:read']);
        self::assertStringContainsString('Claim #42', $memberHtml);
        self::assertStringNotContainsString('Audit Trail', $memberHtml);
        self::assertStringNotContainsString('Escalated Audit', $memberHtml);

        // 3. Auditor with `claims:audit` sees both the direct and compound `hasScope` badges.
        $auditHtml = $this->htmlWithScopes($session, 'claim-view', ['claims:read', 'claims:audit']);
        self::assertStringContainsString('Claim #42', $auditHtml);
        self::assertStringContainsString('Audit Trail', $auditHtml);
        self::assertStringContainsString('Escalated Audit', $auditHtml);

        // 4. Subsequent unprivileged request hides them again (no cross-request leak).
        $memberAgainHtml = $this->htmlWithScopes($session, 'claim-view', []);
        self::assertStringContainsString('Claim #42', $memberAgainHtml);
        self::assertStringNotContainsString('Audit Trail', $memberAgainHtml);

        // 5. Redefining the word bumps its version and causes the stale screen to fail closed (422).
        $redefined = $this->call($session, 'component:define', [
            'name' => 'claim-banner',
            'summary' => 'Claim header v2.',
            'inputs' => [
                'title' => ['type' => 'string'],
            ],
            'composition' => [
                'type' => 'badge',
                'props' => ['label' => '$title', 'tone' => 'success'],
            ],
        ]);
        self::assertTrue($redefined['ok'], json_encode($redefined) ?: '');
        self::assertSame(2, $redefined['version']);

        $controller = $session->get(LiveComponentPageController::class);
        self::assertInstanceOf(LiveComponentPageController::class, $controller);
        $staleResponse = $controller->show(
            (new ServerRequest('GET', '/live/page?component=claim-view'))
                ->withQueryParams(['component' => 'claim-view']),
        );
        self::assertSame(422, $staleResponse->getStatusCode());
        self::assertStringContainsString('claim-banner', (string) $staleResponse->getBody());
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
        return $this->htmlWithScopes($container, $screen, null);
    }

    /**
     * @param list<string>|null $scopes
     */
    private function htmlWithScopes(DIContainer $container, string $screen, ?array $scopes): string
    {
        $controller = $container->get(LiveComponentPageController::class);
        self::assertInstanceOf(LiveComponentPageController::class, $controller);
        $request = (new ServerRequest('GET', '/live/page?component=' . rawurlencode($screen)))
            ->withQueryParams(['component' => $screen]);
        if ($scopes !== null) {
            $request = $request->withAttribute(
                'milpa.auth',
                AuthContext::authenticated(new Actor('test-user', ActorType::User, $scopes)),
            );
        }
        $response = $controller->show($request);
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
