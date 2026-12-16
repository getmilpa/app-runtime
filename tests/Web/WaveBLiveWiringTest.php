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

use Milpa\AppRuntime\Web\ComponentDeclarations;
use Milpa\AppRuntime\Web\CompositeHtmlRenderer;
use Milpa\AppRuntime\Web\GovernedActionOperationInvoker;
use Milpa\AppRuntime\Web\HouseReadings;
use Milpa\AppRuntime\Web\LivePlugin;
use Milpa\AppRuntime\Web\RegisteredHtmlRenderer;
use Milpa\AppRuntime\Web\ScreenDrafts;
use Milpa\AppRuntime\Web\ScreenPreviewRegistry;
use Milpa\AppRuntime\Web\ScreenTree;
use Milpa\Attributes\PluginMetadata;
use Milpa\Command\CommandProvider;
use Milpa\Command\Effect\EffectProfile;
use Milpa\Command\Effect\Externality;
use Milpa\Command\Effect\Mutation;
use Milpa\Command\Effect\Reversibility;
use Milpa\Command\Operation;
use Milpa\Container\DIContainer;
use Milpa\Interfaces\Di\DIContainerInterface;
use Milpa\Interfaces\Plugin\PluginInterface;
use Milpa\Live\Components\Dashboard\DashboardGridComponent;
use Milpa\Live\Contracts\Component\ComponentDefinitionInterface;
use Milpa\Live\Contracts\Component\ComponentRegistryInterface;
use Milpa\Live\Contracts\Security\CsrfGuardInterface;
use Milpa\Live\Contracts\Transport\StateTransferCodecInterface;
use Milpa\Live\Http\LiveEndpoint;
use Milpa\Live\Http\LiveHttpRequest;
use Milpa\Live\Rendering\ComponentRendererRegistry;
use Milpa\Live\ValueObjects\ActionContract;
use Milpa\Live\ValueObjects\ComponentContext;
use Milpa\Live\ValueObjects\ComponentContract;
use Milpa\Live\ValueObjects\InteractionRequest;
use Milpa\Live\ValueObjects\InteractionResult;
use Milpa\Live\ValueObjects\RenderRequest;
use Milpa\Live\ValueObjects\RenderTarget;
use Milpa\Live\ValueObjects\SecurityPrincipal;
use Milpa\Live\ValueObjects\StateSnapshot;
use Milpa\Runtime\Kernel;
use PHPUnit\Framework\TestCase;

/**
 * Verifies Wave B slice 4 wiring in `milpa/app-runtime` (greenhouse decisions/0650):
 * - All 20 built-in components (Library + WebLibrary) + renderers + HouseReadings + locale boot together.
 * - Built-in screens draft/preview out of the box while unconfigured custom types still fail closed.
 * - `ComponentDeclarations` reports `renderTargets` from `ComponentRendererRegistry` and projects `invokes`.
 * - `CompositeHtmlRenderer` propagates `layoutState` through nested containers.
 * - `GovernedActionOperationInvoker` enforces scopes, consent, and runs governed operations via `LiveEndpoint`.
 */
