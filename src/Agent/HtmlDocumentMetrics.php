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
 * Deterministic structural observation of an HTML document for keyboard focusability, strict-CSP inline counts,
 * duplicate HTML IDs, and duplicate ARIA landmarks.
 *
 * @phpstan-type BaseMetrics array{focusable_elements: int, inline_styles: int, inline_scripts: int, duplicate_ids: int, duplicate_id_samples: list<string>, duplicate_landmarks: int, duplicate_landmark_samples: list<string>}
 * @phpstan-type CspMetrics array{focusable_elements: int, inline_styles: int, inline_scripts: int, duplicate_ids: int, duplicate_id_samples: list<string>, duplicate_landmarks: int, duplicate_landmark_samples: list<string>, csp_blocks_inline_styles: bool, csp_blocks_inline_scripts: bool, csp_present?: true, blocked_inline_style_elements?: int, blocked_inline_style_attrs?: int, blocked_inline_script_elements?: int, blocked_inline_script_attrs?: int}
 *
 * @internal
 */
final class HtmlDocumentMetrics
{
    /** Largest HTML body parsed (2 MiB); larger documents are skipped rather than risking excessive parse cost. */
    public const MAX_BYTES = 2_097_152;

    /** Maximum number of duplicate ID or duplicate landmark samples returned per document. */
    public const MAX_SAMPLES = 5;

    /** Lowercased MIME/script types treated as executable JavaScript when `<script>` carries no `src`. */
    private const EXECUTABLE_SCRIPT_TYPES = [
        'text/javascript',
        'application/javascript',
        'application/ecmascript',
        'text/ecmascript',
        'module',
        'text/jscript',
        'text/livescript',
        'text/x-javascript',
        'text/x-ecmascript',
    ];

    /** Form controls excluded from focusability when carrying `@disabled`, even with `@tabindex >= 0`. */
    private const DISABLEABLE_CONTROLS = [
        'button',
        'input',
        'select',
        'textarea',
        'fieldset',
        'optgroup',
        'option',
    ];

    /**
     * Parses `$html` with libxml without network access and returns structural counts, or `null` when
     * the input is blank, exceeds {@see self::MAX_BYTES}, cannot be parsed, or DOM support is unavailable.
     *
     * @return BaseMetrics|null
     */
    public static function inspect(string $html): ?array
    {
        $analyzed = self::analyze($html, null);
        if ($analyzed === null) {
            return null;
        }
        unset(
            $analyzed['csp_blocks_inline_styles'],
            $analyzed['csp_blocks_inline_scripts'],
            $analyzed['csp_present'],
            $analyzed['blocked_inline_style_elements'],
            $analyzed['blocked_inline_style_attrs'],
            $analyzed['blocked_inline_script_elements'],
            $analyzed['blocked_inline_script_attrs'],
        );

        return $analyzed;
    }

    /**
     * Parses `$html` and evaluates whether `$csp` blocks any inline style or inline script present on the page
     * (honoring matching CSP nonces, hashes, and `'unsafe-hashes'`).
     *
     * @return CspMetrics|null
     */
    public static function inspectWithCsp(string $html, HtmlCspPolicy $csp): ?array
    {
        return self::analyze($html, $csp);
    }

