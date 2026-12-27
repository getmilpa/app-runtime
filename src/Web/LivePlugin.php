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

namespace Milpa\AppRuntime\Web;

use Milpa\AppRuntime\Agent\HouseRouteObserver;
use Milpa\AppRuntime\Agent\TrialRunner;
use Milpa\AppRuntime\Readiness\ReadinessChecks;
use Milpa\AppRuntime\Support\Capabilities;
use Milpa\AppRuntime\Web\Controllers\LiveAssetsController;
use Milpa\AppRuntime\Web\Controllers\LiveComponentPageController;
use Milpa\AppRuntime\Web\Controllers\LiveController;
use Milpa\AppRuntime\Web\Controllers\MountedScreenController;
use Milpa\Attributes\PluginMetadata;
use Milpa\Command\CommandProvider;
use Milpa\Http\HttpMethod;
use Milpa\Http\Routing\HandlerReference;
use Milpa\Http\Routing\Route;
use Milpa\Interfaces\Di\DIContainerInterface;
use Milpa\Interfaces\Event\MilpaEventDispatcherInterface;
use Milpa\Interfaces\Plugin\PluginInterface;
use Milpa\Live\Adapters\Alpine\AlpineRuntimeAdapter;
use Milpa\Live\Components\Autocomplete\AutocompleteComponent;
use Milpa\Live\Components\Dashboard\DataTableComponent;
use Milpa\Live\Components\Dashboard\MetricCardComponent;
use Milpa\Live\Components\Library;
use Milpa\Live\Components\StateMachineComponent;
use Milpa\Live\Components\WebLibrary;
use Milpa\Live\Contracts\Component\ComponentDefinitionInterface;
use Milpa\Live\Contracts\Data\DataSourceRegistryInterface;
use Milpa\Live\DataSource\ArrayDataSource;
use Milpa\Live\DataSource\InMemoryDataSourceRegistry;
use Milpa\Live\Contracts\Component\ComponentRegistryInterface;
use Milpa\Live\Contracts\Security\CsrfGuardInterface;
use Milpa\Live\Contracts\Transport\StateTransferCodecInterface;
use Milpa\Live\Http\LiveBoot;
use Milpa\AppRuntime\Live\PresentationOverrideStore;
use Milpa\AppRuntime\Operations\PresentationOverrideOperations;
use Milpa\Live\Assets\ComponentAssetOrchestrator;
use Milpa\Live\Assets\ComponentMessages;
use Milpa\Live\Http\LiveEndpoint;
use Milpa\Live\Rendering\AutocompleteHtmlRenderer;
use Milpa\Live\Rendering\BrandMarkHtmlRenderer;
use Milpa\Live\Rendering\CodeBlockHtmlRenderer;
use Milpa\Live\Rendering\ComponentRendererRegistry;
use Milpa\Live\ValueObjects\RenderTarget;
use Milpa\Live\Rendering\DashboardHtmlRenderer;
use Milpa\Live\Rendering\FormPrimitiveHtmlRenderer;
use Milpa\Live\Rendering\ContentHtmlRenderer;
use Milpa\Live\Rendering\PrimitivesHtmlRenderer;
use Milpa\Live\Rendering\StateMachineHtmlRenderer;
use Milpa\Live\Runtime\InMemoryComponentRegistry;
use Milpa\Live\Security\ContractInteractionAuthorizer;
use Milpa\Live\Security\FileNonceStore;
use Milpa\Live\Security\HmacCsrfGuard;
use Milpa\Live\Security\HmacStateSigner;
use Milpa\Live\Security\SignedXhtmlStateTransferCodec;
use Milpa\Live\Support\ClientRuntime;
use Milpa\Live\Support\DesignTokens;
use Milpa\Live\Support\ComponentStyles;
use Milpa\Live\Transport\XhtmlStateTransferCodec;
use Milpa\Runtime\Config;
use Milpa\Runtime\Http\RouteProviderInterface;

