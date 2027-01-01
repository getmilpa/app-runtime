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

        $duplicateIds = \is_int($raw['duplicate_ids'] ?? null) && $raw['duplicate_ids'] >= 0 ? $raw['duplicate_ids'] : 0;
        $duplicateLandmarks = \is_int($raw['duplicate_landmarks'] ?? null) && $raw['duplicate_landmarks'] >= 0 ? $raw['duplicate_landmarks'] : 0;
        $idSamples = self::normalizeSamples($raw['duplicate_id_samples'] ?? null);
        $landmarkSamples = self::normalizeSamples($raw['duplicate_landmark_samples'] ?? null);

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
     * @param NormalizedHtml $html
     */
    private static function inlineNote(string $subject, array $html): string
    {
        $styles = $html['inline_styles'];
        $scripts = $html['inline_scripts'];
        if ($styles === 0 && $scripts === 0) {
            return '';
        }

        $blockedParts = [];
        $advisoryParts = [];
        if ($styles > 0) {
            $label = $styles . ' inline ' . ($styles === 1 ? 'style' : 'styles');
            if ($html['csp_blocks_inline_styles']) {
                $blockedParts[] = $label;
            } else {
                $advisoryParts[] = $label;
            }
        }
        if ($scripts > 0) {
            $label = $scripts . ' inline ' . ($scripts === 1 ? 'script' : 'scripts');
            if ($html['csp_blocks_inline_scripts']) {
                $blockedParts[] = $label;
            } else {
                $advisoryParts[] = $label;
            }
        }

        $notes = '';
        if ($blockedParts !== []) {
            $notes .= " HTML check on {$subject}: " . implode(' and ', $blockedParts)
                . " blocked by this response's Content-Security-Policy — move inline styles/scripts to external files or add a matching nonce.";
        }
        if ($advisoryParts !== []) {
            $notes .= " HTML check on {$subject}: " . implode(' and ', $advisoryParts)
                . " (blocked by strict Content-Security-Policy without 'unsafe-inline').";
        }

        return $notes;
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
            if (\is_string($item) && $item !== '') {
                $samples[] = $item;
                if (\count($samples) >= HtmlDocumentMetrics::MAX_SAMPLES) {
                    break;
                }
            }
        }

        return $samples;
    }
}
