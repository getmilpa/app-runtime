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
 * Inspects a parsed HTML DOM for duplicate `id` attributes and duplicate ARIA landmarks (`landmark-unique`).
 *
 * Follows HTML-AAM and WAI-ARIA 1.2:
 * - Unlabelled `<section>`, `<form>`, and explicit `role="region"` / `role="form"` are NOT landmarks.
 * - `<header>` and `<footer>` inside sectioning/landmark containers lose implicit `banner` / `contentinfo` roles.
 * - Unlabelled `<aside>` inside `<article>`, `<aside>`, `<nav>`, or `<section>` is generic, not `complementary`.
 * - Closed `<dialog>` (no `open` attribute), `[hidden]`, `[inert]`, `[aria-hidden="true"]`, and `<noscript>` are skipped.
 *
 * @internal
 */
final class HtmlLandmarkInspector
{
    /** WAI-ARIA 1.2 landmark roles checked for uniqueness. */
    private const LANDMARK_ROLES = [
        'banner' => true,
        'complementary' => true,
        'contentinfo' => true,
        'form' => true,
        'main' => true,
        'navigation' => true,
        'region' => true,
        'search' => true,
    ];

    /** Standard non-landmark WAI-ARIA 1.2 concrete roles (plus `none`/`presentation`) that override implicit roles. */
    private const NON_LANDMARK_ROLES = [
        'alert' => true, 'alertdialog' => true, 'application' => true, 'article' => true, 'blockquote' => true,
        'button' => true, 'caption' => true, 'cell' => true, 'checkbox' => true, 'code' => true, 'columnheader' => true,
        'combobox' => true, 'definition' => true, 'deletion' => true, 'dialog' => true, 'directory' => true,
        'document' => true, 'emphasis' => true, 'feed' => true, 'figure' => true, 'generic' => true, 'grid' => true,
        'gridcell' => true, 'group' => true, 'heading' => true, 'img' => true, 'insertion' => true, 'link' => true,
        'list' => true, 'listbox' => true, 'listitem' => true, 'log' => true, 'marquee' => true, 'math' => true,
        'menu' => true, 'menubar' => true, 'menuitem' => true, 'menuitemcheckbox' => true, 'menuitemradio' => true,
        'meter' => true, 'none' => true, 'note' => true, 'option' => true, 'paragraph' => true, 'presentation' => true,
        'progressbar' => true, 'radio' => true, 'radiogroup' => true, 'row' => true, 'rowgroup' => true,
        'rowheader' => true, 'scrollbar' => true, 'searchbox' => true, 'separator' => true, 'slider' => true,
        'spinbutton' => true, 'status' => true, 'strong' => true, 'subscript' => true, 'superscript' => true,
        'switch' => true, 'tab' => true, 'table' => true, 'tablist' => true, 'tabpanel' => true, 'term' => true,
        'textbox' => true, 'time' => true, 'timer' => true, 'toolbar' => true, 'tooltip' => true, 'tree' => true,
        'treegrid' => true, 'treeitem' => true,
    ];

    /** Sectioning/landmark ancestors within which `<header>` and `<footer>` lose implicit `banner`/`contentinfo` roles. */
    private const HEADER_FOOTER_SCOPERS = [
        'article' => true, 'aside' => true, 'main' => true, 'nav' => true, 'section' => true,
    ];

    /** Explicit ancestor roles within which `<header>` and `<footer>` lose implicit `banner`/`contentinfo` roles. */
    private const HEADER_FOOTER_ROLE_SCOPERS = [
        'article' => true, 'complementary' => true, 'main' => true, 'navigation' => true, 'region' => true,
    ];

    /** Sectioning ancestors within which an unlabelled `<aside>` loses its implicit `complementary` role. */
    private const ASIDE_SCOPERS = [
        'article' => true, 'aside' => true, 'nav' => true, 'section' => true,
    ];

    /** Explicit ancestor roles within which an unlabelled `<aside>` loses its implicit `complementary` role. */
    private const ASIDE_ROLE_SCOPERS = [
        'article' => true, 'complementary' => true, 'navigation' => true, 'region' => true,
    ];

    /** Maximum display characters kept for an ID or accessible name inside a sample label. */
    public const MAX_LABEL_CHARS = 40;

