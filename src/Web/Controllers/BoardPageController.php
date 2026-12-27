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

use Milpa\AppRuntime\Web\BoardPage;
use Milpa\AppRuntime\Web\WebAssets;
use Nyholm\Psr7\Response;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/** Serves the board page for a session — the real {@see BoardPage}, rendered by the framework's router. */
final class BoardPageController
{
    /**
     * @param string|null $hubUrl    the public real-time-stream URL the browser subscribes to, from config; null = a photograph
     * @param string|null $assetBase where the app serves its own copy of the design system; null = the one the house carries
     */
    public function __construct(private readonly ?string $hubUrl = null, private readonly ?string $assetBase = null)
    {
    }

    /** One of the files the page wears or runs, by name: {@see WebAssets}. */
    public function asset(ServerRequestInterface $request): ResponseInterface
    {
        return WebAssets::answer($request->getUri()->getPath());
    }

    /** Render the board for the session named in the query, live if a realtime stream is configured. */
    public function show(ServerRequestInterface $request): ResponseInterface
    {
        $params = $request->getQueryParams();
        $session = \is_string($params['session'] ?? null) ? $params['session'] : 'default';

        return new Response(200, ['Content-Type' => 'text/html; charset=utf-8'], (new BoardPage())->render($session, '/board/data', $this->hubUrl, assetBase: $this->assetBase));
    }
}
