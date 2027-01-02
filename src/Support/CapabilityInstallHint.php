<?php

/**
 * This file is part of the Milpa framework.
 *
 * (c) Rodrigo Vicente - TeamX Agency — https://teamx.agency <hola@teamx.agency>
 *
 * @license Apache-2.0
 *
 * @link    https://github.com/getmilpa/app-runtime
 */

declare(strict_types=1);

namespace Milpa\AppRuntime\Support;

use Milpa\AppRuntime\Agent\Skill\SkillRegistry;

/**
 * Formats the next-step hint returned after {@see CapabilityInstaller} wires a capability.
 *
 * @internal
 */
final class CapabilityInstallHint
{
    /** Validated skill name pattern matching frontmatter `name:` or directory basename. */
    private const string SKILL_NAME_PATTERN = '/\A[a-z0-9][a-z0-9_-]{0,63}\z/i';

    /** Validated namespaced PHP class-string pattern for unlocked library entrypoints. */
    private const string CLASS_NAME_PATTERN = '/\A\\\\?[A-Z][A-Za-z0-9_]*(?:\\\\[A-Z][A-Za-z0-9_]*)+\z/D';

    /**
     * Builds the operator-facing hint for a newly installed or newly wired capability.
     *
     * @param list<array<string, mixed>> $wired
     * @param list<array<string, mixed>> $arrived
     * @param list<string>               $operations
     * @param list<string>               $plugins
     * @param array<string, mixed>       $manifest
     * @param array<string, mixed>       $delivery
     */
    public static function for(
        bool $fresh,
        bool $door,
        array $wired,
        bool $originsOnly,
        array $operations,
        array $plugins,
        array $arrived,
        string $package,
        array $manifest,
        array $delivery,
        ?string $vendorDir,
    ): string {
        $door = $door || CapabilityRelyingParty::wiresTheDoor($wired);
        $cli = Capabilities::cli();

        if ($fresh && $door) {
            return 'the passkey door is declared: run `' . $cli . 'serve` and open the first_passkey invitation this act printed (a signed enable on a house that recognizes nobody mints it; `' . $cli . 'identity:invite --sign` mints another)';
        }

        $new = [$operations, $plugins, ...array_column([...$arrived, ...$wired], 'registered'), ...array_column([...$arrived, ...$wired], 'plugins_declared')];
        $hasNewDeclarations = array_filter($new) !== [];
        $unlocked = \is_array($delivery['unlocked'] ?? null) ? $delivery['unlocked'] : [];
        $commands = $fresh && !$hasNewDeclarations ? Capabilities::commandsAmong($unlocked) : [];
        if ($commands !== []) {
            return 'run `' . implode('` or `', $commands) . '` to use it';
        }
        if ($fresh && !$hasNewDeclarations) {
            $library = self::libraryHint($package, $manifest, $unlocked, $vendorDir);
            if ($library !== null) {
                return $library;
            }
        }

        return match (true) {
            $fresh => 'run `' . $cli . 'list` to see the new operations',
            $originsOnly => 'passkey.origins is declared now beside the rpId this house already had, with the origins its door was held to: nothing changes for anyone enrolled. List where else the house is served from there, if anywhere',
            $door => 'it was installed but not declared — the passkey door is declared now: run `' . $cli . 'serve` and open the first_passkey invitation a signed enable prints (`' . $cli . 'identity:invite --sign` mints another)',
            default => 'it was installed but not declared — declared now; run `' . $cli . 'list` to see its operations',
        };
    }

    /**
     * Truthful hint for a Composer library capability that declares neither operations nor plugins.
     *
     * @param array<string, mixed> $manifest
     * @param array<mixed>         $unlocked
     */
    private static function libraryHint(string $package, array $manifest, array $unlocked, ?string $vendorDir): ?string
    {
        $skill = self::detectSkillName($package, $vendorDir);
        $classes = self::unlockedClasses($unlocked);
        $hasBriefing = \is_string($manifest['briefing'] ?? null) && trim($manifest['briefing']) !== '';

        if ($skill === null && $classes === [] && !$hasBriefing) {
            return null;
        }

        $classSummary = self::formatClasses($classes);
        if ($skill !== null) {
            return $classSummary !== ''
                ? "Composer library installed (no new CLI operations declared). Call `skill:load` with `name: \"{$skill}\"` for usage guidance, or import {$classSummary} (see its capability briefing)."
                : "Composer library installed (no new CLI operations declared). Call `skill:load` with `name: \"{$skill}\"` for usage guidance and see its capability briefing.";
        }

        return $classSummary !== ''
            ? "Composer library installed (no new CLI operations declared). Import {$classSummary} and see its capability briefing for usage guidance."
            : 'Composer library installed (no new CLI operations declared). It is autoloaded now — see its capability briefing for usage guidance.';
    }

    private static function detectSkillName(string $package, ?string $vendorDir): ?string
    {
        if (
            $vendorDir === null
            || $vendorDir === ''
            || !CapabilityIndex::packageName($package)
            || !str_starts_with($package, 'milpa/')
        ) {
            return null;
        }

        $pkgDir = rtrim($vendorDir, '/\\') . '/' . $package;
        $files = array_merge(
            glob($pkgDir . '/skills/*/SKILL.md') ?: [],
            glob($pkgDir . '/resources/skills/*/SKILL.md') ?: [],
        );
        sort($files, \SORT_STRING);

        foreach ($files as $file) {
            $name = self::readSkillName($file, $package);
            if ($name !== null) {
                return $name;
            }
        }

        return null;
    }

    /**
     * Parses a candidate `SKILL.md` with {@see SkillRegistry::parse()} so `skill:load` is recommended
     * only when `SkillShelf::load()` will actually resolve and admit the skill for the model.
     */
    private static function readSkillName(string $file, string $package): ?string
    {
        $content = @file_get_contents($file);
        if (!\is_string($content)) {
            return null;
        }

        $dir = \dirname($file);
        $skill = SkillRegistry::parse($content, basename($dir), $dir, $package);
        if ($skill === null || !$skill->modelInvocable || $skill->body === '') {
            return null;
        }

        return preg_match(self::SKILL_NAME_PATTERN, $skill->name) === 1 ? $skill->name : null;
    }

    /**
     * @param array<mixed> $unlocked
     *
     * @return list<string>
     */
    private static function unlockedClasses(array $unlocked): array
    {
        $classes = [];
        foreach ($unlocked as $entry) {
            if (\is_string($entry) && preg_match(self::CLASS_NAME_PATTERN, $entry) === 1) {
                $classes[] = ltrim($entry, '\\');
            }
        }

        return array_values(array_unique($classes));
    }

    /**
     * @param list<string> $classes
     */
    private static function formatClasses(array $classes): string
    {
        if ($classes === []) {
            return '';
        }
        $shown = array_map(static fn (string $class): string => '`' . $class . '`', \array_slice($classes, 0, 3));
        $extra = \count($classes) - \count($shown);

        return implode(', ', $shown) . ($extra > 0 ? " (+{$extra} more)" : '');
    }
}
