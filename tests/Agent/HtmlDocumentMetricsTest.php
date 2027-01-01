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

namespace Milpa\AppRuntime\Tests\Agent;

use Milpa\AppRuntime\Agent\HtmlDocumentMetrics;
use PHPUnit\Framework\TestCase;

final class HtmlDocumentMetricsTest extends TestCase
{
    public function testReturnsNullForEmptyBlankOrOversizedBodies(): void
    {
        self::assertNull(HtmlDocumentMetrics::inspect(''));
        self::assertNull(HtmlDocumentMetrics::inspect("   \n\t  "));
        self::assertNull(HtmlDocumentMetrics::inspect(str_repeat('a', HtmlDocumentMetrics::MAX_BYTES + 1)));
    }

    public function testCountsAllKeyboardFocusableElementsAndExcludesHiddenInertDisabledAndNegativeTabindex(): void
    {
        $html = <<<'HTML'
<!DOCTYPE html>
<html lang="en">
<body>
    <a href="/home" tabindex="0">Home (deduplicated)</a>
    <a>Anchor without href</a>
    <map name="m"><area href="/map"><area></map>
    <button>Save</button>
    <button disabled>Disabled button</button>
    <button disabled tabindex="0">Disabled with tabindex</button>
    <button tabindex="-1">Negative tabindex button</button>
    <input type="text" name="q">
    <input type="HIDDEN" name="csrf">
    <input type="hidden" tabindex="0" name="csrf2">
    <input type="text" disabled>
    <select><option>One</option></select>
    <select disabled></select>
    <textarea></textarea>
    <textarea disabled></textarea>
    <details><summary>Expand</summary></details>
    <summary>Orphan summary</summary>
    <div tabindex="0">Custom widget</div>
    <div tabindex="2">Ordered widget</div>
    <div tabindex="not-a-number">Invalid tabindex</div>
    <fieldset disabled tabindex="0"><legend>Disabled fieldset</legend></fieldset>
    <div hidden><a href="/hidden">Hidden child</a><button>Hidden btn</button></div>
    <section inert><a href="/inert">Inert child</a><input type="text"></section>
    <button hidden>Self hidden</button>
    <a href="/self-inert" inert>Self inert</a>
</body>
</html>
HTML;

        // Focusable: a[@href], area[@href], button, input[text], select, textarea, details>summary, div[tabindex=0], div[tabindex=2] = 9
        self::assertSame([
            'focusable_elements' => 9,
            'inline_styles' => 0,
            'inline_scripts' => 0,
        ], HtmlDocumentMetrics::inspect($html));
    }

    public function testCountsInlineStylesAndExecutableInlineScriptsWhileIgnoringExternalAndDataBlocks(): void
    {
        $html = <<<'HTML'
<!DOCTYPE html>
<html>
<head>
    <link rel="stylesheet" href="/app.css">
    <style>body { color: #111; }</style>
    <script src="/app.js"></script>
    <script type="application/json">{"theme":"light"}</script>
    <script type="application/ld+json">{"@type":"WebPage"}</script>
    <script type="importmap">{"imports":{}}</script>
    <script>window.boot = true;</script>
    <script type="text/javascript; charset=utf-8">console.log(1);</script>
    <script type="module">export const x = 1;</script>
    <script src="   ">blankSrcCountsAsInline();</script>
</head>
<body onload="init()">
    <h1 style="color: red" data-onclick="ignored" on-custom="ignored">Title</h1>
    <button style="" onclick="save()" onsubmit="noop()">Save</button>
</body>
</html>
HTML;

        // focusable: 1 (<button>)
        // inline_styles: 1 (<style>) + 2 (@style on h1 and button) = 3
        // inline_scripts: 4 (<script>, text/javascript, module, blank src) + 3 (onload, onclick, onsubmit) = 7
        self::assertSame([
            'focusable_elements' => 1,
            'inline_styles' => 3,
            'inline_scripts' => 7,
        ], HtmlDocumentMetrics::inspect($html));
    }

    public function testSkipsTemplateContentsAndDisabledFieldsetDescendantsExceptFirstDirectLegend(): void
    {
        $html = <<<'HTML'
<!DOCTYPE html>
<html>
<body>
    <template tabindex="0">
        <style>body { color: red; }</style>
        <script>alert(1);</script>
        <button style="color: blue" onclick="noop()">Inside template</button>
        <a href="/template-link">Template link</a>
    </template>
    <fieldset disabled>
        <legend>
            <button>Allowed in first legend</button>
            <fieldset disabled>
                <input type="text" name="nested-disabled">
            </fieldset>
        </legend>
        <legend>
            <button>Disabled in second legend</button>
        </legend>
        <button>Disabled in fieldset body</button>
        <input type="text" tabindex="0">
        <select><option>Disabled select</option></select>
        <textarea>Disabled textarea</textarea>
    </fieldset>
    <fieldset disabled>
        <div>
            <legend><button>Non-direct legend is still disabled</button></legend>
        </div>
    </fieldset>
</body>
</html>
HTML;

        // Only the <button> inside the first direct <legend> of the first disabled fieldset is focusable.
        // Everything inside <template> (including style, script, onclick, button, link) is ignored.
        self::assertSame([
            'focusable_elements' => 1,
            'inline_styles' => 0,
            'inline_scripts' => 0,
        ], HtmlDocumentMetrics::inspect($html));
    }
}