    /**
     * Inspects `$elements` (already filtered to exclude `<template>` descendants) for duplicate IDs and landmarks.
     *
     * @param list<\DOMElement> $elements
     *
     * @return array{duplicate_ids: int, duplicate_id_samples: list<string>, duplicate_landmarks: int, duplicate_landmark_samples: list<string>}
     */
    public static function inspect(array $elements, int $maxSamples = HtmlDocumentMetrics::MAX_SAMPLES): array
    {
        $active = [];
        $idCounts = [];
        /** @var array<string, \DOMElement> $firstById */
        $firstById = [];
        foreach ($elements as $element) {
            if (self::isInsideNoscript($element)) {
                continue;
            }
            $active[] = $element;
            if (!$element->hasAttribute('id')) {
                continue;
            }
            $id = $element->getAttribute('id');
            if (trim($id) === '') {
                continue;
            }
            // Prefix with NUL so numeric IDs like "42" are never coerced to int array keys by PHP.
            $key = "\0" . $id;
            $idCounts[$key] = ($idCounts[$key] ?? 0) + 1;
            $firstById[$key] ??= $element;
        }

        $duplicateIds = [];
        foreach ($idCounts as $key => $count) {
            if ($count >= 2) {
                $duplicateIds[] = substr($key, 1);
            }
        }
        sort($duplicateIds, \SORT_STRING);
        $duplicateIdSamples = array_map(
            static fn (string $id): string => self::truncateLabel(self::collapseWhitespace($id)),
            \array_slice($duplicateIds, 0, $maxSamples),
        );

        $landmarks = [];
        foreach ($active as $element) {
            // Check landmark candidacy BEFORE computing accessible names so ordinary elements pay zero AccName cost.
            $candidate = self::candidateLandmark($element);
            if ($candidate === null || self::isAccessibilityHidden($element)) {
                continue;
            }
            [$role, $requiresName] = $candidate;
            $name = self::accessibleName($element, $firstById);
            if ($requiresName && $name === '') {
                continue;
            }
            $normalizedName = self::lowercase($name);
            $key = $role . "\0" . $normalizedName;
            if (!isset($landmarks[$key])) {
                $landmarks[$key] = ['count' => 1, 'sample' => self::formatSample($role, $name)];
            } else {
                ++$landmarks[$key]['count'];
            }
        }

        $duplicateLandmarkSamples = [];
        foreach ($landmarks as $entry) {
            if ($entry['count'] >= 2) {
                $duplicateLandmarkSamples[] = $entry['sample'];
            }
        }
        sort($duplicateLandmarkSamples, \SORT_STRING);

        return [
            'duplicate_ids' => \count($duplicateIds),
            'duplicate_id_samples' => $duplicateIdSamples,
            'duplicate_landmarks' => \count($duplicateLandmarkSamples),
            'duplicate_landmark_samples' => \array_slice($duplicateLandmarkSamples, 0, $maxSamples),
        ];
    }

    /**
     * Normalizes whitespace and caps a sample string to {@see self::MAX_LABEL_CHARS} characters.
     */
    public static function sanitizeSample(string $raw): string
    {
        return self::truncateLabel(self::collapseWhitespace($raw));
    }

    /**
     * Returns `[landmarkRole, requiresAccessibleName]`, or `null` when the element cannot be a landmark.
     *
     * @return array{0: string, 1: bool}|null
     */
    private static function candidateLandmark(\DOMElement $element): ?array
    {
        $explicit = self::firstRecognizedRole($element);
        if ($explicit !== null) {
            if (!isset(self::LANDMARK_ROLES[$explicit])) {
                return null;
            }

            return [$explicit, $explicit === 'region' || $explicit === 'form'];
        }

        return match (strtolower($element->tagName)) {
            'main' => ['main', false],
            'nav' => ['navigation', false],
            'search' => ['search', false],
            'aside' => ['complementary', self::isScopedBy($element, self::ASIDE_SCOPERS, self::ASIDE_ROLE_SCOPERS)],
            'header' => self::isScopedBy($element, self::HEADER_FOOTER_SCOPERS, self::HEADER_FOOTER_ROLE_SCOPERS) ? null : ['banner', false],
            'footer' => self::isScopedBy($element, self::HEADER_FOOTER_SCOPERS, self::HEADER_FOOTER_ROLE_SCOPERS) ? null : ['contentinfo', false],
            'section' => ['region', true],
            'form' => ['form', true],
            default => null,
        };
    }