/**
 * THE ONE DOOR of the live wire (greenhouse decisions/0083): mounts `POST /live` on the
 * {@see LiveEndpoint} and serves the three client files, built once from the app's own config.
 *
 * `milpa/live` and `milpa/live-web` ship every piece — the components, the endpoint, the signed
 * state codec, the CSRF guard, the nonce store, the renderers, the runtimes — and nothing mounted
 * them in a fresh app (evidence/0320, RED: `POST /live` 404). This plugin is the assembly, owned by
 * the runtime that already owns the app's identity ({@see \Milpa\AppRuntime\Auth\LivePrincipal}) and
 * its other web surface ({@see BoardPlugin}), so the loop closes the same way in every app instead
 * of being rebuilt by hand per host — the shape decisions/0059 chose for the gate.
 *
 * FAIL CLOSED WITHOUT A SECRET. The HMAC secret signs the state the client echoes back; an app that
 * has not set `live.secret` gets NO live routes, never a generated or default secret: a secret nobody
 * chose is a secret nobody can rotate. It belongs in the secrets overlay (`provider:declare`), the house's
 * place for secrets (decisions/0569), not in a versioned config file.
 *
 * ONE EXCEPTION, AND IT SERVES NOBODY (greenhouse evidence/1211, H1; Rod, 2026-11-11). A confined
 * process — a trial, a route observation, a boot candidate — cannot read the house's secret: it is
 * masked from code nobody applied. There the wire boots with a key of that process's own, random, in
 * memory only, dead with the process: nothing it signs leaves the process, and what a trial promotes
 * (`config/screens.json`) does not depend on it. Without it, `screen:declare` was refused in every trial.
 * Outside a confined process nothing changes: no secret, no routes.
 *
 * This used to promise «a boot-time notice» as well, and there was none: `boot()` returned in silence,
 * while the screen operations were still offered and refused with «the registry is not mounted» — the
 * symptom, not the fix. The notice is now delivered where someone reads it: the refusal of any screen
 * operation names the missing secret ({@see self::whyUnmounted()}, greenhouse evidence/0995).
 *
 * Config (`config/app.php`):
 *   'live' => [
 *       'secret'     => '…32+ random bytes…',   // required — signs state and CSRF tokens
 *       'route'      => '/live',                // optional
 *       'nonce_path' => 'var/live-nonces.json', // optional, relative to the app root
 *       'components' => [ 'data-table' => \Milpa\Live\Components\Dashboard\DataTableComponent::class, … ], // optional; the dashboard set by default
 *       'screens_path' => 'config/screens.json',  // optional (this is the default); versioned, so a trial promotes it (decisions/0463)
 *   ]
 */
#[PluginMetadata(version: '0.1.0', author: 'Rodrigo Vicente - TeamX Agency', site: 'https://teamx.agency', name: 'Live', type: 'Web')]
final class LivePlugin implements PluginInterface, RouteProviderInterface, CommandProvider
{
    public const DEFAULT_ROUTE = '/live';

    public const DEFAULT_NONCE_PATH = 'var/live-nonces.json';

    /** The contract names {@see DashboardHtmlRenderer} renders — its own list is private, so the door names them once here. */
    private const DASHBOARD_CONTRACTS = [
        'dashboard-shell', 'dashboard-sidebar', 'dashboard-main', 'dashboard-topbar', 'dashboard-grid',
        'dashboard-panel', 'dashboard-page-header', 'dashboard-action-button', 'dashboard-alert-list',
        'metric-card', 'data-table',
    ];

    /**
     * All built-in component definitions shipped by `milpa/live` and `milpa/live-web`, derived from
     * their {@see \Milpa\Live\Contracts\Component\DeclaresComponents} libraries so `LivePlugin`,
     * `ScreenOperations`, and `ScreenDraftFeature` share a single source of truth (greenhouse
     * decisions/0327, 0650).
     *
     * @return array<string, class-string<ComponentDefinitionInterface>>
     */
    public static function declarableTypes(): array
    {
        $types = [];
        foreach ((new Library())->declaredComponents() as $class) {
            if (class_exists($class) && is_subclass_of($class, ComponentDefinitionInterface::class)) {
                $types[$class::contract()->name] = $class;
            }
        }
        if (class_exists(WebLibrary::class)) {
            foreach ((new WebLibrary())->declaredComponents() as $class) {
                if (class_exists($class) && is_subclass_of($class, ComponentDefinitionInterface::class)) {
                    $types[$class::contract()->name] = $class;
                }
            }
        }

        return $types;
    }

    private ?string $route = null;

    public function __construct(private readonly DIContainerInterface $container)
    {
    }

    public function container(): DIContainerInterface
    {
        return $this->container;
    }