final class WaveBLiveWiringTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/milpa-waveb-' . bin2hex(random_bytes(8));
        mkdir($this->root, 0o777, true);
    }

    protected function tearDown(): void
    {
        if (!is_dir($this->root)) {
            return;
        }
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($it as $entry) {
            if ($entry->isDir()) {
                @rmdir($entry->getPathname());
            } else {
                @unlink($entry->getPathname());
            }
        }
        @rmdir($this->root);
    }

    public function testLivePluginBootsAll20BuiltinsHouseReadingsLocalePreviewsAndRenderTargets(): void
    {
        $container = new DIContainer();
        $kernel = Kernel::boot([
            'root' => $this->root,
            'container' => $container,
            'config' => [
                'live' => [
                    'secret' => str_repeat('s', 32),
                    'locale' => 'es',
                ],
            ],
            'plugins' => [LivePlugin::class],
        ]);
        $container->registerService(Kernel::class, $kernel);

        // 1. All 26 built-in types from Library + WebLibrary (including Dynamic UI v2 primitives) are declarable and rendered.
        $declarable = LivePlugin::declarableTypes();
        self::assertCount(26, $declarable);
        foreach ([...ScreenTree::CONTAINERS, 'brand-mark', 'code-block', 'content', 'state-machine', 'badge', 'callout', 'progress', 'tabs'] as $type) {
            self::assertArrayHasKey($type, $declarable);
        }

        // 2. HouseReadings is registered at boot.
        self::assertTrue($container->has(HouseReadings::class));
        self::assertInstanceOf(HouseReadings::class, $container->get(HouseReadings::class));

        // 3. ComponentDeclarations reports renderTargets from ComponentRendererRegistry.
        $catalogue = (new ComponentDeclarations($container))->catalogue('brand-mark');
        self::assertSame(1, $catalogue->total);
        self::assertSame(['html'], $catalogue->components[0]['renderTargets']);
        self::assertNotContains('renderTargets', $catalogue->components[0]['cannotSay']);

        // 4. Built-in components can be drafted & built in isolated preview immediately.
        $drafts = $container->get(ScreenDrafts::class);
        self::assertInstanceOf(ScreenDrafts::class, $drafts);
        $draft = $drafts->draft('sales', 'dashboard-panel', [
            'title' => 'Sales',
            'children' => [
                ['type' => 'metric-card', 'props' => ['title' => 'MRR', 'value' => '$12k']],
            ],
        ]);
        self::assertSame('dashboard-panel', $draft['definition']['type']);

        $previews = $container->get(ScreenPreviewRegistry::class);
        self::assertInstanceOf(ScreenPreviewRegistry::class, $previews);
        $codec = $container->get(StateTransferCodecInterface::class);
        self::assertInstanceOf(StateTransferCodecInterface::class, $codec);
        $env = $previews->build($draft['id'], $codec, 'dashboard-panel', $draft['definition']['props']);
        self::assertTrue($env->components->has('dashboard-panel'));
        self::assertTrue($env->components->has('metric-card'));
        self::assertNotNull($env->renderers->resolveFor('dashboard-panel', RenderTarget::HTML));
    }

    public function testCompositeHtmlRendererPropagatesLayoutStateIntoNestedContainers(): void
    {
        $container = new DIContainer();
        $kernel = Kernel::boot([
            'root' => $this->root,
            'container' => $container,
            'config' => ['live' => ['secret' => str_repeat('k', 32)]],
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

        $rendered = $composite->render(new DashboardGridComponent(), new RenderRequest(
            context: new ComponentContext('board'),
            props: [
                'layoutState' => ['status' => 'active'],
                'children' => [
                    [
                        'type' => 'dashboard-panel',
                        'props' => [
                            'title' => 'Filtered',
                            'children' => [
                                [
                                    'type' => 'data-table',
                                    'props' => [
                                        'columns' => [['key' => 'name', 'label' => 'Name'], ['key' => 'status', 'label' => 'Status']],
                                        'rows' => [
                                            ['id' => '1', 'name' => 'VisibleRow', 'status' => 'active'],
                                            ['id' => '2', 'name' => 'HiddenRow', 'status' => 'archived'],
                                        ],
                                        'filterBy' => ['state' => 'status', 'column' => 'status'],
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ));

        self::assertStringContainsString('VisibleRow', $rendered->output);
        self::assertStringNotContainsString('HiddenRow', $rendered->output);
    }

    public function testLiveEndpointInvokesGovernedOperationsWithScopeAndConsentGates(): void
    {
        $container = new DIContainer();
        $kernel = Kernel::boot([
            'root' => $this->root,
            'container' => $container,
            'config' => ['live' => ['secret' => str_repeat('z', 32)]],
            'plugins' => [LivePlugin::class, WaveBOperationTestPlugin::class],
        ]);
        $container->registerService(Kernel::class, $kernel);

        $registry = $container->get(ComponentRegistryInterface::class);
        self::assertInstanceOf(ComponentRegistryInterface::class, $registry);
        $component = new WaveBInvokingWidget();
        $registry->register('waveb-invoker', $component);

        $endpoint = $container->get(LiveEndpoint::class);
        self::assertInstanceOf(LiveEndpoint::class, $endpoint);
        $codec = $container->get(StateTransferCodecInterface::class);
        self::assertInstanceOf(StateTransferCodecInterface::class, $codec);
        $csrf = $container->get(CsrfGuardInterface::class);
        self::assertInstanceOf(CsrfGuardInterface::class, $csrf);

        $state = $component->mount([], new ComponentContext('w-1', route: '/live'));
        $token = $csrf->issueToken('sess-1', '/live');

        // 1. Missing operation scope -> 403
        $denied = $endpoint->handle(
            new LiveHttpRequest(method: 'POST', action: 'run', payload: ['item' => 'A'], stateEnvelope: $codec->encodeState($state), csrfToken: $token, sessionId: 'sess-1'),
            new SecurityPrincipal('u-1', ['milpa:component:waveb-invoker:run']),
        );
        self::assertSame(403, $denied->status);
        self::assertSame('missing_scope', $denied->body['error']);

        // 2. With both component + operation scope -> 200 and operationResult returned
        $ok = $endpoint->handle(
            new LiveHttpRequest(method: 'POST', action: 'run', payload: ['item' => 'A'], stateEnvelope: $codec->encodeState($state), csrfToken: $token, sessionId: 'sess-1'),
            new SecurityPrincipal('u-1', ['milpa:component:waveb-invoker:run', 'waveb:write']),
        );
        self::assertSame(200, $ok->status);
        self::assertSame(['processed' => 'A'], $ok->body['operationResult']);

        // 3. Operation requiring consent -> fail closed 428
        $consent = $endpoint->handle(
            new LiveHttpRequest(method: 'POST', action: 'danger', payload: [], stateEnvelope: $codec->encodeState($state), csrfToken: $token, sessionId: 'sess-1'),
            new SecurityPrincipal('u-1', ['milpa:component:waveb-invoker:danger', 'waveb:write']),
        );
        self::assertSame(428, $consent->status);
        self::assertSame('confirmation_required', $consent->body['error']);
    }
}

#[PluginMetadata(version: '0.1.0', author: 'Test', site: 'https://milpa.test', name: 'WaveBOpTest', type: 'App')]
final class WaveBOperationTestPlugin implements PluginInterface, CommandProvider
{
    public function __construct(private readonly DIContainerInterface $container)
    {
    }

    public function container(): DIContainerInterface
    {
        return $this->container;
    }

    public function boot(): void
    {
    }

    public function install(): void
    {
    }

    public function uninstall(): void
    {
    }

    public function enable(): void
    {
    }

    public function disable(): void
    {
    }

    public function operations(): array
    {
        return [
            new Operation(
                name: 'waveb:process',
                description: 'Processes an item.',
                handler: static fn (array $input): array => ['processed' => (string) ($input['item'] ?? '')],
                inputSchema: [
                    'type' => 'object',
                    'required' => ['item'],
                    'properties' => ['item' => ['type' => 'string']],
                ],
                scopes: ['waveb:write'],
                effects: EffectProfile::readOnly(),
            ),
            new Operation(
                name: 'waveb:destroy',
                description: 'Requires human confirmation.',
                handler: static fn (array $input): array => ['destroyed' => true],
                mutating: true,
                requiresConfirmation: true,
                scopes: ['waveb:write'],
                effects: new EffectProfile(Mutation::Persistent, Externality::None, Reversibility::Irreversible),
            ),
        ];
    }
}

final class WaveBInvokingWidget implements ComponentDefinitionInterface
{
    public static function contract(): ComponentContract
    {
        return new ComponentContract(
            name: 'waveb-invoker',
            contractVersion: '1.0.0',
            actions: [
                'run' => new ActionContract(summary: 'Run process', invokes: 'waveb:process', payload: ['item' => 'string']),
                'danger' => new ActionContract(summary: 'Run destroy', invokes: 'waveb:destroy', mutating: true),
            ],
        );
    }

    public function mount(array $props, ComponentContext $context): StateSnapshot
    {
        return new StateSnapshot($context->componentId, 'waveb-invoker', '1.0.0', ['ran' => false]);
    }

    public function handle(InteractionRequest $request): InteractionResult
    {
        return new InteractionResult(
            new StateSnapshot($request->componentId, 'waveb-invoker', '1.0.0', ['ran' => true]),
        );
    }
}
