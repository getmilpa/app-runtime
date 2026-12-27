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

use Milpa\AppRuntime\Agent\BroadcastingEventStore;
use Milpa\Live\Support\ComponentStyles;
use Milpa\Live\Support\DesignTokens;

/**
 * The agent board in a browser: four columns, read-only, painted from `agent:board`.
 *
 * ── WHERE THE FOLD LIVES, AND WHERE IT DOES NOT ──────────────────────────────────────────────────
 *
 * This page never folds the stream. The fold — which cards exist, which duplicate steps aside,
 * which generation is in force — is `agent:board`, server-side, shared with the CLI and tested
 * there. The browser fetches that fold and paints it; when the live bridge pushes a fact, the page
 * repaints the pushed activity line and fetches the fold again. One translation, two moments.
 *
 * A client-side fold would be the second translation the board spec forbids (§2.1): two readings of
 * the same stream diverge exactly on the event nobody tested. It would also need a cursor, and a
 * client that maintains its own cursor is a client that can maintain it wrong and skip facts in
 * silence. Refetching the fold makes catching up idempotent: reconnecting IS catching up.
 *
 * ── THE ONE WRITE, AND WHAT GUARDS IT ────────────────────────────────────────────────────────────
 *
 * Answering is a consent to an effect, so the identity of whoever answers is PART OF THE FACT
 * (board spec §4). The page ships the two answer buttons born disabled: they wake only when a
 * token is present, the token travels in the `Authorization` header — never in a URL, which gets
 * logged and shared, and never in browser storage, which outlives the consent — and the write goes
 * to `agent:answer`, whose server side refuses any non-terminal caller that brings no verified
 * actor (criteria 3–4). The page-level gating is a courtesy; THE gate is the operation's. When the
 * server refuses, the refusal is shown verbatim: a surface that rephrases a refusal teaches its
 * own lie.
 *
 * The PAINTER still renders no writable control (its test holds): the buttons belong to the page
 * shell, next to the identity that arms them, so the artifact that translates model-written data
 * into markup never grows a way to write.
 *
 * ── WHAT THIS PAGE IS HONEST ABOUT ───────────────────────────────────────────────────────────────
 *
 * With no hub configured it says so, instead of pretending to be live. While reconnecting it says
 * so, instead of freezing a stale board with a live face. And with JavaScript off it names the
 * terminal command that answers the same question. A surface that offers what it cannot do teaches
 * that the listing lies (ADR-0040).
 *
 * The look — colors, typography, density — is `@milpa/design`'s decision, in its own repository, by
 * version. The markup here is semantic and class-stable so that skinning it later touches nothing
 * structural.
 *
 * ── WHAT A STRICT POLICY LETS IT DO ──────────────────────────────────────────────────────────────
 *
 * The page runs under `default-src 'self'`: its rules and its scripts are files of {@see WebAssets}, and what the server
 * chose travels as data. A hub on another origin is the one thing the house has to add, as a `connect-src` source.
 */