    /**
     * Builds the door once from config; registers the endpoint, its parts and the controllers in the
     * container so a page can issue its {@see LiveBoot} with the SAME codec and guard the endpoint
     * verifies against.
     */
    public function boot(): void
    {
        $this->saysWhetherItMounted();
        if (! class_exists(LiveEndpoint::class)) {
            return; // milpa/live-web is not installed: no live wire, and nothing pretends there is one
        }
        $live = $this->config();
        $secret = $this->secret();
        if ($secret === null) {
            return; // fail closed: no secret, no routes (see the class docblock)
        }
        $declaredRoute = $live['route'] ?? null;
        $route = \is_string($declaredRoute) && $declaredRoute !== '' ? $declaredRoute : self::DEFAULT_ROUTE;
        $noncePath = \is_string($live['nonce_path'] ?? null) ? $live['nonce_path'] : self::DEFAULT_NONCE_PATH;
        $noncePath = str_starts_with($noncePath, '/') ? $noncePath : $this->root() . '/' . $noncePath;
        @mkdir(\dirname($noncePath), 0o777, true);

        // GET and POST are one live wire. They must resolve presentation through the same authorized
        // override ledger and language, otherwise the first action silently reverts the page's look or words.
        $locale = \is_string($live['locale'] ?? null) ? (string) $live['locale'] : ComponentMessages::DEFAULT_LOCALE;
        $dispatcher = $this->container->getContainer()->has(MilpaEventDispatcherInterface::class)
            ? $this->container->get(MilpaEventDispatcherInterface::class)
            : null;
        $dispatcher = $dispatcher instanceof MilpaEventDispatcherInterface ? $dispatcher : null;

        // Ensure the shared readings registry exists before any later plugin registers into it (decisions/0484, 0650).
        HouseReadings::in($this->container);

        $codec = new SignedXhtmlStateTransferCodec(new XhtmlStateTransferCodec(), new HmacStateSigner($secret), new FileNonceStore($noncePath));
        $csrf = new HmacCsrfGuard($secret);
        $components = $this->components($live);
        $dashboard = new DashboardHtmlRenderer(new AlpineRuntimeAdapter(), $codec, dispatcher: $dispatcher, locale: $locale);
        $autocomplete = new AutocompleteHtmlRenderer(new AlpineRuntimeAdapter(), $codec, dispatcher: $dispatcher, locale: $locale);
        $form = new FormPrimitiveHtmlRenderer(new AlpineRuntimeAdapter(), $codec, dispatcher: $dispatcher);
        // `StateMachineHtmlRenderer` ships in milpa/live-web only from the version that added it (decisions/0164);
        // guard its use so a newer app-runtime still BOOTS against an older live-web instead of a hard fatal —
        // graceful degradation, a state-machine screen simply has no renderer there. The dashboard, autocomplete
        // and form renderers predate it, so they are unconditional.
        $stateMachine = class_exists(StateMachineHtmlRenderer::class)
            ? new StateMachineHtmlRenderer(new AlpineRuntimeAdapter(), $codec, locale: $locale)
            : null;
        // Dispatch to a renderer by the component's contract type (greenhouse decisions/0164): the shipped
        // renderers are each single-family and throw for the rest, so the page controller cannot hold one for
        // every component. The endpoint re-renders after an action by the SAME key — the state snapshot's
        // componentName IS the contract name — so both are wired from one pass: a new component type is served
        // on GET and round-trips faithfully on POST.
        $byContract = [
            'autocomplete' => $autocomplete,
            'input' => $form, 'textarea' => $form, 'select' => $form, 'checkbox' => $form,
        ];
        if ($stateMachine !== null) {
            $byContract['state-machine'] = $stateMachine;
        }
        if (class_exists(BrandMarkHtmlRenderer::class)) {
            $byContract['brand-mark'] = new BrandMarkHtmlRenderer();
        }
        if (class_exists(CodeBlockHtmlRenderer::class)) {
            $byContract['code-block'] = new CodeBlockHtmlRenderer();
        }
        // `content` ships in milpa/live-web from 0.31 (decisions/0464); an older live-web still boots, and a
        // content screen simply has no renderer there — the same degradation as state-machine above.
        if (class_exists(ContentHtmlRenderer::class)) {
            $byContract['content'] = new ContentHtmlRenderer($locale);
        }
        if (class_exists(PrimitivesHtmlRenderer::class)) {
            $primitivesRenderer = new PrimitivesHtmlRenderer(new AlpineRuntimeAdapter(), $codec, dispatcher: $dispatcher);
            foreach (PrimitivesHtmlRenderer::SUPPORTED as $primitiveContract) {
                $byContract[$primitiveContract] = $primitivesRenderer;
            }
        }
        $registeredRenderers = $this->container->has(ComponentRendererRegistry::class)
            ? $this->container->get(ComponentRendererRegistry::class)
            : new ComponentRendererRegistry();
        if (! $registeredRenderers instanceof ComponentRendererRegistry) {
            throw new \LogicException('LivePlugin requires the per-component renderer registry');
        }
        $renderProps = [];
        foreach (self::DASHBOARD_CONTRACTS as $contract) {
            $byContract[$contract] ??= $dashboard;
        }
        foreach ($byContract as $contract => $renderer) {
            if ($registeredRenderers->resolveFor($contract, RenderTarget::HTML) === null) {
                $registeredRenderers->registerFor($contract, $renderer);
            }
            $renderProps[$contract] = ['endpoint' => $route];
        }
        if (! $this->container->has(ComponentRendererRegistry::class)) {
            $this->container->registerService(ComponentRendererRegistry::class, $registeredRenderers);
        }
        $words = ComponentWords::forRoot($this->root());
        $this->container->registerService(ComponentWords::class, $words);
        $screens = new ScreenComponents($components->registry, $registeredRenderers, $this->screenStore(), $words);
        $this->container->registerService(ScreenComponents::class, $screens);
        $pageRenderer = new CompositeHtmlRenderer(
            new RegisteredHtmlRenderer($registeredRenderers),
            fn (string $type, array $props): ?ComponentDefinitionInterface => $type === 'autocomplete'
                && $components->registry->has($type)
                && $components->registry->get($type)::class === AutocompleteComponent::class
                ? $this->autocompleteFor($props)
                : ($components->registry->has($type) ? $components->registry->get($type) : null),
        );
        $assets = new ComponentAssetOrchestrator(overrides: $this->overrideStore());
        $endpoint = new LiveEndpoint(
            components: $screens,
            codec: $codec,
            authorizer: new ContractInteractionAuthorizer($components->registry),
            csrf: $csrf,
            route: $route,
            renderers: $registeredRenderers,
            renderProps: $renderProps,
            dispatcher: $dispatcher,
            assetOrchestrator: $assets,
            locale: $locale,
            operationInvoker: new GovernedActionOperationInvoker($this->container),
            componentAssetsPrefix: $route . ComponentFiles::SEGMENT,
        );

        $this->container->registerService(StateTransferCodecInterface::class, $codec);
        $this->container->registerService(CsrfGuardInterface::class, $csrf);
        if (! $this->container->has(ComponentRegistryInterface::class)) {
            $this->container->registerService(ComponentRegistryInterface::class, $screens);
        }
        $this->container->registerService(DashboardHtmlRenderer::class, $dashboard);
        $this->container->registerService(LiveEndpoint::class, $endpoint);
        $this->container->registerService(LiveController::class, new LiveController($endpoint, (bool) ($live['anonymous'] ?? false)));
        // The shipped interactive render path: a page that carries ownership by construction (decisions/0092).
        // The app owns DATA via a registered LivePageProvider; the framework owns OWNERSHIP via LiveRender.
        $appProvider = $this->container->has(LivePageProvider::class) ? $this->container->get(LivePageProvider::class) : null;
        $declaredScreens = new DeclaredScreensPageProvider(
            ScreenStore::fromConfig($live, $this->root()),
            // Resolved per request, not at boot: the plugin that owns a bound entity may boot after this one.
            fn (string $id): ?object => $this->container->has($id) ? $this->serviceObject($id) : null,
            new ScreenCompiler(static fn (): ScreenComponents => $screens, $words, $this->readings(...)),
        );
        // The runtime always serves the screens the agent declared at runtime (decisions/0158). When the app
        // owns no provider, that IS the provider (registered, so `screen:declare`'d screens are served with
        // zero wiring). When the app DID register one, the container forbids replacing it (decisions/0157), so
        // the two are chained INTO the page controller — the plugin's own fresh service — instead: the app's
        // provider first, the declared screens filling in only what it declines (decisions/0159, the chain).
        if ($appProvider instanceof LivePageProvider) {
            $provider = new ChainedLivePageProvider($appProvider, $declaredScreens);
        } else {
            $provider = $declaredScreens;
            $this->container->registerService(LivePageProvider::class, $declaredScreens);
        }
        $themeStore = $this->themeStore();
        $this->container->registerService(ThemeStore::class, $themeStore);
        $embedAuthorization = (bool) ($live['embed_authorization'] ?? true);
        $this->container->registerService(
            LiveComponentPageController::class,
            new LiveComponentPageController(
                $screens,
                $pageRenderer,
                $csrf,
                $route,
                $provider,
                $this->layoutStateStore(),
                // The language this house's live pages are read in. Declared, not sniffed from the
                // request: a house serves the language it chose, and a component that has not been
                // translated into it falls back per key rather than per page.
                $locale,
                $assets,
                themeStore: $themeStore,
                embedAuthorization: $embedAuthorization,
            ),
        );
        // A DECLARED SCREEN ANSWERS AT THE ROUTE IT NAMES (greenhouse decisions/0567 §3): the same page controller,
        // told which screen a path is.
        $pages = $this->container->get(LiveComponentPageController::class);
        if ($pages instanceof LiveComponentPageController) {
            $this->container->registerService(MountedScreenController::class, new MountedScreenController($this->screenStore(), $pages));
        }
        ScreenDraftFeature::boot($this->container, $screens, $this->root(), $route, $secret, $this->overrideStore(), $themeStore, $words);
        $previews = $this->container->get(ScreenPreviewRegistry::class);
        // Every wire that renders a component of this house: the live one, the review, and the isolated previews.
        $this->container->registerService(LiveAssetsController::class, new LiveAssetsController($themeStore, new ComponentFiles(
            $assets,
            $screens->contracts(...),
            static fn (): array => [ScreenReviewComponent::contract()],
            $previews->contracts(...),
        )));
        $this->route = $route;
    }