    /** @return CspMetrics|null */
    private static function analyze(string $html, ?HtmlCspPolicy $csp): ?array
    {
        if ($html === '' || trim($html) === '' || \strlen($html) > self::MAX_BYTES || !class_exists(\DOMDocument::class)) {
            return null;
        }

        $previous = libxml_use_internal_errors(true);
        libxml_clear_errors();
        try {
            $dom = new \DOMDocument();
            if (!$dom->loadHTML('<?xml encoding="utf-8" ?>' . $html, \LIBXML_NOERROR | \LIBXML_NOWARNING | \LIBXML_NONET)) {
                return null;
            }

            $elements = self::activeElements($dom);
            $counts = self::countElements($elements, $csp);
            $landmarks = HtmlLandmarkInspector::inspect($elements, self::MAX_SAMPLES);
            $blockedStyles = $counts['blocked_style_elems'] + $counts['blocked_style_attrs'];
            $blockedScripts = $counts['blocked_script_elems'] + $counts['blocked_script_attrs'];

            return [
                'focusable_elements' => $counts['focusable'],
                'inline_styles' => $counts['styles'],
                'inline_scripts' => $counts['scripts'],
                'duplicate_ids' => $landmarks['duplicate_ids'],
                'duplicate_id_samples' => $landmarks['duplicate_id_samples'],
                'duplicate_landmarks' => $landmarks['duplicate_landmarks'],
                'duplicate_landmark_samples' => $landmarks['duplicate_landmark_samples'],
                'csp_blocks_inline_styles' => $csp !== null && ($counts['styles'] > 0 ? $blockedStyles > 0 : $csp->blocksInlineStyles()),
                'csp_blocks_inline_scripts' => $csp !== null && ($counts['scripts'] > 0 ? $blockedScripts > 0 : $csp->blocksInlineScripts()),
                ...($csp !== null && $csp->isPresent() ? ['csp_present' => true] : []),
                ...($counts['blocked_style_elems'] > 0 ? ['blocked_inline_style_elements' => $counts['blocked_style_elems']] : []),
                ...($counts['blocked_style_attrs'] > 0 ? ['blocked_inline_style_attrs' => $counts['blocked_style_attrs']] : []),
                ...($counts['blocked_script_elems'] > 0 ? ['blocked_inline_script_elements' => $counts['blocked_script_elems']] : []),
                ...($counts['blocked_script_attrs'] > 0 ? ['blocked_inline_script_attrs' => $counts['blocked_script_attrs']] : []),
            ];
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }

    /**
     * @return list<\DOMElement>
     */
    private static function activeElements(\DOMDocument $dom): array
    {
        $elements = [];
        foreach ($dom->getElementsByTagName('*') as $element) {
            if (!self::isInsideTemplate($element)) {
                $elements[] = $element;
            }
        }

        return $elements;
    }

    /**
     * @param list<\DOMElement> $elements
     *
     * @return array{focusable: int, styles: int, scripts: int, blocked_style_elems: int, blocked_style_attrs: int, blocked_script_elems: int, blocked_script_attrs: int}
     */
    private static function countElements(array $elements, ?HtmlCspPolicy $csp): array
    {
        $counts = [
            'focusable' => 0,
            'styles' => 0,
            'scripts' => 0,
            'blocked_style_elems' => 0,
            'blocked_style_attrs' => 0,
            'blocked_script_elems' => 0,
            'blocked_script_attrs' => 0,
        ];

        foreach ($elements as $element) {
            $tag = strtolower($element->tagName);
            if (self::isKeyboardFocusable($element, $tag)) {
                ++$counts['focusable'];
            }
            if ($tag === 'style') {
                ++$counts['styles'];
                if ($csp !== null && !$csp->allowsInlineStyleElement($element->hasAttribute('nonce') ? $element->getAttribute('nonce') : null, $element->textContent)) {
                    ++$counts['blocked_style_elems'];
                }
            }
            if ($tag === 'script' && self::isExecutableInlineScript($element)) {
                ++$counts['scripts'];
                if ($csp !== null && !$csp->allowsInlineScriptElement($element->hasAttribute('nonce') ? $element->getAttribute('nonce') : null, $element->textContent)) {
                    ++$counts['blocked_script_elems'];
                }
            }
            self::countInlineAttributes($element, $csp, $counts);
        }

        return $counts;
    }

    /**
     * @param array{focusable: int, styles: int, scripts: int, blocked_style_elems: int, blocked_style_attrs: int, blocked_script_elems: int, blocked_script_attrs: int} $counts
     */
    private static function countInlineAttributes(\DOMElement $element, ?HtmlCspPolicy $csp, array &$counts): void
    {
        if (!$element->hasAttributes()) {
            return;
        }
        foreach ($element->attributes as $attribute) {
            $attrName = strtolower($attribute->name);
            if ($attrName === 'style') {
                ++$counts['styles'];
                if ($csp !== null && !$csp->allowsInlineStyleAttribute($attribute->value)) {
                    ++$counts['blocked_style_attrs'];
                }
            } elseif (preg_match('/\Aon[a-z]+\z/i', $attrName) === 1) {
                ++$counts['scripts'];
                if ($csp !== null && !$csp->allowsInlineScriptAttribute($attribute->value)) {
                    ++$counts['blocked_script_attrs'];
                }
            }
        }
    }

    private static function isKeyboardFocusable(\DOMElement $element, string $tag): bool
    {
        if ($tag === 'template' || self::isHiddenOrInert($element)) {
            return false;
        }

        $tabIndex = self::parseTabIndex($element);
        if ($tabIndex !== null && $tabIndex < 0) {
            return false;
        }

        if ($tag === 'input' && strtolower(trim($element->getAttribute('type'))) === 'hidden') {
            return false;
        }

        if (\in_array($tag, self::DISABLEABLE_CONTROLS, true) && ($element->hasAttribute('disabled') || self::isInDisabledFieldset($element))) {
            return false;
        }

        if ($tabIndex !== null) {
            return true;
        }

        return match ($tag) {
            'a', 'area' => $element->hasAttribute('href'),
            'button', 'input', 'select', 'textarea' => true,
            'summary' => $element->parentNode instanceof \DOMElement && strtolower($element->parentNode->tagName) === 'details',
            default => false,
        };
    }

    private static function isInsideTemplate(\DOMElement $element): bool
    {
        $node = $element->parentNode;
        while ($node instanceof \DOMElement) {
            if (strtolower($node->tagName) === 'template') {
                return true;
            }
            $node = $node->parentNode;
        }

        return false;
    }

    /**
     * HTML Living Standard: a form control is disabled by an ancestor `<fieldset disabled>` unless
     * it is a descendant of that fieldset's first direct `<legend>` child element.
     */
    private static function isInDisabledFieldset(\DOMElement $element): bool
    {
        $childOnPath = $element;
        $parent = $element->parentNode;
        while ($parent instanceof \DOMElement) {
            if (strtolower($parent->tagName) === 'fieldset' && $parent->hasAttribute('disabled')) {
                $firstLegend = self::firstLegendChild($parent);
                if ($firstLegend === null || !$firstLegend->isSameNode($childOnPath)) {
                    return true;
                }
            }
            $childOnPath = $parent;
            $parent = $parent->parentNode;
        }

        return false;
    }

    private static function firstLegendChild(\DOMElement $fieldset): ?\DOMElement
    {
        foreach ($fieldset->childNodes as $child) {
            if ($child instanceof \DOMElement && strtolower($child->tagName) === 'legend') {
                return $child;
            }
        }

        return null;
    }

    private static function isHiddenOrInert(\DOMElement $element): bool
    {
        $node = $element;
        while ($node instanceof \DOMElement) {
            if ($node->hasAttribute('hidden') || $node->hasAttribute('inert')) {
                return true;
            }
            $node = $node->parentNode;
        }

        return false;
    }

    private static function parseTabIndex(\DOMElement $element): ?int
    {
        if (!$element->hasAttribute('tabindex')) {
            return null;
        }
        $raw = trim($element->getAttribute('tabindex'));

        return preg_match('/\A[+-]?\d+\z/', $raw) === 1 ? (int) $raw : null;
    }

    private static function isExecutableInlineScript(\DOMElement $element): bool
    {
        if ($element->hasAttribute('src') && trim($element->getAttribute('src')) !== '') {
            return false;
        }
        if (trim($element->textContent) === '') {
            return false;
        }
        $type = strtolower(trim(explode(';', $element->getAttribute('type'), 2)[0]));

        return $type === '' || \in_array($type, self::EXECUTABLE_SCRIPT_TYPES, true);
    }
}
