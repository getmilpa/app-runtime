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
use PHPUnit\Framework\TestCase;

final class HtmlCspPolicyTest extends TestCase
{
    public function testEmptyAndReportOnlyHeadersNeverBlockInlineStylesOrScripts(): void
    {
        $none = HtmlCspPolicy::fromHeaders(['Content-Type: text/html']);
        self::assertFalse($none->blocksInlineStyles());
        self::assertFalse($none->blocksInlineScripts());
        self::assertTrue($none->allowsInlineStyleElement());
        self::assertTrue($none->allowsInlineScriptElement());

        $reportOnly = HtmlCspPolicy::fromHeaders([
            "Content-Security-Policy-Report-Only: default-src 'none'; style-src 'self'; script-src 'self'",
        ]);
        self::assertFalse($reportOnly->blocksInlineStyles());
        self::assertFalse($reportOnly->blocksInlineScripts());
        self::assertTrue($reportOnly->allowsInlineStyleElement());
        self::assertTrue($reportOnly->allowsInlineStyleAttribute());
        self::assertTrue($reportOnly->allowsInlineScriptElement());
        self::assertTrue($reportOnly->allowsInlineScriptAttribute());
    }

    public function testDefaultSrcAndStyleSrcAndScriptSrcFallbackChain(): void
    {
        $styleOnly = HtmlCspPolicy::fromHeaders(["Content-Security-Policy: style-src 'self'"]);
        self::assertTrue($styleOnly->blocksInlineStyles());
        self::assertFalse($styleOnly->allowsInlineStyleElement());
        self::assertFalse($styleOnly->allowsInlineStyleAttribute());
        self::assertFalse($styleOnly->blocksInlineScripts());
        self::assertTrue($styleOnly->allowsInlineScriptElement());

        $defaultSelf = HtmlCspPolicy::fromHeaders(["content-security-policy: default-src 'self'"]);
        self::assertTrue($defaultSelf->blocksInlineStyles());
        self::assertTrue($defaultSelf->blocksInlineScripts());
        self::assertFalse($defaultSelf->allowsInlineStyleElement());
        self::assertFalse($defaultSelf->allowsInlineScriptElement());

        $styleUnsafeInline = HtmlCspPolicy::fromHeaders(["Content-Security-Policy: default-src 'self'; style-src 'self' 'unsafe-inline'"]);
        self::assertFalse($styleUnsafeInline->blocksInlineStyles());
        self::assertTrue($styleUnsafeInline->allowsInlineStyleElement());
        self::assertTrue($styleUnsafeInline->allowsInlineStyleAttribute());
        self::assertTrue($styleUnsafeInline->blocksInlineScripts());

        $elemVsAttr = HtmlCspPolicy::fromHeaders([
            "Content-Security-Policy: style-src-elem 'self'; style-src-attr 'unsafe-inline'; script-src-elem 'unsafe-inline'; script-src-attr 'none'",
        ]);
        self::assertFalse($elemVsAttr->allowsInlineStyleElement());
        self::assertTrue($elemVsAttr->allowsInlineStyleAttribute());
        self::assertTrue($elemVsAttr->allowsInlineScriptElement());
        self::assertFalse($elemVsAttr->allowsInlineScriptAttribute());

        $unrelated = HtmlCspPolicy::fromHeaders(["Content-Security-Policy: img-src 'self'; frame-ancestors 'none'"]);
        self::assertFalse($unrelated->blocksInlineStyles());
        self::assertFalse($unrelated->blocksInlineScripts());
    }

