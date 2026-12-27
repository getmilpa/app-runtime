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

use Milpa\AppRuntime\Web\CompositeHtmlRenderer;
use Milpa\AppRuntime\Web\InvalidScreenTree;
use Milpa\AppRuntime\Web\LivePlugin;
use Milpa\AppRuntime\Web\RegisteredHtmlRenderer;
use Milpa\AppRuntime\Web\RepeatExpander;
use Milpa\AppRuntime\Web\ScreenStore;
use Milpa\AppRuntime\Web\ScreenTree;
use Milpa\Container\DIContainer;
use Milpa\Live\Components\Primitives\StackComponent;
use Milpa\Live\Contracts\Component\ComponentDefinitionInterface;
use Milpa\Live\Contracts\Component\ComponentRegistryInterface;
use Milpa\Live\Rendering\ComponentRendererRegistry;
use Milpa\Live\ValueObjects\ComponentContext;
use Milpa\Live\ValueObjects\RenderRequest;
use Milpa\Runtime\Kernel;
use PHPUnit\Framework\TestCase;

/**
 * Verifies the declarative `repeat` list primitive (greenhouse decisions/0675):
 * - Expands bounded item lists and bound `rows` into child components with `$item.<key>` / `$index`.
 * - Renders `empty` fallback when items are empty.
 * - Rejects non-containers, > MAX_ITEMS lists, and raw HTML markup keys fail-closed.
 */
