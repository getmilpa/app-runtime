<?php

/** Apache-2.0 · (c) Rodrigo Vicente - TeamX Agency */
declare(strict_types=1);

namespace Milpa\AppRuntime\Web;

use Milpa\AppRuntime\Live\PresentationOverrideStore;
use Milpa\AppRuntime\Web\Controllers\{ScreenPreviewController,ScreenReviewController,LiveComponentPageController,LiveController};
use Milpa\Interfaces\Di\DIContainerInterface;
use Milpa\Live\Adapters\Alpine\AlpineRuntimeAdapter;
use Milpa\Live\Assets\{ComponentAssetOrchestrator,ComponentMessages};
use Milpa\Live\Components\Autocomplete\AutocompleteComponent;
use Milpa\Live\DataSource\InMemoryDataSourceRegistry;
use Milpa\Live\Rendering\{AutocompleteHtmlRenderer,BrandMarkHtmlRenderer,CodeBlockHtmlRenderer,ComponentRendererRegistry,ContentHtmlRenderer,DashboardHtmlRenderer,FormPrimitiveHtmlRenderer,PrimitivesHtmlRenderer,StateMachineHtmlRenderer};
use Milpa\Live\Security\{SignedXhtmlStateTransferCodec,HmacStateSigner,FileNonceStore,HmacCsrfGuard,ContractInteractionAuthorizer};
use Milpa\Live\Transport\XhtmlStateTransferCodec;
use Milpa\Live\Runtime\InMemoryComponentRegistry;
use Milpa\Live\Http\LiveEndpoint;
use Psr\Http\Message\ServerRequestInterface;

/** Assemble separate review and preview wires without exposing their signatures or components on the active wire. */
final class ScreenDraftFeature
{
    /** Boot late-bound factories: built-in stateless components register isolated previews; app plugins register custom preview graphs after LivePlugin. */
    public static function boot(
        DIContainerInterface $container,
        ScreenComponents $screens,
        string $root,
        string $route,
        string $secret,
        ?PresentationOverrideStore $overrides = null,
        ?ThemeStore $themeStore = null,
        ?ComponentWords $words = null,
    ): void {
        $previews = new ScreenPreviewRegistry();
        $build = new ScreenBuild($root);
        $live = $container->get(\Milpa\Runtime\Config::class)->get('live', []);
        $liveConfig = is_array($live) ? $live : [];
        $locale = is_string($liveConfig['locale'] ?? null) ? (string) $liveConfig['locale'] : ComponentMessages::DEFAULT_LOCALE;
        $overrideStore = $overrides ?? PresentationOverrideStore::fromConfig($liveConfig, $root);
        $resolvedThemeStore = $themeStore ?? ThemeStore::forRoot($root);
        $words ??= ComponentWords::forRoot($root);
        self::registerBuiltinPreviews($previews, $locale);
        $drafts = new ScreenDrafts(
            ScreenStore::fromConfig($liveConfig, $root),
            $root . '/var/screen-drafts',
            static function (string $name, string $type, array $props) use ($screens, $previews): void {
                if ($screens->conflicts($name, $type)) {
                    throw new \DomainException('invalid_name');
                }
                ScreenTree::validate($type, $props, $screens->types());
                if ($previews->types() === []) {
                    throw new \DomainException('preview_not_configured');
                }
                try {
                    ScreenTree::validate($type, $props, $previews->types());
                } catch (InvalidScreenTree) {
                    throw new \DomainException('preview_not_configured');
                }
            },
            $build->fingerprint(...),
            // A WORD OF THIS HOUSE IS DRAFTED AS WHAT IT STANDS FOR, by the rules `screen:declare` follows: a component
            // registered under the same name wins, and the name of a component is not free for a screen of a word.
            static function (string $name, string $type, array $props, array $scopes) use ($screens, $words): ?array {
                if ($words->word($type) === null || in_array($type, $screens->primitives(), true)) {
                    return null;
                }
                if ($screens->conflicts($name, $type)) {
                    throw new \DomainException('invalid_name');
                }
                return $words->compile($type, $props, $scopes);
            },
        );
        $container->registerService(ScreenPreviewRegistry::class, $previews);
        $container->registerService(ScreenDrafts::class, $drafts);
        $container->registerService(ScreenDraftOperations::class, new ScreenDraftOperations($drafts, $route));
        $embedAuthorization = (bool) ($liveConfig['embed_authorization'] ?? true);
        $container->registerService(ScreenPreviewController::class, new ScreenPreviewController($drafts, $previews, $build, $secret, $root, $route, $locale, $overrideStore, $resolvedThemeStore, $embedAuthorization));
        $key = hash_hmac('sha256', 'screen-review', $secret);
        $codec = new SignedXhtmlStateTransferCodec(new XhtmlStateTransferCodec(), new HmacStateSigner($key), new FileNonceStore($root . '/var/screen-review/nonces.json'));
        $csrf = new HmacCsrfGuard($key);
        $registry = new InMemoryComponentRegistry();
        $renderers = new ComponentRendererRegistry();
        $registry->register('screen-review', new ScreenReviewComponent($drafts, $route));
        $renderers->registerFor('screen-review', new ScreenReviewRenderer($codec));
        $wire = $route . '/review';
        $provider = new class () implements LivePageProvider {
            public function propsFor(string $component, ServerRequestInterface $request): ?array
            {
                $id = $request->getQueryParams()['revision'] ?? '';
                return $component === 'screen-review' ? ['revision' => is_string($id) ? $id : ''] : null;
            }
        };
        $assets = new ComponentAssetOrchestrator(overrides: $overrideStore);
        $page = new LiveComponentPageController($registry, new RegisteredHtmlRenderer($renderers), $csrf, $wire, $provider, locale:$locale, assets:$assets, assetsRoute:$route, embedAuthorization:$embedAuthorization);
        $endpoint = new LiveEndpoint($registry, $codec, new ContractInteractionAuthorizer($registry), $csrf, $wire, renderers:$renderers, assetOrchestrator:$assets, locale:$locale);
        $container->registerService(ScreenReviewController::class, new ScreenReviewController($page, new LiveController($endpoint)));
    }

