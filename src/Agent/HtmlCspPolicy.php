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

namespace Milpa\AppRuntime\Agent;

/**
 * Evaluates response `Content-Security-Policy` headers for inline `<style>` / `<script>` and inline attribute
 * enforcement according to the W3C CSP Level 3 directive fallback chain and multi-header intersection rules.
 *
 * `Content-Security-Policy-Report-Only` headers never block execution and are ignored.
 *
 * @internal
 */
final class HtmlCspPolicy
{
    private const STYLE_ELEMENT_CHAIN = ['style-src-elem', 'style-src', 'default-src'];
    private const STYLE_ATTR_CHAIN = ['style-src-attr', 'style-src', 'default-src'];
    private const SCRIPT_ELEMENT_CHAIN = ['script-src-elem', 'script-src', 'default-src'];
    private const SCRIPT_ATTR_CHAIN = ['script-src-attr', 'script-src', 'default-src'];

    /** @var list<array<string, list<string>>> */
    private array $policies;

    /**
     * @param list<array<string, list<string>>> $policies
     */
    private function __construct(array $policies)
    {
        $this->policies = $policies;
    }

    /**
     * Builds a policy evaluator from raw HTTP response header lines (e.g. `Content-Security-Policy: default-src 'self'`).
     *
     * @param list<string> $headers
     */
    public static function fromHeaders(array $headers): self
    {
        $values = [];
        foreach ($headers as $line) {
            if (stripos($line, 'content-security-policy:') === 0) {
                $values[] = trim(substr($line, 24));
            }
        }

        return self::fromValues($values);
    }

    /**
     * Builds a policy evaluator from raw `Content-Security-Policy` header values.
     *
     * @param list<string> $values
     */
    public static function fromValues(array $values): self
    {
        $policies = [];
        foreach ($values as $value) {
            foreach (explode(',', $value) as $segment) {
                $directives = self::parsePolicy($segment);
                if ($directives !== []) {
                    $policies[] = $directives;
                }
            }
        }

        return new self($policies);
    }

    /**
     * Whether an inline `<style>` element (optionally carrying `$nonce` and `$textContent`) is allowed by every policy.
     */
    public function allowsInlineStyleElement(?string $nonce = null, ?string $textContent = null): bool
    {
        return $this->allPoliciesAllow(self::STYLE_ELEMENT_CHAIN, isScript: false, isElement: true, nonce: $nonce, textContent: $textContent);
    }

    /**
     * Whether an inline `style="..."` attribute is allowed by every policy.
     */
    public function allowsInlineStyleAttribute(): bool
    {
        return $this->allPoliciesAllow(self::STYLE_ATTR_CHAIN, isScript: false, isElement: false, nonce: null, textContent: null);
    }

    /**
     * Whether an executable inline `<script>` element (optionally carrying `$nonce` and `$textContent`) is allowed by every policy.
     */
    public function allowsInlineScriptElement(?string $nonce = null, ?string $textContent = null): bool
    {
        return $this->allPoliciesAllow(self::SCRIPT_ELEMENT_CHAIN, isScript: true, isElement: true, nonce: $nonce, textContent: $textContent);
    }

    /**
     * Whether an inline `on*` event handler attribute is allowed by every policy.
     */
    public function allowsInlineScriptAttribute(): bool
    {
        return $this->allPoliciesAllow(self::SCRIPT_ATTR_CHAIN, isScript: true, isElement: false, nonce: null, textContent: null);
    }

    /**
     * Whether any enforcing policy blocks un-nonced inline styles (elements or attributes).
     */
    public function blocksInlineStyles(): bool
    {
        return !$this->allowsInlineStyleElement() || !$this->allowsInlineStyleAttribute();
    }

    /**
     * Whether any enforcing policy blocks un-nonced inline scripts (elements or event handler attributes).
     */
    public function blocksInlineScripts(): bool
    {
        return !$this->allowsInlineScriptElement() || !$this->allowsInlineScriptAttribute();
    }

    /**
     * @return array<string, list<string>>
     */
    private static function parsePolicy(string $policy): array
    {
        $directives = [];
        foreach (explode(';', $policy) as $part) {
            $trimmed = trim($part);
            if ($trimmed === '') {
                continue;
            }
            $tokens = preg_split('/\s+/', $trimmed);
            if ($tokens === false || $tokens[0] === '') {
                continue;
            }
            $name = strtolower($tokens[0]);
            // W3C CSP3 §2.2.1: duplicate directive names in the same policy are ignored after the first.
            if (!\array_key_exists($name, $directives)) {
                $directives[$name] = \array_slice($tokens, 1);
            }
        }

        return $directives;
    }

    /**
     * @param list<string> $chain
     */
    private function allPoliciesAllow(array $chain, bool $isScript, bool $isElement, ?string $nonce, ?string $textContent): bool
    {
        foreach ($this->policies as $directives) {
            $sources = self::effectiveSources($directives, $chain);
            if ($sources === null) {
                continue;
            }
            if (!self::directiveAllows($sources, $isScript, $isElement, $nonce, $textContent)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param array<string, list<string>> $directives
     * @param list<string>                $chain
     *
     * @return list<string>|null
     */
    private static function effectiveSources(array $directives, array $chain): ?array
    {
        foreach ($chain as $name) {
            if (\array_key_exists($name, $directives)) {
                return $directives[$name];
            }
        }

        return null;
    }

    /**
     * @param list<string> $sources
     */
    private static function directiveAllows(array $sources, bool $isScript, bool $isElement, ?string $nonce, ?string $textContent): bool
    {
        $hasUnsafeInline = false;
        $hasNonceOrHash = false;
        $hasStrictDynamic = false;
        $normalizedNonce = $nonce !== null ? trim($nonce) : '';

        foreach ($sources as $token) {
            $lower = strtolower($token);
            if ($lower === "'unsafe-inline'") {
                $hasUnsafeInline = true;
                continue;
            }
            if ($isScript && $lower === "'strict-dynamic'") {
                $hasStrictDynamic = true;
                continue;
            }
            if (preg_match("/\\A'nonce-([^']+)'\\z/i", $token, $match) === 1) {
                $hasNonceOrHash = true;
                if ($isElement && $normalizedNonce !== '' && $match[1] === $normalizedNonce) {
                    return true;
                }
                continue;
            }
            if (preg_match("/\\A'(sha(?:256|384|512))-([A-Za-z0-9+\\/_-]+={0,2})'\\z/i", $token, $match) === 1) {
                $hasNonceOrHash = true;
                if ($isElement && $textContent !== null && self::matchesHash(strtolower($match[1]), $match[2], $textContent)) {
                    return true;
                }
            }
        }

        if (!$hasUnsafeInline || $hasNonceOrHash) {
            return false;
        }

        return !$isScript || !$hasStrictDynamic;
    }

    private static function matchesHash(string $algorithm, string $expected, string $textContent): bool
    {
        $actual = base64_encode(hash($algorithm, $textContent, true));
        $normalizedExpected = strtr($expected, '-_', '+/');

        return $actual === $normalizedExpected || rtrim($actual, '=') === rtrim($normalizedExpected, '=');
    }
}
