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
}