    /**
     * Returns the first recognized WAI-ARIA role token on `$element`, or `null` when absent or all tokens are unknown.
     */
    private static function firstRecognizedRole(\DOMElement $element): ?string
    {
        if (!$element->hasAttribute('role')) {
            return null;
        }
        $raw = trim($element->getAttribute('role'));
        if ($raw === '') {
            return null;
        }
        foreach (preg_split('/\s+/', strtolower($raw)) ?: [] as $token) {
            if (isset(self::LANDMARK_ROLES[$token]) || isset(self::NON_LANDMARK_ROLES[$token])) {
                return $token;
            }
        }

        return null;
    }

    /**
     * @param array<string, true> $tagScopers
     * @param array<string, true> $roleScopers
     */
    private static function isScopedBy(\DOMElement $element, array $tagScopers, array $roleScopers): bool
    {
        $node = $element->parentNode;
        while ($node instanceof \DOMElement) {
            $tag = strtolower($node->tagName);
            if (isset($tagScopers[$tag])) {
                return true;
            }
            $role = self::firstRecognizedRole($node);
            if ($role !== null && isset($roleScopers[$role])) {
                return true;
            }
            $node = $node->parentNode;
        }

        return false;
    }

    private static function isInsideNoscript(\DOMElement $element): bool
    {
        $node = $element;
        while ($node instanceof \DOMElement) {
            if (strtolower($node->tagName) === 'noscript') {
                return true;
            }
            $node = $node->parentNode;
        }

        return false;
    }

    private static function isAccessibilityHidden(\DOMElement $element): bool
    {
        $node = $element;
        while ($node instanceof \DOMElement) {
            if ($node->hasAttribute('hidden') || $node->hasAttribute('inert')) {
                return true;
            }
            if (strtolower($node->tagName) === 'dialog' && !$node->hasAttribute('open')) {
                return true;
            }
            if ($node->hasAttribute('aria-hidden') && strtolower(trim($node->getAttribute('aria-hidden'))) === 'true') {
                return true;
            }
            $node = $node->parentNode;
        }

        return false;
    }

    /**
     * @param array<string, \DOMElement> $firstById
     */
    private static function accessibleName(\DOMElement $element, array $firstById): string
    {
        if ($element->hasAttribute('aria-labelledby')) {
            $ids = preg_split('/\s+/', trim($element->getAttribute('aria-labelledby'))) ?: [];
            $pieces = [];
            foreach ($ids as $id) {
                $key = "\0" . $id;
                if ($id === '' || !isset($firstById[$key])) {
                    continue;
                }
                $referenced = $firstById[$key];
                $label = $referenced->hasAttribute('aria-label') ? self::collapseWhitespace($referenced->getAttribute('aria-label')) : '';
                $text = $label !== '' ? $label : self::collapseWhitespace($referenced->textContent);
                if ($text !== '') {
                    $pieces[] = $text;
                }
            }
            $resolved = self::collapseWhitespace(implode(' ', $pieces));
            if ($resolved !== '') {
                return $resolved;
            }
        }

        if ($element->hasAttribute('aria-label')) {
            $label = self::collapseWhitespace($element->getAttribute('aria-label'));
            if ($label !== '') {
                return $label;
            }
        }

        if ($element->hasAttribute('title')) {
            return self::collapseWhitespace($element->getAttribute('title'));
        }

        return '';
    }

    private static function collapseWhitespace(string $text): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $text));
    }

    private static function lowercase(string $text): string
    {
        return \function_exists('mb_strtolower') ? mb_strtolower($text, 'UTF-8') : strtolower($text);
    }

    private static function truncateLabel(string $label): string
    {
        $length = \function_exists('mb_strlen') ? mb_strlen($label, 'UTF-8') : \strlen($label);
        if ($length > self::MAX_LABEL_CHARS) {
            return (\function_exists('mb_substr') ? mb_substr($label, 0, self::MAX_LABEL_CHARS - 1, 'UTF-8') : substr($label, 0, self::MAX_LABEL_CHARS - 1)) . '…';
        }

        return $label;
    }

    private static function formatSample(string $role, string $name): string
    {
        return $name === '' ? $role . ':(unlabelled)' : $role . ':"' . self::truncateLabel($name) . '"';
    }
}
