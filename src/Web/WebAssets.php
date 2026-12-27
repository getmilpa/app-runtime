<?php

/**
 * This file is part of milpa/app-runtime — the agent runtime a Milpa app installs, not copies.
 *
 * (c) Rodrigo Vicente - TeamX Agency — https://teamx.agency <hola@teamx.agency>
 *
 * @license Apache-2.0
 *
 * @link    https://github.com/getmilpa/app-runtime
 */

declare(strict_types=1);

namespace Milpa\AppRuntime\Web;

use Milpa\Live\Support\ClientRuntime;
use Milpa\Live\Support\ComponentStyles;
use Milpa\Live\Support\DesignTokens;
use Nyholm\Psr7\Response;
use Psr\Http\Message\ResponseInterface;

/**
 * The static files the pages of this package name, so that no page carries code or rules of its own and a policy with
 * no `'unsafe-inline'` lets every one of them run (greenhouse decisions/0675).
 *
 * A NAMED LIST, like {@see Live\GateCeremonyAssets}: what is asked for is one of these files, or one of those
 * `milpa/live-web` ships, or a 404 — never a path.
 */
final class WebAssets
{
    public const BOARD_STYLES = 'board.css';

    /** Paints the activity line; {@see self::BOARD} calls it. */
    public const BOARD_PAINTER = 'board-painter.js';

    public const BOARD = 'board.js';

    /** The ground of every page {@see Controllers\LiveComponentPageController} serves. */
    public const LIVE_PAGE = 'live-page.css';

    /** @var list<string> */
    public const FILES = [self::BOARD_STYLES, self::BOARD_PAINTER, self::BOARD, self::LIVE_PAGE];

    /** The file on disk under that name — this package's, then the design system's — or null when neither ships it. */
    public static function path(string $name): ?string
    {
        if (\in_array($name, self::FILES, true)) {
            return \dirname(__DIR__, 2) . '/resources/web/' . $name;
        }

        return ComponentStyles::path($name) ?? DesignTokens::path($name);
    }

    /** Answers one of the files by the last segment of `$path`, or a 404 that names it. */
    public static function answer(string $path): ResponseInterface
    {
        $name = basename($path);
        $file = self::path($name);
        if ($file === null) {
            return new Response(404, ['Content-Type' => 'text/plain; charset=utf-8'], 'this package does not ship ' . $name);
        }

        return new Response(200, [
            'Content-Type' => str_ends_with($name, '.js') ? ClientRuntime::contentType() : DesignTokens::contentType($name),
            'Cache-Control' => 'public, max-age=3600',
        ], (string) file_get_contents($file));
    }

    /**
     * Where a page loads the three runtime files from: the routes that serve them, with a mark of their content.
     *
     * The markup and the runtime change together, and a browser may keep a file for an hour. Without the mark, a house
     * that updates serves new markup to an old runtime until that hour ends, and its controls do nothing.
     *
     * @return array<string, string>
     */
    public static function runtimeUrls(): array
    {
        $urls = [];
        foreach (ClientRuntime::defaultUrls() as $name => $url) {
            $file = ClientRuntime::path($name);
            $urls[$name] = $file === null ? $url : $url . '?v=' . self::mark((string) file_get_contents($file));
        }

        return $urls;
    }

    /** Where a page finds one of {@see self::FILES} under the prefix its plugin serves them at. */
    public static function url(string $prefix, string $name): string
    {
        return rtrim($prefix, '/') . '/' . $name . '?v=' . self::mark((string) file_get_contents((string) self::path($name)));
    }

    /** What tells one content from another in a URL. */
    public static function mark(string $content): string
    {
        return substr(hash('sha256', $content), 0, 12);
    }
}
