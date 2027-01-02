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
 * Normalization and diagnostic notes for HTML structural metrics carried by route observations.
 *
 * @phpstan-type NormalizedHtml array{
 *     focusable_elements: int,
 *     inline_styles: int,
 *     inline_scripts: int,
 *     duplicate_ids: int,
 *     duplicate_id_samples?: list<string>,
 *     duplicate_landmarks: int,
 *     duplicate_landmark_samples?: list<string>,
 *     csp_blocks_inline_styles: bool,
 *     csp_blocks_inline_scripts: bool,
 *     csp_present?: true,
 *     blocked_inline_style_elements?: int,
 *     blocked_inline_style_attrs?: int,
 *     blocked_inline_script_elements?: int,
 *     blocked_inline_script_attrs?: int,
 * }
 *
 * @internal
 */
final class HtmlObservation
{
    /**
     * Validates structural HTML metrics reported by `house-observe.php` for a served HTML response,
     * defaulting optional fields for backward compatibility with older session receipts.
     *
     * @return NormalizedHtml|null
     */
    public static function normalize(mixed $raw): ?array
    {
        if (
            !\is_array($raw)
            || !\is_int($raw['focusable_elements'] ?? null) || $raw['focusable_elements'] < 0
            || !\is_int($raw['inline_styles'] ?? null) || $raw['inline_styles'] < 0
            || !\is_int($raw['inline_scripts'] ?? null) || $raw['inline_scripts'] < 0
        ) {
            return null;
        }

        $duplicateIds = self::nonNegativeInt($raw['duplicate_ids'] ?? null);
        $duplicateLandmarks = self::nonNegativeInt($raw['duplicate_landmarks'] ?? null);
        $idSamples = self::normalizeSamples($raw['duplicate_id_samples'] ?? null);
        $landmarkSamples = self::normalizeSamples($raw['duplicate_landmark_samples'] ?? null);
        $optional = self::optionalCspFields($raw);

        return [
            'focusable_elements' => $raw['focusable_elements'],
            'inline_styles' => $raw['inline_styles'],
            'inline_scripts' => $raw['inline_scripts'],
            'duplicate_ids' => $duplicateIds,
            ...($idSamples !== [] ? ['duplicate_id_samples' => $idSamples] : []),
            'duplicate_landmarks' => $duplicateLandmarks,
            ...($landmarkSamples !== [] ? ['duplicate_landmark_samples' => $landmarkSamples] : []),
            'csp_blocks_inline_styles' => ($raw['csp_blocks_inline_styles'] ?? false) === true,
            'csp_blocks_inline_scripts' => ($raw['csp_blocks_inline_scripts'] ?? false) === true,
            ...$optional,
        ];
    }

    /**
     * Actionable HTML diagnostics when a served HTML page has 0 focusable elements, inline styles/scripts,
     * duplicate HTML IDs, or duplicate ARIA landmarks.
     *
     * @param array<string, mixed> $entry
     */
    public static function note(array $entry): string
    {
        $html = self::normalize($entry['html'] ?? null);
        if ($html === null) {
            return '';
        }

        $subject = \is_string($entry['subject'] ?? null) ? $entry['subject'] : (string) ($entry['route'] ?? '');
        $notes = '';

        if ($html['focusable_elements'] === 0) {
            $notes .= " HTML check on {$subject}: 0 keyboard-focusable elements (Tab cannot focus any element — add a link, button, or control).";
        }
        $notes .= self::inlineNote($subject, $html);

        if ($html['duplicate_ids'] > 0) {
            $count = $html['duplicate_ids'];
            $samples = self::formatSamples($html['duplicate_id_samples'] ?? [], $count, quoted: true);
            $notes .= " HTML check on {$subject}: {$count} duplicate HTML " . ($count === 1 ? 'id' : 'ids')
                . $samples . ' — give each element a unique id attribute.';
        }

        if ($html['duplicate_landmarks'] > 0) {
            $count = $html['duplicate_landmarks'];
            $samples = self::formatSamples($html['duplicate_landmark_samples'] ?? [], $count, quoted: false);
            $notes .= " HTML check on {$subject}: {$count} duplicate ARIA " . ($count === 1 ? 'landmark' : 'landmarks')
                . $samples . ' — distinguish repeated landmarks with unique aria-label or aria-labelledby names.';
        }

        return $notes;
    }

    /**
     * Formats a bounded sample suffix like ` (dup-a, dup-b)` or ` (a, b, …)` for diagnostic and closure messages.
     *
     * @param list<string> $samples
     */
    public static function formatSamples(array $samples, int $total, bool $quoted): string
    {
        if ($samples === []) {
            return '';
        }
        $items = $quoted ? array_map(static fn (string $s): string => '`' . $s . '`', $samples) : $samples;
        if ($total > \count($samples)) {
            $items[] = '…';
        }

        return ' (' . implode(', ', $items) . ')';
    }

