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
use Milpa\AppRuntime\Web\ThemeStore;
use Milpa\AppRuntime\Web\WebAssets;
use Milpa\Live\Support\ClientRuntime;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Serves the three client files `milpa/live-web` ships — the local runtime, the remote runtime and
 * the vendored Alpine — verbatim, by name, never by path.
 *
 * The host does not inline or rewrite them (ADR#10, no-build): a page loads them from the URLs
 * {@see ClientRuntime::defaultUrls()} promises, and what it gets is byte for byte what the package
 * ships. One method per file so the route table names each one.
 */
final class LiveAssetsController
{
    /**
     * @param ThemeStore|null     $theme what {@see self::theme()} answers from; null when the house keeps no theme
     * @param ComponentFiles|null $files what {@see self::component()} answers from; null when it serves none
     */
    public function __construct(private readonly ?ThemeStore $theme = null, private readonly ?ComponentFiles $files = null)
    {
    }

    /** The stylesheet or script one of the house's components declares. Its name carries its content, so it never changes. */
    public function component(ServerRequestInterface $request): ResponseInterface
    {
        $file = $this->files?->file(basename($request->getUri()->getPath()));

        return $file === null
            ? WebAssets::missing('no component of this house declares that file')
            : WebAssets::served($file['type'], 'public, max-age=31536000, immutable', $file['body']);
    }

    /** The house's theme as the stylesheet a page links when somebody customized it. */
    public function theme(ServerRequestInterface $request): ResponseInterface
    {
        return $this->theme === null
            ? WebAssets::missing('this house keeps no theme')
            : WebAssets::served('text/css; charset=utf-8', 'public, max-age=3600', $this->theme->current()->toCss());
    }

    /** `milpa-live.js` — the local runtime (frozen contract: never touches the network). */
    public function local(ServerRequestInterface $request): ResponseInterface
    {
        return $this->file(ClientRuntime::LOCAL);
    }

    /** `milpa-live-remote.js` — the remote runtime (takes declared actions to the endpoint, applies the answer). */
    public function remote(ServerRequestInterface $request): ResponseInterface
    {
        return $this->file(ClientRuntime::REMOTE);
    }

    /** `alpine.min.js` — the vendored Alpine.js (MIT; see live-web's resources/vendor/README.md). */
    public function alpine(ServerRequestInterface $request): ResponseInterface
    {
        return $this->file(ClientRuntime::ALPINE);
    }

    /** The host mounts the authoritative design URLs, including the relative font paths, and the ground of its pages. */
    public function design(ServerRequestInterface $request): ResponseInterface
    {
        return WebAssets::answer($request->getUri()->getPath());
    }

    private function file(string $name): ResponseInterface
    {
        $path = ClientRuntime::path($name);

        return $path === null
            ? WebAssets::missing('the installed milpa/live-web does not ship that file')
            : WebAssets::served(ClientRuntime::contentType(), 'public, max-age=3600', (string) file_get_contents($path));
    }
}
