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

use Milpa\AppRuntime\Agent\HtmlCspPolicy;
use Milpa\AppRuntime\Agent\HtmlDocumentMetrics;
use Milpa\AppRuntime\Agent\HtmlLandmarkInspector;
use Milpa\AppRuntime\Agent\HtmlObservation;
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
            'duplicate_ids' => 0,
            'duplicate_id_samples' => [],
            'duplicate_landmarks' => 0,
            'duplicate_landmark_samples' => [],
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
            'duplicate_ids' => 0,
            'duplicate_id_samples' => [],
            'duplicate_landmarks' => 0,
            'duplicate_landmark_samples' => [],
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
            'duplicate_ids' => 0,
            'duplicate_id_samples' => [],
            'duplicate_landmarks' => 0,
            'duplicate_landmark_samples' => [],
        ], HtmlDocumentMetrics::inspect($html));
    }

    public function testDetectsDuplicateIdsWithBoundedSortedSamplesAndIgnoresBlankCaseDifferencesAndTemplates(): void
    {
        $html = <<<'HTML'
<!DOCTYPE html>
<html>
<body>
    <div id="">blank 1</div>
    <div id="   ">blank 2</div>
    <div id="Case">upper</div>
    <div id="case">lower</div>
    <template><div id="tpl">1</div><div id="tpl">2</div></template>
    <p id="zeta">1</p><p id="zeta">2</p>
    <p id="alpha">1</p><p id="alpha">2</p><p id="alpha">3</p>
    <p id="beta">1</p><p id="beta">2</p>
    <p id="gamma">1</p><p id="gamma">2</p>
    <p id="delta">1</p><p id="delta">2</p>
    <p id="epsilon">1</p><p id="epsilon">2</p>
</body>
</html>
HTML;

        $metrics = HtmlDocumentMetrics::inspect($html);
        self::assertNotNull($metrics);
        self::assertSame(6, $metrics['duplicate_ids']);
        self::assertSame(['alpha', 'beta', 'delta', 'epsilon', 'gamma'], $metrics['duplicate_id_samples']);
        self::assertSame(0, $metrics['duplicate_landmarks']);
        self::assertSame([], $metrics['duplicate_landmark_samples']);
    }

    public function testDetectsDuplicateAriaLandmarksWithoutFalsePositivesOnPlainSectionsOrDistinctLabels(): void
    {
        $violating = <<<'HTML'
<!DOCTYPE html>
<html>
<body>
    <nav><a href="/a">A</a></nav>
    <nav><a href="/b">B</a></nav>
    <main>First</main>
    <main>Second</main>
    <section aria-labelledby="section-heading">
        <h2 id="section-heading">Overview</h2>
    </section>
    <section aria-labelledby="section-heading">
        <h2 id="section-heading">Details</h2>
    </section>
</body>
</html>
HTML;

        $bad = HtmlDocumentMetrics::inspect($violating);
        self::assertNotNull($bad);
        self::assertSame(1, $bad['duplicate_ids']);
        self::assertSame(['section-heading'], $bad['duplicate_id_samples']);
        self::assertSame(3, $bad['duplicate_landmarks']);
        self::assertSame(
            ['main:(unlabelled)', 'navigation:(unlabelled)', 'region:"Overview"'],
            $bad['duplicate_landmark_samples'],
        );

        $clean = <<<'HTML'
<!DOCTYPE html>
<html>
<body>
    <header>Site Header</header>
    <nav aria-label="Primary"><a href="/a">A</a></nav>
    <nav aria-label="Footer"><a href="/b">B</a></nav>
    <main>
        <section><header>Section Header 1</header><form><button>Go</button></form></section>
        <section><header>Section Header 2</header><form><button>Send</button></form></section>
        <article><header>Post Header</header><footer>Post Footer</footer></article>
        <section aria-labelledby="h-one"><h2 id="h-one">Stats</h2></section>
        <section aria-labelledby="h-two"><h2 id="h-two">Logs</h2></section>
        <nav role="presentation">Not a landmark</nav>
        <nav hidden>Hidden nav</nav>
        <nav aria-hidden="true">Aria hidden nav</nav>
    </main>
    <footer>Site Footer</footer>
</body>
</html>
HTML;

        $ok = HtmlDocumentMetrics::inspect($clean);
        self::assertNotNull($ok);
        self::assertSame(0, $ok['duplicate_ids']);
        self::assertSame([], $ok['duplicate_id_samples']);
        self::assertSame(0, $ok['duplicate_landmarks']);
        self::assertSame([], $ok['duplicate_landmark_samples']);
    }

    public function testInspectWithCspHonorsMatchingNoncesAndFlagsBlockedInlineStylesOrScripts(): void
    {
        $noncePolicy = HtmlCspPolicy::fromValues(["style-src 'self' 'unsafe-inline' 'nonce-abc'; script-src 'self' 'nonce-xyz'"]);

        $allowed = HtmlDocumentMetrics::inspectWithCsp(
            '<html><head><style nonce="abc">body{}</style><script nonce="xyz">boot();</script></head><body><a href="/">Home</a></body></html>',
            $noncePolicy,
        );
        self::assertNotNull($allowed);
        self::assertSame(1, $allowed['inline_styles']);
        self::assertSame(1, $allowed['inline_scripts']);
        self::assertFalse($allowed['csp_blocks_inline_styles'], 'matching style nonce must not false-positive');
        self::assertFalse($allowed['csp_blocks_inline_scripts'], 'matching script nonce must not false-positive');

        $unnonced = HtmlDocumentMetrics::inspectWithCsp(
            '<html><head><style>body{}</style></head><body><button onclick="x()">Go</button></body></html>',
            $noncePolicy,
        );
        self::assertNotNull($unnonced);
        self::assertTrue($unnonced['csp_blocks_inline_styles']);
        self::assertTrue($unnonced['csp_blocks_inline_scripts']);

        $styleAttr = HtmlDocumentMetrics::inspectWithCsp(
            '<html><body><div style="color:red"><a href="/">Home</a></div></body></html>',
            $noncePolicy,
        );
        self::assertNotNull($styleAttr);
        self::assertTrue($styleAttr['csp_blocks_inline_styles'], 'nonces never allow style attributes');
        self::assertSame(1, $styleAttr['blocked_inline_style_attrs'] ?? null);
        self::assertArrayNotHasKey('blocked_inline_style_elements', $styleAttr);
        self::assertTrue($styleAttr['csp_blocks_inline_scripts'], 'policy still reports script blocking when 0 inline scripts');

        // 3 allowed nonced <style> + 1 blocked <style> reports 1 blocked element, not 4.
        $mixed = HtmlDocumentMetrics::inspectWithCsp(
            '<html><head><style nonce="abc">a{}</style><style nonce="abc">b{}</style><style nonce="abc">c{}</style><style>d{}</style></head><body><a href="/">Home</a></body></html>',
            $noncePolicy,
        );
        self::assertNotNull($mixed);
        self::assertSame(4, $mixed['inline_styles']);
        self::assertSame(1, $mixed['blocked_inline_style_elements'] ?? null);
        self::assertTrue($mixed['csp_blocks_inline_styles']);
        $note = HtmlObservation::note(['subject' => '/page', 'html' => $mixed]);
        self::assertStringContainsString('1 inline style blocked by Content-Security-Policy', $note);
        self::assertStringNotContainsString('4 inline styles', $note);

        // When active CSP already permits all inline styles via nonce, no misleading advisory note is emitted.
        $allAllowedNote = HtmlObservation::note(['subject' => '/page', 'html' => $allowed]);
        self::assertSame('', $allAllowedNote);

        // Blocked style attribute note must not falsely suggest adding a CSP nonce.
        $attrNote = HtmlObservation::note(['subject' => '/page', 'html' => $styleAttr]);
        self::assertStringContainsString('1 inline style attribute blocked by Content-Security-Policy', $attrNote);
        self::assertStringContainsString('CSP nonces do not apply to style attributes', $attrNote);

        // Empty/whitespace inline <script> elements are ignored.
        $emptyScripts = HtmlDocumentMetrics::inspect('<html><body><script></script><script>   </script><script type="importmap">{"imports":{}}</script><a href="/">Home</a></body></html>');
        self::assertNotNull($emptyScripts);
        self::assertSame(0, $emptyScripts['inline_scripts']);
    }

    public function testNumericAndOversizedMultilineDuplicateIdsArePreservedAndBounded(): void
    {
        $hugeId = "line-one\n\t" . str_repeat('x', 500);
        $html = '<!DOCTYPE html><html><body>'
            . '<div id="42">first</div><div id="42">second</div>'
            . '<div id="' . $hugeId . '">a</div><div id="' . $hugeId . '">b</div>'
            . '</body></html>';

        $metrics = HtmlDocumentMetrics::inspect($html);
        self::assertNotNull($metrics);
        self::assertSame(2, $metrics['duplicate_ids']);
        self::assertSame('42', $metrics['duplicate_id_samples'][0]);
        self::assertLessThanOrEqual(HtmlLandmarkInspector::MAX_LABEL_CHARS, mb_strlen($metrics['duplicate_id_samples'][1], 'UTF-8'));
        self::assertStringNotContainsString("\n", $metrics['duplicate_id_samples'][1]);

        $normalized = HtmlObservation::normalize([
            'focusable_elements' => 1,
            'inline_styles' => 0,
            'inline_scripts' => 0,
            'duplicate_ids' => 2,
            'duplicate_id_samples' => [42, "raw\n" . str_repeat('z', 200)],
            'duplicate_landmarks' => 0,
        ]);
        self::assertNotNull($normalized);
        self::assertSame('42', $normalized['duplicate_id_samples'][0] ?? null);
        self::assertLessThanOrEqual(HtmlLandmarkInspector::MAX_LABEL_CHARS, mb_strlen($normalized['duplicate_id_samples'][1] ?? '', 'UTF-8'));
        self::assertStringNotContainsString("\n", $normalized['duplicate_id_samples'][1] ?? '');
    }

    public function testHtmlAamLandmarkEdgeCasesAvoidFalsePositivesAndCatchNormalizedDuplicates(): void
    {
        // Valid HTML-AAM patterns that must produce 0 duplicate landmarks and 0 duplicate IDs:
        $validHtml = <<<'HTML'
<!DOCTYPE html>
<html>
<body>
    <header>Site Header</header>
    <nav title="Primary"><a href="/a">A</a></nav>
    <nav title="Secondary"><a href="/b">B</a></nav>
    <main>
        <article><aside>Article note 1</aside></article>
        <article><aside>Article note 2</aside></article>
        <section><aside>Section note 1</aside></section>
        <section><aside>Section note 2</aside></section>
        <div role="region">Unlabelled explicit region 1</div>
        <div role="region">Unlabelled explicit region 2</div>
        <div role="form">Unlabelled explicit form 1</div>
        <div role="form">Unlabelled explicit form 2</div>
        <div role="	article
">
            <header>Role-scoped header</header>
            <footer>Role-scoped footer</footer>
        </div>
        <dialog>
            <header>Closed dialog header</header>
            <footer>Closed dialog footer</footer>
        </dialog>
        <noscript>
            <nav id="ns-dup"><a href="/n1">N1</a></nav>
            <nav id="ns-dup"><a href="/n2">N2</a></nav>
        </noscript>
    </main>
    <footer>Site Footer</footer>
</body>
</html>
HTML;
        $clean = HtmlDocumentMetrics::inspect($validHtml);
        self::assertNotNull($clean);
        self::assertSame(0, $clean['duplicate_ids']);
        self::assertSame(0, $clean['duplicate_landmarks'], implode(', ', $clean['duplicate_landmark_samples']));

        // Individually verify hidden, inert, aria-hidden, closed dialog, and role-scoped aside behavior.
        self::assertSame(0, HtmlDocumentMetrics::inspect('<nav>A</nav><nav hidden>B</nav>')['duplicate_landmarks'] ?? null);
        self::assertSame(0, HtmlDocumentMetrics::inspect('<nav>A</nav><section inert><nav>B</nav></section>')['duplicate_landmarks'] ?? null);
        self::assertSame(0, HtmlDocumentMetrics::inspect('<nav>A</nav><nav aria-hidden="true">B</nav>')['duplicate_landmarks'] ?? null);
        self::assertSame(0, HtmlDocumentMetrics::inspect('<nav>A</nav><dialog><nav>B</nav></dialog>')['duplicate_landmarks'] ?? null);
        self::assertSame(1, HtmlDocumentMetrics::inspect('<header>Top</header><dialog open><header>Open</header></dialog>')['duplicate_landmarks'] ?? null);
        self::assertSame(0, HtmlDocumentMetrics::inspect('<aside>A</aside><div role="article"><aside>B</aside></div>')['duplicate_landmarks'] ?? null);
        self::assertSame(1, HtmlDocumentMetrics::inspect('<main><aside>A</aside><aside>B</aside></main>')['duplicate_landmarks'] ?? null);

        // Role fallback token (`role="foo navigation"`), case-insensitive landmark name collision, and multi-ID aria-labelledby.
        $edgeDuplicates = <<<'HTML'
<!DOCTYPE html>
<html>
<body>
    <span id="p1">Primary</span><span id="p2">Menu</span>
    <div role="foo navigation" aria-labelledby="p1 p2">A</div>
    <nav aria-label="primary menu">B</nav>
    <div role="region" aria-label="Panel">1</div>
    <div role="region" aria-label="panel">2</div>
</body>
</html>
HTML;
        $dups = HtmlDocumentMetrics::inspect($edgeDuplicates);
        self::assertNotNull($dups);
        self::assertSame(2, $dups['duplicate_landmarks']);
        self::assertSame(['navigation:"Primary Menu"', 'region:"Panel"'], $dups['duplicate_landmark_samples']);
    }
}