    /** Issues the boot a page embeds — the same guard the endpoint verifies, or null when the door is not mounted. */
    public function bootFor(?string $authorization = null): ?LiveBoot
    {
        if ($this->route === null || ! $this->container->has(CsrfGuardInterface::class)) {
            return null;
        }
        $csrf = $this->container->get(CsrfGuardInterface::class);

        return $csrf instanceof CsrfGuardInterface ? LiveBoot::issue($csrf, $this->route, $authorization) : null;
    }

    /**
     * The endpoint and the three client files — or nothing at all when the door is not mounted.
     *
     * @return list<Route>
     */
    public function routes(): array
    {
        if ($this->route === null) {
            return [];
        }
        $urls = ClientRuntime::defaultUrls();

        $routes = [
            new Route(path: $this->route . '/review', methods: [HttpMethod::GET, HttpMethod::POST], name: 'live.review', handler: new HandlerReference(\Milpa\AppRuntime\Web\Controllers\ScreenReviewController::class, 'show')),
            new Route(path: $this->route . '/preview', methods: [HttpMethod::GET, HttpMethod::POST], name: 'live.preview', handler: new HandlerReference(\Milpa\AppRuntime\Web\Controllers\ScreenPreviewController::class, 'handle')),
            new Route(path: $this->route, methods: HttpMethod::POST, name: 'live', handler: new HandlerReference(LiveController::class, 'handle')),
            new Route(path: $this->route . '/page', methods: HttpMethod::GET, name: 'live.page', handler: new HandlerReference(LiveComponentPageController::class, 'show')),
            new Route(path: $urls[ClientRuntime::LOCAL], methods: HttpMethod::GET, name: 'live.runtime.local', handler: new HandlerReference(LiveAssetsController::class, 'local')),
            new Route(path: $urls[ClientRuntime::REMOTE], methods: HttpMethod::GET, name: 'live.runtime.remote', handler: new HandlerReference(LiveAssetsController::class, 'remote')),
            new Route(path: $urls[ClientRuntime::ALPINE], methods: HttpMethod::GET, name: 'live.runtime.alpine', handler: new HandlerReference(LiveAssetsController::class, 'alpine')),
        ];
        $design = DesignTokens::urls($this->route . '/assets');
        $design[ComponentStyles::FILE] = ComponentStyles::url($this->route . '/assets');
        $design[WebAssets::LIVE_PAGE] = $this->route . '/assets/' . WebAssets::LIVE_PAGE;
        foreach ($design as $name => $url) {
            $routes[] = new Route(path: $url, methods: HttpMethod::GET, name: 'live.design.' . $name, handler: new HandlerReference(LiveAssetsController::class, 'design'));
        }
        // The routes declared screens are mounted at (greenhouse decisions/0567 §3), read when the house boots:
        // a mount lands by promotion, and the next request boots with it.
        $routes[] = new Route(path: $this->route . LiveComponentPageController::THEME, methods: HttpMethod::GET, name: 'live.theme', handler: new HandlerReference(LiveAssetsController::class, 'theme'));
        $routes[] = new Route(path: $this->route . ComponentFiles::SEGMENT . '/{file}', methods: HttpMethod::GET, name: 'live.component', handler: new HandlerReference(LiveAssetsController::class, 'component'));
        foreach ($this->screenStore()->mounts() as $path => $screen) {
            $routes[] = new Route(path: $path, methods: HttpMethod::GET, name: ScreenRoute::NAME_PREFIX . $screen, handler: new HandlerReference(MountedScreenController::class, 'show'));
        }

        return $routes;
    }