final class RepeatListPrimitiveTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/milpa-repeat-' . bin2hex(random_bytes(5));
        mkdir($this->root, 0o775, true);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    public function testRepeatRendersItemsAndEmptyFallbackThroughCompositeHtmlRenderer(): void
    {
        $container = new DIContainer();
        $kernel = Kernel::boot([
            'root' => $this->root,
            'container' => $container,
            'config' => ['live' => ['secret' => str_repeat('r', 32)]],
            'plugins' => [LivePlugin::class],
        ]);
        $container->registerService(Kernel::class, $kernel);

        $renderers = $container->get(ComponentRendererRegistry::class);
        self::assertInstanceOf(ComponentRendererRegistry::class, $renderers);
        $registry = $container->get(ComponentRegistryInterface::class);
        self::assertInstanceOf(ComponentRegistryInterface::class, $registry);

        $composite = new CompositeHtmlRenderer(
            new RegisteredHtmlRenderer($renderers),
            static fn (string $type, array $props): ?ComponentDefinitionInterface => $registry->has($type) ? $registry->get($type) : null,
        );

        $rendered = $composite->render(new StackComponent(), new RenderRequest(
            context: new ComponentContext('orders-list'),
            props: [
                'repeat' => [
                    'as' => 'order',
                    'items' => [
                        ['id' => '101', 'status' => 'paid'],
                        ['id' => '102', 'status' => 'pending'],
                    ],
                    'template' => [
                        'type' => 'badge',
                        'props' => ['label' => 'Order #$order.id ($order.status) [#$index]'],
                    ],
                    'empty' => [
                        'type' => 'callout',
                        'props' => ['title' => 'Empty', 'body' => 'No orders yet'],
                    ],
                ],
            ],
        ));

        self::assertStringContainsString('Order #101 (paid) [#0]', $rendered->output);
        self::assertStringContainsString('Order #102 (pending) [#1]', $rendered->output);
        self::assertStringNotContainsString('No orders yet', $rendered->output);

        // Empty list renders `empty` fallback.
        $emptyRendered = $composite->render(new StackComponent(), new RenderRequest(
            context: new ComponentContext('orders-empty'),
            props: [
                'repeat' => [
                    'items' => [],
                    'template' => ['type' => 'badge', 'props' => ['label' => '$item.id']],
                    'empty' => ['type' => 'callout', 'props' => ['title' => 'Empty', 'body' => 'No orders yet']],
                ],
            ],
        ));
        self::assertStringContainsString('No orders yet', $emptyRendered->output);
    }

    public function testRepeatEnforcesContainerBoundsItemCapAndForbidsMarkupKeys(): void
    {
        // 1. Non-container rejected.
        $err1 = null;
        try {
            ScreenTree::validate('badge', [
                'label' => 'x',
                'repeat' => ['items' => [], 'template' => ['type' => 'badge', 'props' => ['label' => 'a']]],
            ], ['badge', 'stack']);
        } catch (InvalidScreenTree $e) {
            $err1 = $e;
        }
        self::assertInstanceOf(InvalidScreenTree::class, $err1);

        // 2. Exceeding MAX_ITEMS rejected.
        $tooMany = array_fill(0, RepeatExpander::MAX_ITEMS + 1, ['id' => 1]);
        $err2 = null;
        try {
            ScreenTree::validate('stack', [
                'repeat' => ['items' => $tooMany, 'template' => ['type' => 'badge', 'props' => ['label' => '$item.id']]],
            ], ['badge', 'stack']);
        } catch (InvalidScreenTree $e) {
            $err2 = $e;
        }
        self::assertInstanceOf(InvalidScreenTree::class, $err2);
        self::assertStringContainsString('maximum', $err2->getMessage());

        // 3. Raw HTML markup key in template rejected.
        $err3 = null;
        try {
            ScreenTree::validate('stack', [
                'repeat' => ['items' => [['x' => '1']], 'template' => ['type' => 'badge', 'props' => ['innerHtml' => '<script>1</script>']]],
            ], ['badge', 'stack']);
        } catch (InvalidScreenTree $e) {
            $err3 = $e;
        }
        self::assertInstanceOf(InvalidScreenTree::class, $err3);
        self::assertStringContainsString('markup', $err3->getMessage());
    }

    /** An item fills what a component says. Which component it is belongs to whoever declared the screen, at any depth. */
    public function testAnItemNeverChoosesAComponent(): void
    {
        $inner = static fn (string $label): array => [['type' => 'stack', 'props' => ['children' => [['type' => '$item.kind', 'props' => ['label' => $label]]]]]];
        $expanded = RepeatExpander::expand('stack', ['repeat' => [
            'items' => [['kind' => 'data-table']],
            'template' => ['type' => 'stack', 'props' => ['children' => $inner('$item.kind')]],
        ]]);

        self::assertSame([['type' => 'stack', 'props' => ['children' => $inner('data-table')]]], $expanded);
    }

    /** `$index` is the position, so no item can go by that name: its fields would be read as the number and a dot. */
    public function testAnItemCannotBeCalledIndex(): void
    {
        $repeat = static fn (string $as): array => ['repeat' => ['as' => $as, 'items' => [], 'template' => ['type' => 'badge']]];
        ScreenTree::validate('stack', $repeat('indexed'), ['badge', 'stack']);

        $this->expectExceptionObject(new InvalidScreenTree('props.repeat.as', 'repeat.as must be a valid identifier other than index'));
        ScreenTree::validate('stack', $repeat('index'), ['badge', 'stack']);
    }

    /** Raw markup has no name that passes, however it is written, and a name that only resembles one is not refused. */
    public function testNoSpellingOfRawMarkupPasses(): void
    {
        $refused = static function (string $key): bool {
            try {
                ScreenTree::validate('stack', ['repeat' => ['template' => ['type' => 'badge', 'props' => ['deep' => [[$key => 'x']]]]]], ['badge', 'stack']);
            } catch (InvalidScreenTree $error) {
                return str_contains($error->getMessage(), 'raw markup');
            }

            return false;
        };
        foreach (['html', 'HTML', 'innerHtml', 'childrenHtml', 'inner_html', 'bodyHTML'] as $key) {
            self::assertTrue($refused($key), $key);
        }
        foreach (['label', 'htmlFor', 'html5'] as $key) {
            self::assertFalse($refused($key), $key);
        }
    }

    /** The door a person and an agent use: what it refuses as a child it refuses repeated, and keeps nothing. */
    public function testWhatIsRefusedAsAChildIsRefusedRepeated(): void
    {
        $declare = $this->declareDoor();
        $wrong = [
            'who sees it' => [['type' => 'badge', 'props' => ['label' => 'x'], 'visibleWhen' => 'hasScope: orders:read'], 'visibleWhen'],
            'what it is' => [['type' => 'nobody-has-this', 'props' => []], 'type'],
            'what is inside' => [['type' => 'stack', 'props' => ['children' => [['type' => 'nobody-has-this']]]], 'props.children.0.type'],
            'what it needs' => [['type' => 'badge', 'props' => []], 'props.label'],
            'what the one inside needs' => [['type' => 'stack', 'props' => ['children' => [['type' => 'badge']]]], 'props.children.0.props.label'],
        ];
        foreach ($wrong as $which => [$part, $at]) {
            $places = [
                'props.children.0.' => ['children' => [$part]],
                'props.repeat.template.' => ['repeat' => ['template' => $part]],
                'props.repeat.empty.' => ['repeat' => ['template' => ['type' => 'badge', 'props' => ['label' => 'x']], 'empty' => $part]],
                'props.children.0.props.repeat.template.' => ['children' => [['type' => 'stack', 'props' => ['repeat' => ['template' => $part]]]]],
            ];
            foreach ($places as $place => $props) {
                $answer = $declare(['name' => 'orders', 'type' => 'stack', 'props' => $props]);
                self::assertSame([false, $place . $at], [$answer['ok'] ?? null, $answer['path'] ?? null], $which);
            }
        }
        self::assertFileDoesNotExist($this->root . '/' . ScreenStore::DEFAULT_PATH, 'nothing was kept');

        $fine = ['type' => 'badge', 'props' => ['label' => '$item.id'], 'visibleWhen' => ['hasScope' => 'orders:read']];
        self::assertTrue($declare(['name' => 'orders', 'type' => 'stack', 'props' => ['repeat' => ['items' => [['id' => '1']], 'template' => $fine]]])['ok'] ?? null, 'control');
        self::assertFileExists($this->root . '/' . ScreenStore::DEFAULT_PATH, 'control: this is where a screen is kept');
    }

    /** @return \Closure(array<string, mixed>): array<string, mixed> */
    private function declareDoor(): \Closure
    {
        $container = new DIContainer();
        $kernel = Kernel::boot(['root' => $this->root, 'container' => $container, 'config' => ['live' => ['secret' => str_repeat('r', 32)]], 'plugins' => [LivePlugin::class]]);
        $container->registerService(Kernel::class, $kernel);
        foreach ($kernel->plugins() as $plugin) {
            foreach ($plugin instanceof LivePlugin ? $plugin->operations() : [] as $operation) {
                if ($operation->name === 'screen:declare') {
                    return ($operation->handler)(...);
                }
            }
        }
        self::fail('screen:declare is not there');
    }

    /** What decides who sees a repeated part is judged when the screen is declared, as it is for any other part. */
    public function testWhoSeesARepeatedPartIsJudgedWhenItIsDeclared(): void
    {
        foreach (['template' => 'template', 'empty' => 'empty', 'template.props.children.0' => 'template'] as $at => $part) {
            $declare = static function (mixed $visibleWhen) use ($at, $part): void {
                $parts = ['template' => ['type' => 'badge'], 'empty' => ['type' => 'badge']];
                $judged = ['type' => 'badge', 'visibleWhen' => $visibleWhen];
                $parts[$part] = $at === $part ? $judged : ['type' => 'stack', 'props' => ['children' => [$judged]]];
                ScreenTree::validate('stack', ['repeat' => $parts], ['badge', 'stack']);
            };
            $declare(['hasScope' => 'orders:read']);
            foreach (['hasScope: orders:read', null, [], ['hasScopes' => 'orders:read']] as $wrong) {
                try {
                    $declare($wrong);
                    self::fail($at . ' accepted ' . json_encode($wrong, \JSON_THROW_ON_ERROR));
                } catch (InvalidScreenTree $error) {
                    self::assertSame('props.repeat.' . $at . '.visibleWhen', $error->path);
                }
            }
        }
    }
}
