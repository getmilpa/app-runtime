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

namespace Milpa\AppRuntime\Web\Controllers;

use Milpa\AppRuntime\Web\ComponentFiles;
use Milpa\AppRuntime\Web\LayoutStateStore;
use Milpa\AppRuntime\Web\LivePageProvider;
use Milpa\AppRuntime\Web\LiveRender;
use Milpa\AppRuntime\Web\InvalidScreenTree;
use Milpa\AppRuntime\Web\ReadingDenied;
use Milpa\AppRuntime\Web\ThemeStore;
use Milpa\AppRuntime\Web\WebAssets;
use Milpa\Live\Theme\SafeThemeMorph;
use Milpa\Live\Support\DesignTokens;
use Milpa\Live\Support\ClientRuntime;
use Milpa\Live\Support\ComponentStyles;
use Milpa\Live\Support\Html;
use Milpa\Live\ValueObjects\ClientAssets;
use Milpa\Live\Contracts\Component\ComponentRegistryInterface;
use Milpa\Live\Contracts\Security\CsrfGuardInterface;
use Milpa\Live\Http\LiveBoot;
use Milpa\Live\Contracts\Rendering\ComponentRendererInterface;
use Milpa\Live\Assets\ComponentAssetOrchestrator;
use Milpa\Live\Assets\ComponentMessages;
use Milpa\Live\ValueObjects\RenderRequest;
use Milpa\Live\ValueObjects\RenderTarget;
use Nyholm\Psr7\Response;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * The shipped interactive render path: `GET {route}/page?component=<name>` server-renders a live component
 * BOUND TO the request's verified actor, so the signed state is born owned WITHOUT the app touching the
 * `actor:` format (greenhouse decisions/0092; the adoption of {@see LiveRender}, decisions/0091).
 *
 * The framework owns OWNERSHIP: the context's principal is derived from the ONE {@see LiveRender::contextForRequest}
 * the endpoint's authorizer also matches. The app owns DATA: a registered {@see LivePageProvider} hands the
 * props; with no provider, or a provider that declines the component, this answers 404 rather than paint a
 * page with invented data. It embeds the SAME {@see LiveBoot} the endpoint verifies, so the page it returns
 * is immediately actionable over `POST {route}` by — and only by — the actor it was rendered for.
 *
 * The page names files under `$assetsRoute` (or `$route`): `/assets/*` and `/components/*`. A host that builds this
 * controller by hand answers both with {@see LiveAssetsController}, as {@see \Milpa\AppRuntime\Web\LivePlugin} does.
 */
final class LiveComponentPageController
{
    /** Where {@see LiveAssetsController::theme()} is mounted, under the live route. */
    public const THEME = '/assets/theme.css';

    public function __construct(
        private readonly ComponentRegistryInterface $registry,
        private readonly ComponentRendererInterface $renderer,
        private readonly CsrfGuardInterface $csrf,
        private readonly string $route,
        private readonly ?LivePageProvider $provider = null,
        private readonly ?LayoutStateStore $layoutState = null,
        private readonly string $locale = ComponentMessages::DEFAULT_LOCALE,
        private readonly ComponentAssetOrchestrator $assets = new ComponentAssetOrchestrator(),
        private readonly ?string $assetsRoute = null,
        private readonly ?ThemeStore $themeStore = null,
        private readonly bool $embedAuthorization = true,
    ) {
    }