    /** Live keeps no persistent state of its own beyond the nonce file it creates on demand. */
    public function install(): void
    {
    }

    /** Nothing to remove: the nonce file is the app's, under var/. */
    public function uninstall(): void
    {
    }

    /** Enabling is declaring it in config/plugins.php; the door itself is gated by `live.secret`. */
    public function enable(): void
    {
    }

    /** Disabling removes the routes at the next boot; nothing else to undo. */
    public function disable(): void
    {
    }

    /** @return array<string, mixed> */
    private function config(): array
    {
        $config = $this->container->has(Config::class) ? $this->container->get(Config::class) : null;
        $live = $config instanceof Config ? $config->get('live') : null;

        return \is_array($live) ? $live : [];
    }

    private function root(): string
    {
        return \Milpa\AppRuntime\Support\AppRoot::of($this->container, 'LivePlugin');
    }

    /**
     * The HTTP status a declared screen's page answers, requested through the REAL page controller —
     * the one a browser reaches at `/live/page?component=<name>` — or null when that controller is not
     * mounted. What `screen:declare` needs before it may claim «served».
     *
     * In-process and anonymous on purpose: a screen that serves only to a signed-in caller has not been
     * shown to serve, and the receipt a judge reads must hold for the reader the claim is about.
     */
    private function statusOfScreen(string $name): ?int
    {
        if (! $this->container->has(LiveComponentPageController::class)) {
            return null;
        }
        $controller = $this->container->get(LiveComponentPageController::class);
        if (! $controller instanceof LiveComponentPageController) {
            return null;
        }

        try {
            $response = $controller->show(
                (new \Nyholm\Psr7\ServerRequest('GET', ($this->route ?? self::DEFAULT_ROUTE) . '/page?component=' . rawurlencode($name)))
                    ->withQueryParams(['component' => $name]),
            );
        } catch (\Throwable) {
            // A page that throws is a 500 to whoever opens it — and that is the answer, not a gap.
            return 500;
        }

        return $response->getStatusCode();
    }

