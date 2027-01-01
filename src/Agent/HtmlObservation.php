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
 * @internal
 */
final class HtmlObservation
{
    /**
     * Validates structural HTML metrics reported by `house-observe.php` for a served HTML response.
     *
     * @return array{focusable_elements: int, inline_styles: int, inline_scripts: int}|null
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

        return [
            'focusable_elements' => $raw['focusable_elements'],
            'inline_styles' => $raw['inline_styles'],
            'inline_scripts' => $raw['inline_scripts'],
        ];
    }

    /**
     * Concise factual HTML diagnostics when a served HTML page has 0 focusable elements or inline styles/scripts.
     *
     * @param array<string, mixed> $entry
     */
    public static function note(array $entry): string
    {
        $html = $entry['html'] ?? null;
        if (
            !\is_array($html)
            || !\is_int($html['focusable_elements'] ?? null)
            || !\is_int($html['inline_styles'] ?? null)
            || !\is_int($html['inline_scripts'] ?? null)
        ) {
            return '';
        }

        $focusable = $html['focusable_elements'];
        $styles = $html['inline_styles'];
        $scripts = $html['inline_scripts'];
        if ($focusable > 0 && $styles === 0 && $scripts === 0) {
            return '';
        }

        $subject = \is_string($entry['subject'] ?? null) ? $entry['subject'] : (string) ($entry['route'] ?? '');
        $notes = '';
        if ($focusable === 0) {
            $notes .= " HTML check on {$subject}: 0 keyboard-focusable elements (Tab cannot focus any element — add a link, button, or control).";
        }
        if ($styles > 0 || $scripts > 0) {
            $parts = [];
            if ($styles > 0) {
                $parts[] = $styles . ' inline ' . ($styles === 1 ? 'style' : 'styles');
            }
            if ($scripts > 0) {
                $parts[] = $scripts . ' inline ' . ($scripts === 1 ? 'script' : 'scripts');
            }
            $notes .= " HTML check on {$subject}: " . implode(' and ', $parts) . " (blocked by strict Content-Security-Policy without 'unsafe-inline').";
        }

        return $notes;
    }
}