    /**
     * Builds an accurate description + remediation hint for blocked inline styles or scripts,
     * distinguishing `<style>`/`<script>` elements from inline attributes where CSP nonces do not apply.
     *
     * @param NormalizedHtml $html
     */
    public static function blockedInlineDetail(array $html, bool $isScript): ?string
    {
        $blockedFlag = $isScript ? $html['csp_blocks_inline_scripts'] : $html['csp_blocks_inline_styles'];
        $total = $isScript ? $html['inline_scripts'] : $html['inline_styles'];
        if (!$blockedFlag || $total <= 0) {
            return null;
        }

        $elems = $isScript ? ($html['blocked_inline_script_elements'] ?? 0) : ($html['blocked_inline_style_elements'] ?? 0);
        $attrs = $isScript ? ($html['blocked_inline_script_attrs'] ?? 0) : ($html['blocked_inline_style_attrs'] ?? 0);
        $noun = $isScript ? 'script' : 'style';
        $externalTarget = $isScript
            ? 'an external script'
            : 'an external stylesheet via DesignTokens::urls() / PublicPage';

        if ($attrs > 0 && $elems === 0) {
            $attrLabel = $isScript
                ? ($attrs === 1 ? 'inline event handler attribute' : 'inline event handler attributes')
                : ($attrs === 1 ? 'inline style attribute' : 'inline style attributes');
            $attrKind = $isScript ? 'event handler attributes' : 'style attributes';

            return "{$attrs} {$attrLabel} blocked by Content-Security-Policy (move to {$externalTarget}; CSP nonces do not apply to {$attrKind})";
        }

        if ($elems > 0 && $attrs > 0) {
            $blocked = $elems + $attrs;
            $tag = $isScript ? '<script>' : '<style>';
            $attrWord = $isScript ? 'event handler' : 'style attribute';

            return "{$blocked} inline {$noun}s ({$elems} {$tag}, {$attrs} {$attrWord}) blocked by Content-Security-Policy (move to {$externalTarget})";
        }

        $count = $elems > 0 ? $elems : $total;

        return "{$count} inline " . ($count === 1 ? $noun : $noun . 's')
            . " blocked by Content-Security-Policy (move to {$externalTarget} or add a matching nonce)";
    }

    /**
     * @param NormalizedHtml $html
     */
    private static function inlineNote(string $subject, array $html): string
    {
        $styles = $html['inline_styles'];
        $scripts = $html['inline_scripts'];
        if ($styles === 0 && $scripts === 0) {
            return '';
        }

        $blockedDetails = array_values(array_filter([
            self::blockedInlineDetail($html, isScript: false),
            self::blockedInlineDetail($html, isScript: true),
        ]));
        $notes = '';
        if ($blockedDetails !== []) {
            $notes .= " HTML check on {$subject}: " . implode('; ', $blockedDetails) . '.';
        }

        // When an enforcing CSP header is already present and permits the page's inline styles/scripts
        // (via matching nonces, hashes, or 'unsafe-inline'), do not emit a misleading advisory warning.
        if (($html['csp_present'] ?? false) === true) {
            return $notes;
        }

        $advisoryParts = [];
        if ($styles > 0 && !$html['csp_blocks_inline_styles']) {
            $advisoryParts[] = $styles . ' inline ' . ($styles === 1 ? 'style' : 'styles');
        }
        if ($scripts > 0 && !$html['csp_blocks_inline_scripts']) {
            $advisoryParts[] = $scripts . ' inline ' . ($scripts === 1 ? 'script' : 'scripts');
        }
        if ($advisoryParts !== []) {
            $notes .= " HTML check on {$subject}: " . implode(' and ', $advisoryParts)
                . " (blocked by strict Content-Security-Policy without 'unsafe-inline').";
        }

        return $notes;
    }

    private static function nonNegativeInt(mixed $value): int
    {
        return \is_int($value) && $value >= 0 ? $value : 0;
    }

    /**
     * @param array<mixed> $raw
     *
     * @return array{csp_present?: true, blocked_inline_style_elements?: int, blocked_inline_style_attrs?: int, blocked_inline_script_elements?: int, blocked_inline_script_attrs?: int}
     */
    private static function optionalCspFields(array $raw): array
    {
        $fields = [];
        if (($raw['csp_present'] ?? false) === true) {
            $fields['csp_present'] = true;
        }
        foreach (['blocked_inline_style_elements', 'blocked_inline_style_attrs', 'blocked_inline_script_elements', 'blocked_inline_script_attrs'] as $key) {
            $count = self::nonNegativeInt($raw[$key] ?? null);
            if ($count > 0) {
                $fields[$key] = $count;
            }
        }

        return $fields;
    }

    /**
     * @return list<string>
     */
    private static function normalizeSamples(mixed $raw): array
    {
        if (!\is_array($raw)) {
            return [];
        }
        $samples = [];
        foreach ($raw as $item) {
            if (\is_int($item)) {
                $item = (string) $item;
            }
            if (!\is_string($item)) {
                continue;
            }
            $clean = HtmlLandmarkInspector::sanitizeSample($item);
            if ($clean !== '') {
                $samples[] = $clean;
                if (\count($samples) >= HtmlDocumentMetrics::MAX_SAMPLES) {
                    break;
                }
            }
        }

        return $samples;
    }
}