    /**
     * The HTTP status the HOUSE answers for a declared screen's page, asked the way {@see HouseRouteObserver} asks
     * a route: a new process of the house, through its own front controller, as an anonymous visitor — or null
     * when this house has no front controller to ask through.
     *
     * {@see self::statusOfScreen()} asks the process that is running. That is the right question for a declaration,
     * which is rehearsed in a trial whose process IS the copy it describes. It is the wrong one for `screen:observe`:
     * a leg that scaffolded the plugin, registered it and declared the screen booted before any of that landed, and
     * its container holds no repository for the entity the screen lists. Measured (greenhouse evidence/1109): 422
     * from the leg, 200 from a browser and from a new process. A process that dies serves nothing: that is a 500.
     */
    private function statusOfScreenInTheHouse(string $name): ?int
    {
        $root = $this->root();
        if (! is_file($root . '/public/index.php') || ! is_file($root . '/vendor/autoload.php')) {
            return null;
        }
        $observer = $this->container->has(HouseRouteObserver::class) ? $this->container->get(HouseRouteObserver::class) : null;
        $observer = $observer instanceof HouseRouteObserver ? $observer : new HouseRouteObserver();
        $entry = $observer->observeRoute($root, ($this->route ?? self::DEFAULT_ROUTE) . '/page?component=' . rawurlencode($name), 0)['entry'];

        return \is_int($entry['status'] ?? null) ? $entry['status'] : 500;
    }

    /** A container service as an object, or null when the id resolves to something that is not one. */
    private function serviceObject(string $id): ?object
    {
        $service = $this->container->get($id);

        return \is_object($service) ? $service : null;
    }

    /**
     * Why the live wire did not mount, in the words of the fix — or null when it did.
     *
     * The same two conditions {@see self::boot()} fails closed on, asked in the same order, so the
     * reason given can never be a different one from the reason that happened. `boot()` itself stays
     * silent on purpose — it runs on every request — so this is where the class docblock's promised
     * «boot-time notice» is actually delivered: to the operation a person runs and the refusal they
     * read, instead of to nobody (greenhouse evidence/0995).
     */
    private function whyUnmounted(): ?Unmounted
    {
        if (! class_exists(LiveEndpoint::class)) {
            return new Unmounted('milpa/live-web is not installed', '`composer require milpa/live-web`');
        }
        if ($this->secret() === null) {
            return new Unmounted(
                'the live wire has no secret, so it stayed closed on purpose',
                'declare one (32 or more random bytes, chosen by you, never generated) in the secrets overlay, the house\'s place for '
                . 'secrets: `' . Capabilities::cli() . 'provider:declare --key=live.secret --file=<a file outside this app> --sign`. '
                . 'Not in config/app.php: that file is versioned.',
            );
        }

        return null;
    }

    /**
     * Register how to tell whether the wire is mounted (greenhouse decisions/0674): the same fact its operations look at,
     * and the reason and remedy they give. First in {@see self::boot()}, because it matters when the rest does not run.
     */
    private function saysWhetherItMounted(): void
    {
        $checks = ReadinessChecks::in($this->container);
        if ($checks->knows(Unmounted::CONDITION)) {
            return;
        }
        $checks->register(Unmounted::CONDITION, function (): ?array {
            if ($this->container->has(ScreenComponents::class)) {
                return null;
            }
            $because = Unmounted::from($this->whyUnmounted());

            return ['reason' => $because->reason, 'remedy' => $because->remedy];
        });
    }

    /** The key a confined process's wire signs with: its own, random, in memory, never the house's (see the class docblock). */
    private static ?string $confinedKey = null;