    public function testNoncesHashesAndStrictDynamicOverrideUnsafeInlineAndAllowMatchingElementsOnly(): void
    {
        $styleNonce = HtmlCspPolicy::fromValues(["style-src 'self' 'unsafe-inline' 'nonce-abc'"]);
        self::assertTrue($styleNonce->isPresent());
        self::assertTrue($styleNonce->blocksInlineStyles());
        self::assertFalse($styleNonce->allowsInlineStyleElement(), 'nonce disables unsafe-inline for un-nonced <style>');
        self::assertFalse($styleNonce->allowsInlineStyleElement('wrong'));
        self::assertFalse($styleNonce->allowsInlineStyleElement('ABC'), 'CSP nonces are case-sensitive');
        self::assertFalse($styleNonce->allowsInlineStyleElement(' abc '), 'CSP3 §6.6.1.1 nonces are exact without trimming whitespace');
        self::assertFalse($styleNonce->allowsInlineStyleElement(''));
        self::assertTrue($styleNonce->allowsInlineStyleElement('abc'));
        self::assertFalse($styleNonce->allowsInlineStyleAttribute('color:red'), 'nonces never permit inline style attributes');

        // Malformed nonce tokens outside base64-value grammar must not disable 'unsafe-inline'.
        $malformedNonce = HtmlCspPolicy::fromValues(["style-src 'self' 'unsafe-inline' 'nonce-***'"]);
        self::assertTrue($malformedNonce->allowsInlineStyleElement());
        self::assertFalse($malformedNonce->blocksInlineStyles());

        $scriptNonce = HtmlCspPolicy::fromValues(["script-src 'self' 'unsafe-inline' 'nonce-s123'"]);
        self::assertFalse($scriptNonce->allowsInlineScriptElement());
        self::assertTrue($scriptNonce->allowsInlineScriptElement('s123'));
        self::assertFalse($scriptNonce->allowsInlineScriptAttribute('save()'));

        $strictDynamic = HtmlCspPolicy::fromValues(["script-src 'self' 'unsafe-inline' 'strict-dynamic'"]);
        self::assertFalse($strictDynamic->allowsInlineScriptElement());
        self::assertFalse($strictDynamic->allowsInlineScriptAttribute('save()'));

        $css = 'body { color: red; }';
        $hash = base64_encode(hash('sha256', $css, true));
        $styleHash = HtmlCspPolicy::fromValues(["style-src 'self' 'unsafe-inline' 'sha256-{$hash}'"]);
        self::assertFalse($styleHash->allowsInlineStyleElement(null, 'body { color: blue; }'));
        self::assertTrue($styleHash->allowsInlineStyleElement(null, $css));
        self::assertFalse($styleHash->allowsInlineStyleAttribute($css), 'attribute hash requires unsafe-hashes');

        // W3C CSP3 'unsafe-hashes' permits hashed inline style and event-handler attributes.
        $attrCss = 'color:red';
        $attrCssHash = base64_encode(hash('sha256', $attrCss, true));
        $attrJs = 'save()';
        $attrJsHash = base64_encode(hash('sha256', $attrJs, true));
        $unsafeHashes = HtmlCspPolicy::fromValues([
            "style-src 'self' 'unsafe-hashes' 'sha256-{$attrCssHash}'; script-src 'self' 'unsafe-hashes' 'sha256-{$attrJsHash}'",
        ]);
        self::assertTrue($unsafeHashes->allowsInlineStyleAttribute($attrCss));
        self::assertFalse($unsafeHashes->allowsInlineStyleAttribute('color:blue'));
        self::assertTrue($unsafeHashes->allowsInlineScriptAttribute($attrJs));
        self::assertFalse($unsafeHashes->allowsInlineScriptAttribute('other()'));
    }

    public function testMultipleHeadersCommaPoliciesAndDuplicateDirectivesIntersectFailClosed(): void
    {
        $multiHeader = HtmlCspPolicy::fromHeaders([
            "Content-Security-Policy: style-src 'self' 'unsafe-inline'",
            "Content-Security-Policy: style-src 'self'",
        ]);
        self::assertTrue($multiHeader->blocksInlineStyles());
        self::assertFalse($multiHeader->allowsInlineStyleElement());

        $multiHeaderNonce = HtmlCspPolicy::fromHeaders([
            "Content-Security-Policy: style-src 'self' 'nonce-abc'",
            "Content-Security-Policy: style-src 'self'",
        ]);
        self::assertFalse($multiHeaderNonce->allowsInlineStyleElement('abc'), 'second header lacks the nonce');

        $commaPolicies = HtmlCspPolicy::fromHeaders([
            "Content-Security-Policy: style-src 'unsafe-inline', style-src 'self'",
        ]);
        self::assertFalse($commaPolicies->allowsInlineStyleElement());

        // Discriminating comma-split check: without splitting on ',', `'unsafe-inline',` would fail to match.
        $commaAllowing = HtmlCspPolicy::fromHeaders([
            "Content-Security-Policy: default-src 'self' 'unsafe-inline', img-src 'self'",
        ]);
        self::assertTrue($commaAllowing->allowsInlineStyleElement());
        self::assertFalse($commaAllowing->blocksInlineStyles());

        // W3C CSP3 §2.2.1: first directive wins when a directive name repeats in one policy.
        $duplicateDirective = HtmlCspPolicy::fromValues(["style-src 'self'; style-src 'unsafe-inline'"]);
        self::assertFalse($duplicateDirective->allowsInlineStyleElement());

        $emptyDirective = HtmlCspPolicy::fromValues(['style-src; script-src']);
        self::assertFalse($emptyDirective->allowsInlineStyleElement());
        self::assertFalse($emptyDirective->allowsInlineScriptElement());
    }
}