final readonly class BoardPage
{
    /** Where {@see BoardPlugin} serves what this page wears and runs. */
    public const ASSETS = '/board/assets';

    /**
     * The npm distribution of the design system on a versioned CDN, for an app that names it in the board's `assetBase`
     * config. The default is the copy `milpa/live-web` ships, served by the house: a strict policy lets a page load its
     * styles from nowhere else (greenhouse decisions/0675).
     */
    public const DESIGN_BASE = 'https://unpkg.com/@milpa/design@0.9.0';

    /**
     * The complete HTML document for one session's board.
     *
     * @param string      $session        the session identifier, exactly as `agent:board` knows it
     * @param string      $boardEndpoint  where `agent:board` is served over HTTP — the app names it
     *                                    in `config/http.php`; the default is the derived route
     * @param string|null $hubUrl         the PUBLIC Mercure hub URL a browser can reach, or `null`
     *                                    when no live push is wired — the page then says so honestly
     * @param string      $answerEndpoint where `agent:answer` accepts the POST — the session and the
     *                                    answer go in the body, the token in the header, nothing in
     *                                    the URL
     * @param string|null $assetBase      where a copy of the npm distribution is served, or `null` for the one the
     *                                    house already carries
     */
    public function render(
        string $session,
        string $boardEndpoint = '/agent/board',
        ?string $hubUrl = null,
        string $answerEndpoint = '/agent/answer',
        ?string $assetBase = null,
    ): string {
        $sessionHtml = htmlspecialchars($session, \ENT_QUOTES);
        // What the server chose reaches the script as JSON the browser never runs: a session id is data, and data that
        // becomes syntax is an injection. JSON_HEX_TAG is what keeps a value from closing the tag.
        $config = json_encode([
            'session' => $session,
            'board' => $boardEndpoint . '?session=' . rawurlencode($session),
            // The answer endpoint carries NO query string: the session travels in the JSON body and the
            // token in the Authorization header. A URL ends up in history, logs and referrers.
            'answer' => $answerEndpoint,
            'subscribe' => $hubUrl === null ? null : $hubUrl . '?topic=' . rawurlencode(BroadcastingEventStore::TOPIC_PREFIX . $session),
        ], \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES | \JSON_HEX_TAG | \JSON_HEX_APOS | \JSON_HEX_QUOT | \JSON_HEX_AMP);

        $links = '';
        foreach ([...self::design($assetBase), WebAssets::url(self::ASSETS, WebAssets::BOARD_STYLES)] as $href) {
            $links .= '<link rel="stylesheet" href="' . htmlspecialchars($href, \ENT_QUOTES) . '">' . "\n";
        }
        $scripts = '';
        foreach ([WebAssets::BOARD_PAINTER, WebAssets::BOARD] as $name) {
            $scripts .= '<script src="' . htmlspecialchars(WebAssets::url(self::ASSETS, $name), \ENT_QUOTES) . '" defer></script>' . "\n";
        }

        return <<<HTML
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>agent board — {$sessionHtml}</title>
{$links}{$scripts}<script type="application/json" id="milpa-board-config">{$config}</script>
</head>
<body>
<header>
<h1>agent board · <code>{$sessionHtml}</code></h1>
<p class="milpa-board-status" id="milpa-board-status">loading…</p>
</header>
<noscript><p>This live view needs JavaScript. The same board, from the terminal:
<code>php bin/coa agent:board --session={$sessionHtml}</code></p></noscript>
<main id="milpa-board" aria-live="polite"></main>
<!-- The one write on this surface. Hidden until the fold says a question is open; the buttons are
     born disabled and wake only when a token is present. The REAL gate is server-side: agent:answer
     refuses any non-terminal caller without a verified actor (board spec §4, criteria 3-4). -->
<section id="milpa-answer" class="mui-card mui-card--compact milpa-answer" hidden>
<p class="milpa-answer-why">Answering writes to the session stream, signed by whoever answers.
Paste a token with the <code>agent:answer</code> scope to arm the buttons — it stays in this page's
memory and travels only in the request header.</p>
<label>token <input type="password" id="milpa-answer-token" class="milpa-answer-token" autocomplete="off"></label>
<button type="button" id="milpa-answer-yes" class="mui-btn mui-btn--primary" disabled>yes</button>
<button type="button" id="milpa-answer-no" class="mui-btn mui-btn--secondary" disabled>no</button>
<p id="milpa-answer-status" class="milpa-answer-status" aria-live="polite"></p>
</section>
</body>
</html>
HTML;
    }

    /** @return list<string> the design system's stylesheets, in cascade order */
    private static function design(?string $assetBase): array
    {
        if ($assetBase === null) {
            $house = DesignTokens::urls(self::ASSETS);

            return [$house[DesignTokens::TOKENS], $house[DesignTokens::FONTS], ComponentStyles::url(self::ASSETS)];
        }

        return [
            "{$assetBase}/dist/milpa-tokens.css",
            "{$assetBase}/primitives/milpa-primitives.css",
            "{$assetBase}/components/milpa-components.css",
        ];
    }
}