    /**
     * The live wire's key — the one {@see self::boot()} mounts with and {@see self::whyUnmounted()} asks about, so the two
     * can never disagree: the house's `live.secret` when it has one, a key of the process's own inside a confined process
     * (where the house's is masked), and null otherwise — the house fails closed.
     */
    private function secret(): ?string
    {
        $secret = $this->config()['secret'] ?? null;
        if (\is_string($secret) && \strlen($secret) >= 16) {
            return $secret;
        }

        return TrialRunner::insideTrial() ? self::$confinedKey ??= bin2hex(random_bytes(32)) : null;
    }

    /**
     * The operations the live door contributes to the command table (greenhouse decisions/0158):
     * `screen:declare`, the primitive that lets the agent author a live screen MATERIALLY. Because
     * LivePlugin is a booted {@see CommandProvider}, enabling the door in `config/plugins.php` enables
     * the author-material loop too — the operation, the component registration and the store-backed
     * serving arrive as ONE capability, with no per-app wiring.
     *
     * @return list<\Milpa\Command\Operation>
     */
    public function operations(): array
    {
        $drafts = $this->container->has(ScreenDrafts::class) ? $this->container->get(ScreenDraftOperations::class) : null;

        return [
            ...(new ScreenOperations(
                $this->screenStore(),
                array_keys(self::declarableTypes()),
                $this->layoutStateStore(),
                fn (): ?ScreenComponents => $this->container->has(ScreenComponents::class) ? $this->container->get(ScreenComponents::class) : null,
                $this->whyUnmounted(...),
                $this->statusOfScreen(...),
                ComponentWords::forRoot($this->root()),
                // The readings the house lends (decisions/0484), resolved when asked: a plugin registers
                // its readings in boot(), possibly after this one.
                $this->readings(...),
                $this->servedRoutes(...),
                $this->publicRowsOf(...),
                $this->statusOfScreenInTheHouse(...),
            ))->operations(),
            // How the house learns a word (decisions/0465, 0651).
            ...(new ComponentWordOperations(
                ComponentWords::forRoot($this->root()),
                fn (): ?ScreenComponents => $this->container->has(ScreenComponents::class) ? $this->container->get(ScreenComponents::class) : null,
                $this->screenStore(),
            ))->operations(),
            // Governed parametric OKLCH/WCAG theme morphing (decisions/0651).
            ...(new ThemeOperations($this->themeStore()))->operations(),
            ...($drafts instanceof ScreenDraftOperations ? $drafts->operations() : []),
            ...(new PresentationOverrideOperations($this->overrideStore()))->operations(),
        ];
    }

    /**
     * The record of who was allowed to change what somebody else's component looks like.
     *
     * Wired into the orchestrator, so the transport asks the LEDGER and never a declaration: a
     * package that could restyle another's component by declaring it would have done the effect
     * before anybody was asked (greenhouse decisions/0246 §2).
     */
    /**
     * What this house already serves, for a screen that asks to be mounted (greenhouse decisions/0567 §3): the
     * booted house's whole route table when there is a kernel to ask, and this door's own routes always.
     *
     * @return list<array<string, mixed>>
     */
    private function servedRoutes(): array
    {
        $rows = [];
        foreach ($this->routes() as $route) {
            $rows[] = [
                'method' => implode(' ', array_map(static fn (HttpMethod $method): string => $method->value, $route->methods)),
                'path' => $route->path,
                'name' => (string) ($route->name ?? ''),
                'plugin' => 'Live',
            ];
        }
        $kernel = $this->container->has(\Milpa\Runtime\Kernel::class) ? $this->container->get(\Milpa\Runtime\Kernel::class) : null;

        return $kernel instanceof \Milpa\Runtime\Kernel ? [...$rows, ...\Milpa\AppRuntime\Support\Routes::table($kernel)] : $rows;
    }

    /**
     * How many public rows a screen's entity binding reads right now, or null when the house cannot say — the
     * repository is not registered yet, or the entity declares nothing public (greenhouse decisions/0574 §8).
     *
     * @param array<string, mixed> $source
     */
    private function publicRowsOf(array $source): ?int
    {
        try {
            return \count(PublicSource::rows($source, fn (string $id): ?object => $this->container->has($id) ? $this->serviceObject($id) : null));
        } catch (\Throwable) {
            return null;
        }
    }

    /** The readings this house lends, or null while no plugin has lent any (greenhouse decisions/0484). */
    private function readings(): ?HouseReadings
    {
        $readings = $this->container->has(HouseReadings::class) ? $this->container->get(HouseReadings::class) : null;

        return $readings instanceof HouseReadings ? $readings : null;
    }

    private function themeStore(): ThemeStore
    {
        return ThemeStore::forRoot($this->root());
    }