    /**
     * Registers isolated preview factories for all built-in stateless library components using the
     * revision's own codec and zero live app collaborators (greenhouse decisions/0650).
     */
    private static function registerBuiltinPreviews(ScreenPreviewRegistry $previews, string $locale): void
    {
        foreach (LivePlugin::declarableTypes() as $type => $class) {
            $previews->register($type, static function (PreviewEnvironment $env) use ($type, $class, $locale): void {
                $component = $class === AutocompleteComponent::class
                    ? new AutocompleteComponent(new InMemoryDataSourceRegistry())
                    : new $class();
                $env->components->register($type, $component);

                $renderer = match ($type) {
                    'autocomplete' => new AutocompleteHtmlRenderer(new AlpineRuntimeAdapter(), $env->codec, locale: $locale),
                    'input', 'textarea', 'select', 'checkbox' => new FormPrimitiveHtmlRenderer(new AlpineRuntimeAdapter(), $env->codec),
                    'state-machine' => new StateMachineHtmlRenderer(new AlpineRuntimeAdapter(), $env->codec, locale: $locale),
                    'brand-mark' => new BrandMarkHtmlRenderer(),
                    'code-block' => new CodeBlockHtmlRenderer(),
                    'content' => new ContentHtmlRenderer($locale),
                    'stack', 'badge', 'callout', 'progress', 'tabs', 'disclosure' => new PrimitivesHtmlRenderer(new AlpineRuntimeAdapter(), $env->codec),
                    default => new DashboardHtmlRenderer(new AlpineRuntimeAdapter(), $env->codec, locale: $locale),
                };
                $env->renderers->registerFor($type, $renderer);
            });
        }
    }
}
