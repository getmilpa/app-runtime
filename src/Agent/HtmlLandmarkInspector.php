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
 * Unlabelled `<section>` and `<form>` elements have no implicit landmark role per HTML-AAM and are never flagged.
 * `<header>` and `<footer>` inside sectioning or landmark containers (`<article>`, `<aside>`, `<main>`, `<nav>`,
 * `<section>`) are likewise excluded from `banner` / `contentinfo` landmark roles.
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

    /** Sectioning/landmark ancestors within which `<header>` and `<footer>` lose implicit `banner`/`contentinfo` roles. */
    private const HEADER_FOOTER_SCOPERS = [
        'article' => true,
        'aside' => true,
        'main' => true,
        'nav' => true,
        'section' => true,
    ];

    /** Explicit ancestor roles within which `<header>` and `<footer>` lose implicit `banner`/`contentinfo` roles. */
    private const HEADER_FOOTER_ROLE_SCOPERS = [
        'article' => true,
        'complementary' => true,
        'main' => true,
        'navigation' => true,
        'region' => true,
    ];

    /** Maximum display characters kept for an accessible name inside a landmark sample label. */
    private const MAX_LABEL_CHARS = 40;

    /**
     * Inspects `$elements` (already filtered to exclude `<template>` descendants) for duplicate IDs and landmarks.
     *
     * @param list<\DOMElement> $elements
     *
     * @return array{duplicate_ids: int, duplicate_id_samples: list<string>, duplicate_landmarks: int, duplicate_landmark_samples: list<string>}
     */
    public static function inspect(array $elements, int $maxSamples = HtmlDocumentMetrics::MAX_SAMPLES): array
    {
        $idCounts = [];
        /** @var array<string, \DOMElement> $firstById */
        $firstById = [];
        foreach ($elements as $element) {
            if (!$element->hasAttribute('id')) {
                continue;
            }
            $id = $element->getAttribute('id');
            if (trim($id) === '') {
                continue;
            }
            $idCounts[$id] = ($idCounts[$id] ?? 0) + 1;
            $firstById[$id] ??= $element;
        }

        $duplicateIds = array_keys(array_filter($idCounts, static fn (int $count): bool => $count >= 2));
        sort($duplicateIds, \SORT_STRING);

        $landmarks = [];
        foreach ($elements as $element) {
            if (self::isAccessibilityHidden($element)) {
                continue;
            }
            $name = self::accessibleName($element, $firstById);
            $role = self::landmarkRole($element, $name !== '');
            if ($role === null) {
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
            'duplicate_id_samples' => \array_slice($duplicateIds, 0, $maxSamples),
            'duplicate_landmarks' => \count($duplicateLandmarkSamples),
            'duplicate_landmark_samples' => \array_slice($duplicateLandmarkSamples, 0, $maxSamples),
        ];
    }

    private static function landmarkRole(\DOMElement $element, bool $hasAccessibleName): ?string
    {
        if ($element->hasAttribute('role')) {
            $rawRole = trim($element->getAttribute('role'));
            if ($rawRole !== '') {
                $tokens = preg_split('/\s+/', strtolower($rawRole)) ?: [];
                $first = $tokens[0] ?? '';

                return isset(self::LANDMARK_ROLES[$first]) ? $first : null;
            }
        }

        $tag = strtolower($element->tagName);

        return match ($tag) {
            'main' => 'main',
            'nav' => 'navigation',
            'aside' => 'complementary',
            'search' => 'search',
            'header' => self::isScopedHeaderOrFooter($element) ? null : 'banner',
            'footer' => self::isScopedHeaderOrFooter($element) ? null : 'contentinfo',
            'section' => $hasAccessibleName ? 'region' : null,
            'form' => $hasAccessibleName ? 'form' : null,
            default => null,
        };
    }

    private static function isScopedHeaderOrFooter(\DOMElement $element): bool
    {
        $node = $element->parentNode;
        while ($node instanceof \DOMElement) {
            $tag = strtolower($node->tagName);
            if (isset(self::HEADER_FOOTER_SCOPERS[$tag])) {
                return true;
            }
            if ($node->hasAttribute('role')) {
                $role = strtolower(trim(explode(' ', trim($node->getAttribute('role')), 2)[0]));
                if (isset(self::HEADER_FOOTER_ROLE_SCOPERS[$role])) {
                    return true;
                }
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
                if ($id === '' || !isset($firstById[$id])) {
                    continue;
                }
                $referenced = $firstById[$id];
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
            return self::collapseWhitespace($element->getAttribute('aria-label'));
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

    private static function formatSample(string $role, string $name): string
    {
        if ($name === '') {
            return $role . ':(unlabelled)';
        }
        $length = \function_exists('mb_strlen') ? mb_strlen($name, 'UTF-8') : \strlen($name);
        if ($length > self::MAX_LABEL_CHARS) {
            $name = (\function_exists('mb_substr') ? mb_substr($name, 0, self::MAX_LABEL_CHARS - 1, 'UTF-8') : substr($name, 0, self::MAX_LABEL_CHARS - 1)) . '…';
        }

        return $role . ':"' . $name . '"';
    }
}