    /**
     * Server-renders `?component=<name>` bound to the request's verified actor: 200 with the owned, signed,
     * bootable page; 404 when the component is not registered or no {@see LivePageProvider} supplied its props.
     */
    public function show(ServerRequestInterface $request): ResponseInterface
    {
        $name = \is_string($request->getQueryParams()['component'] ?? null) ? $request->getQueryParams()['component'] : '';
        if ($name === '' || ! $this->registry->has($name)) {
            return $this->json(404, ['error' => 'live_component_unknown', 'message' => 'No such live component is registered.']);
        }

        try {
            $props = $this->provider?->propsFor($name, $request);
        } catch (InvalidScreenTree $error) {
            // A bound screen whose source cannot be read (greenhouse decisions/0462) — named, not painted.
            return $this->json(422, ['error' => 'live_screen_invalid', 'path' => $error->path, 'reason' => $error->getMessage()]);
        } catch (ReadingDenied $denied) {
            // The reading's audience does not admit this request (greenhouse decisions/0484): the status and
            // the reading's name — never a value of what it would have read.
            return $this->json($denied->status, ['error' => 'live_reading_denied', 'reading' => $denied->reading, 'reason' => $denied->getMessage()]);
        }
        if ($props === null) {
            return $this->json(404, [
                'error' => 'live_no_page_provider',
                'message' => 'No LivePageProvider supplied props for this component; the framework will not render a page with invented data.',
            ]);
        }
        $props['endpoint'] ??= $this->route;
        $props['name'] ??= $name;

        // A layout renders FROM its shared, server-authoritative, per-session state (greenhouse decisions/0169):
        // inject the values this session set for this screen, so a reader child projects them. The session is
        // the request's verified actor, or a `?session=` identifier when there is none (the lab / anonymous
        // case) — never process-global, so one viewer's filter never leaks into another's.
        if ($this->layoutState instanceof LayoutStateStore) {
            $props['layoutState'] = $this->layoutState->values($this->sessionOf($request), $name);
        }

        // OWNERSHIP is the framework's half: the state is born owned by the request's verified actor, the same
        // `actor:<id>` the endpoint verifies on the action — never a hand-written string (decisions/0091, the trap).
        $principal = \Milpa\AppRuntime\Auth\LivePrincipal::fromRequest($request);
        $context = LiveRender::contextForRequest(
            $request,
            componentId: $name,
            route: $this->route,
            locale: $this->locale,
            meta: $principal !== null ? ['milpa.scopes' => array_values($principal->scopes)] : [],
        );

        $component = $this->registry->get($name);
        try {
            $rendered = $this->renderer->render(
                $component,
                new RenderRequest(context: $context, props: $props, target: RenderTarget::HTML),
            );
        } catch (InvalidScreenTree $error) {
            return $this->json(422, ['error' => 'live_screen_invalid', 'path' => $error->path, 'reason' => $error->getMessage()]);
        } catch (\Milpa\Live\Components\InvalidComponentProps $error) {
            // A component that cannot paint the props it was declared with says where and why
            // (greenhouse decisions/0464) — a 422 with the reason, never a 500 or an empty page.
            return $this->json(422, ['error' => 'live_screen_invalid', 'path' => $error->path, 'reason' => $error->getMessage()]);
        }

        $authorization = $this->embedAuthorization ? $request->getHeaderLine('Authorization') : '';
        $boot = LiveBoot::issue($this->csrf, $this->route, $authorization !== '' ? $authorization : null);

        // A composed screen carries the contracts and client files of every descendant (Greenhouse 0326).
        $contracts = $rendered->assets['componentContracts'] ?? [$component::contract()];
        $declared = $this->assets->collect($contracts, $this->locale);
        $base = $this->assetsRoute ?? $this->route;
        $urls = DesignTokens::urls($base . '/assets');
        $theme = $this->themeStore?->current() ?? SafeThemeMorph::defaults();
        // NOTHING IS WRITTEN INTO THE PAGE (greenhouse decisions/0675): the theme, the ground and what each component
        // declares are files the live route serves, in the order the cascade needs.
        $own = array_diff($rendered->clientAssets()->scripts, array_values(ClientRuntime::defaultUrls()));
        $clientAssets = (new ClientAssets(styles: [
            $urls[DesignTokens::TOKENS],
            $urls[DesignTokens::FONTS],
            ComponentStyles::url($base . '/assets'),
        ]))
            ->with(array_values($own), $rendered->clientAssets()->styles)
            ->with(styles: [
                ...($this->themeStore?->isCustomized() === true ? [$base . self::THEME . '?v=' . WebAssets::mark($theme->toCss())] : []),
                WebAssets::url($base . '/assets', WebAssets::LIVE_PAGE),
            ])
            ->merge($declared->clientAssets($base . ComponentFiles::SEGMENT));
        $htmlAttrs = Html::attrs(array_merge(
            ['lang' => $this->locale],
            $theme->htmlAttributes(),
        ));
        $document = '<!doctype html><html ' . $htmlAttrs . '><head>'
            . '<meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<title>' . Html::escape($name) . '</title>'
            . DesignTokens::iconLink($urls[DesignTokens::APP_ICON])
            . $boot->html(WebAssets::runtimeUrls(), $clientAssets)
            . '</head><body>' . $rendered->output . "\n" . $declared->messagesTag()
            . '</body></html>';

        return new Response(
            200,
            ['Content-Type' => 'text/html; charset=utf-8', 'Cache-Control' => 'no-store'],
            $document,
        );
    }

    /**
     * The session whose layout state to read: the request's verified actor, or a `?session=` identifier when
     * there is none (the anonymous / lab case). Never process-global — that would coordinate two viewers by
     * accident, the contamination the per-session key exists to refuse (greenhouse decisions/0169).
     */
    private function sessionOf(ServerRequestInterface $request): string
    {
        $principal = \Milpa\AppRuntime\Auth\LivePrincipal::fromRequest($request);
        if ($principal !== null && $principal->id !== '') {
            return $principal->id;
        }
        $session = $request->getQueryParams()['session'] ?? null;

        return \is_string($session) ? $session : '';
    }

    /** @param array<string, mixed> $body */
    private function json(int $status, array $body): ResponseInterface
    {
        return new Response(
            $status,
            ['Content-Type' => 'application/json; charset=utf-8', 'Cache-Control' => 'no-store'],
            (string) json_encode($body, \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE),
        );
    }
}