    private function overrideStore(): PresentationOverrideStore
    {
        return PresentationOverrideStore::fromConfig($this->config(), $this->root());
    }

    private function screenStore(): ScreenStore
    {
        return ScreenStore::fromConfig($this->config(), $this->root());
    }

    private function layoutStateStore(): LayoutStateStore
    {
        return LayoutStateStore::fromConfig($this->config(), $this->root());
    }

    /**
     * The components this app serves live: the dashboard set by default, or exactly what
     * `live.components` names (name => class-string of a {@see ComponentDefinitionInterface}).
     *
     * @param array<string, mixed> $live
     */
    private function components(array $live): LiveComponents
    {
        $registry = $this->container->has(ComponentRegistryInterface::class)
            ? $this->container->get(ComponentRegistryInterface::class)
            : new InMemoryComponentRegistry();
        if (! $registry instanceof ComponentRegistryInterface) {
            throw new \LogicException('LivePlugin requires a component registry');
        }
        $declared = array_merge(self::declarableTypes(), \is_array($live['components'] ?? null) ? $live['components'] : [
            'data-table' => DataTableComponent::class,
            'metric-card' => MetricCardComponent::class,
            'state-machine' => StateMachineComponent::class,
        ]);
        // Screen aliases resolve lazily through ScreenComponents. The built-in autocomplete still needs
        // every stored inline source at boot so its action can resolve the source by name (0165).
        $store = ScreenStore::fromConfig($live, $this->root());
        $sources = new InMemoryDataSourceRegistry();
        foreach ($store->typedNames() as $screen => $type) {
            $props = \is_array($store->screen($screen)['props'] ?? null) ? $store->screen($screen)['props'] : [];
            $this->collectSources($type, $props, $sources);
        }
        $names = [];
        foreach ($declared as $name => $class) {
            if (! \is_string($name) || ! \is_string($class) || ! class_exists($class)) {
                continue;
            }
            $component = $registry->has($name) ? $registry->get($name) : $this->instantiate($class, $sources);
            if ($component === null) {
                continue;
            }
            $registry->register($name, $component);
            $names[] = $name;
        }
        return new LiveComponents($registry, $names);
    }

    /**
     * Build one component from its class (greenhouse decisions/0165). Most types are default-constructable — a
     * declaration gives them DATA, not collaborators. `autocomplete` is the exception the pair closed on: it
     * needs a data source registry, so it is built with the SHARED `$sources` (holding every declared
     * autocomplete's inline options as {@see ArrayDataSource}s) — the data source IS the declaration, no server
     * wiring. A type that still cannot be built is SKIPPED, never fatal: one un-constructable component must not
     * take down every live page.
     */
    private function instantiate(string $class, DataSourceRegistryInterface $sources): ?ComponentDefinitionInterface
    {
        try {
            $component = $class === AutocompleteComponent::class ? new AutocompleteComponent($sources) : new $class();
        } catch (\Throwable) {
            return null;
        }

        return $component instanceof ComponentDefinitionInterface ? $component : null;
    }

    /**
     * Collect inline autocomplete options recursively for the existing data-source contract (0165).
     * Component discovery uses the live registry, independently of these stored data sources.
     *
     * @param array<string, mixed> $props
     */
    private function collectSources(string $type, array $props, InMemoryDataSourceRegistry $sources): void
    {
        $class = self::declarableTypes()[$type] ?? null;
        if ($class === AutocompleteComponent::class) {
            $source = \is_string($props['source'] ?? null) ? $props['source'] : '';
            $options = \is_array($props['options'] ?? null) ? array_values(array_filter($props['options'], 'is_array')) : [];
            if ($source !== '') {
                $sources->register(new ArrayDataSource($source, $options));
            }
        }
        $children = \is_array($props['children'] ?? null) ? $props['children'] : [];
        $repeat = \is_array($props['repeat'] ?? null) ? $props['repeat'] : [];
        foreach ([...$children, $repeat['template'] ?? null, $repeat['empty'] ?? null] as $child) {
            if (\is_array($child)) {
                $childType = \is_string($child['type'] ?? null) ? $child['type'] : '';
                $childProps = \is_array($child['props'] ?? null) ? $child['props'] : [];
                $this->collectSources($childType, $childProps, $sources);
            }
        }
    }

    /**
     * Build the shipped autocomplete child's inline data source from this declaration (0167).
     * App-supplied definitions resolve directly from the registry and never enter this factory.
     *
     * @param array<string, mixed> $props
     */
    private function autocompleteFor(array $props): AutocompleteComponent
    {
        $sources = new InMemoryDataSourceRegistry();
        $this->collectSources('autocomplete', $props, $sources);

        return new AutocompleteComponent($sources);
    }
}
