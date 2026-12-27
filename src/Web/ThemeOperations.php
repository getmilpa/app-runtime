<?php

/**
 * This file is part of Milpa App Runtime — the application runtime of the Milpa PHP framework.
 *
 * (c) Rodrigo Vicente - TeamX Agency — https://teamx.agency <hola@teamx.agency>
 *
 * @license Apache-2.0
 *
 * @link    https://github.com/getmilpa/app-runtime
 */

declare(strict_types=1);

namespace Milpa\AppRuntime\Web;

use Milpa\Command\CommandProvider;
use Milpa\Command\Effect\EffectProfile;
use Milpa\Command\Effect\Externality;
use Milpa\Command\Effect\Mutation;
use Milpa\Command\Effect\Reversibility;
use Milpa\Command\Effect\Subject;
use Milpa\Command\Operation;
use Milpa\Live\Theme\SafeThemeMorph;

/**
 * Governed operations for inspecting, morphing, and resetting a house's visual theme
 * (`ui:theme:get`, `ui:theme:set`, `ui:theme:reset`).
 *
 * Every mutation validates strictly against {@see SafeThemeMorph}'s closed six-axis contract,
 * automatically enforces WCAG 2.1 AA/AAA contrast ratios over OKLCH colors, writes the versioned
 * `config/theme.json`, and returns the live contrast report alongside the layered CSS output.
 */
final class ThemeOperations implements CommandProvider
{
    /** Scope required to mutate or reset a house's visual theme configuration. */
    public const SCOPE = 'milpa:ui:theme';

    /** The call that undoes a change of the theme, as it is made: its argument is what tells it from a reset. */
    private const UNDO = ['operation' => 'ui:theme:reset', 'arguments' => ['previous' => true]];

    /** A command that takes nothing says so. Left undeclared, `ui:theme:reset --dry-run --sign` deleted the theme. */
    private const NO_INPUT = ['type' => 'object', 'properties' => [], 'required' => [], 'additionalProperties' => false];

    public function __construct(
        private readonly ThemeStore $store,
    ) {
    }

    /**
     * Returns the governed `ui:theme:get`, `ui:theme:set`, and `ui:theme:reset` operations.
     *
     * @return list<Operation>
     */
    public function operations(): array
    {
        return [
            new Operation(
                name: 'ui:theme:get',
                description: 'Inspect the house visual theme specification, its WCAG 2.1 contrast verification report, layered CSS token output, and TUI palette projection. Read-only.',
                handler: fn (array $input): array => $this->get(),
                inputSchema: self::NO_INPUT,
                effects: EffectProfile::readOnly(),
            ),
            new Operation(
                name: 'ui:theme:set',
                description: 'Morph the house visual theme across six closed parametric axes (mode, density, contrast, palette, geometry, typography, chrome). Unknown keys and raw CSS are refused; WCAG 2.1 contrast ratios are verified and adjusted deterministically before saving config/theme.json. The theme that was there is kept: ui:theme:reset --previous brings it back.',
                handler: fn (array $input): array => $this->set($input),
                inputSchema: [
                    'type' => 'object',
                    'properties' => [
                        'mode' => ['type' => 'string', 'enum' => SafeThemeMorph::MODES, 'description' => 'Color scheme polarity for rendered pages.'],
                        'density' => ['type' => 'string', 'enum' => SafeThemeMorph::DENSITIES, 'description' => 'Spacing scale density across surfaces.'],
                        'contrast' => ['type' => 'string', 'enum' => SafeThemeMorph::CONTRASTS, 'description' => 'Target WCAG contrast floor (standard AA or high AAA).'],
                        'palette' => [
                            'type' => 'object',
                            'description' => 'Perceptual OKLCH palette axes (accentHue in 0..360, accentChroma, neutralTint).',
                            'properties' => [
                                'accentHue' => ['type' => 'number', 'description' => 'Accent hue angle in degrees between 0 and 360.'],
                                'accentChroma' => ['type' => 'string', 'enum' => SafeThemeMorph::ACCENT_CHROMAS],
                                'neutralTint' => ['type' => 'string', 'enum' => SafeThemeMorph::NEUTRAL_TINTS],
                            ],
                        ],
                        'geometry' => [
                            'type' => 'object',
                            'description' => 'Surface radius and border stroke weight presets.',
                            'properties' => [
                                'radius' => ['type' => 'string', 'enum' => SafeThemeMorph::RADII],
                                'borderWeight' => ['type' => 'string', 'enum' => SafeThemeMorph::BORDER_WEIGHTS],
                            ],
                        ],
                        'typography' => [
                            'type' => 'object',
                            'description' => 'Curated font family preset and type scale step.',
                            'properties' => [
                                'fontPreset' => ['type' => 'string', 'enum' => SafeThemeMorph::FONT_PRESETS],
                                'scale' => ['type' => 'string', 'enum' => SafeThemeMorph::TYPE_SCALES],
                            ],
                        ],
                        'chrome' => [
                            'type' => 'object',
                            'description' => 'Shell navigation layout style and motion preference.',
                            'properties' => [
                                'navStyle' => ['type' => 'string', 'enum' => SafeThemeMorph::NAV_STYLES],
                                'reducedMotion' => ['type' => 'boolean'],
                            ],
                        ],
                    ],
                ],
                mutating: true,
                scopes: [self::SCOPE],
                effects: new EffectProfile(
                    Mutation::Persistent,
                    Externality::None,
                    Reversibility::Guaranteed,
                    subject: Subject::Configuration,
                    // A contract names an operation and has no place for its arguments (milpa/command, `EffectProfile`):
                    // alone, this one goes to Milpa's look. The answer of the call says the whole of it, in `undo`.
                    rollbackContract: 'ui:theme:reset',
                ),
            ),
            new Operation(
                name: 'ui:theme:reset',
                description: 'Reset the house visual theme back to Milpa defaults by removing config/theme.json. With --previous, put back the theme that was there before the last change instead; run twice, it alternates.',
                handler: fn (array $input): array => $this->reset($input),
                inputSchema: ['type' => 'object', 'properties' => [
                    'previous' => ['type' => 'boolean', 'description' => 'Put back the theme that was there before the last change, instead of Milpa defaults. Refused when there is none.'],
                ], 'required' => [], 'additionalProperties' => false],
                mutating: true,
                scopes: [self::SCOPE],
                effects: new EffectProfile(
                    Mutation::Persistent,
                    Externality::None,
                    Reversibility::Compensatable,
                    subject: Subject::Configuration,
                    rollbackContract: 'ui:theme:reset --previous puts back the theme that was there',
                ),
            ),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function get(): array
    {
        return $this->unreadable() ?? ['ok' => true] + $this->standing();
    }

    /**
     * The theme this house has now, whole.
     *
     * @return array<string, mixed>
     */
    private function standing(): array
    {
        $theme = $this->store->current();

        return [
            'customized' => $this->store->isCustomized(),
            'theme' => $theme->toArray(),
            'contrastReport' => $theme->contrastReport(),
            'css' => $theme->toCss(),
            'tuiPalette' => $theme->toTuiPalette(),
        ];
    }

    /**
     * @param array<string, mixed> $input
     *
     * @return array<string, mixed>
     */
    private function set(array $input): array
    {
        // A patch goes over what is stored. Over a file nobody can read it went over Milpa's defaults, and that file was lost.
        $unreadable = $this->unreadable();
        if ($unreadable !== null) {
            return $unreadable;
        }
        try {
            $merged = self::mergePatch($this->store->current()->toArray(), $input);
            $theme = SafeThemeMorph::fromArray($merged);
        } catch (\InvalidArgumentException $error) {
            return [
                'ok' => false,
                'error' => 'invalid_theme',
                'reason' => $error->getMessage(),
            ];
        }

        $this->store->save($theme);

        return [
            'ok' => true,
            'customized' => true,
            'path' => ThemeStore::PATH,
            'theme' => $theme->toArray(),
            'contrastReport' => $theme->contrastReport(),
            'css' => $theme->toCss(),
            'tuiPalette' => $theme->toTuiPalette(),
            'undo' => self::UNDO,
        ];
    }

    /**
     * @param array<string, mixed> $input
     *
     * @return array<string, mixed>
     */
    private function reset(array $input): array
    {
        $previous = $input['previous'] ?? false;
        if (!\is_bool($previous)) {
            return ['ok' => false, 'error' => 'invalid_input', 'path' => 'previous', 'reason' => 'previous is true or false'];
        }
        if ($previous) {
            $refused = $this->store->restorePrevious();

            return $refused === null
                ? ['ok' => true, 'restored' => true] + $this->standing() + ['undo' => self::UNDO]
                : ['ok' => false, 'error' => 'no_previous_theme', 'reason' => $refused . '. The theme stays as it is.'];
        }

        $removed = $this->store->reset();
        $defaults = SafeThemeMorph::defaults();

        return [
            'ok' => true,
            'reset' => $removed,
            'customized' => false,
            'theme' => $defaults->toArray(),
            'contrastReport' => $defaults->contrastReport(),
            ...($removed ? ['undo' => self::UNDO] : []),
        ];
    }

    /**
     * What to answer instead when the stored theme cannot be read, or null when it can.
     *
     * @return array<string, mixed>|null
     */
    private function unreadable(): ?array
    {
        $problem = $this->store->problem();

        return $problem === null ? null : [
            'ok' => false,
            'error' => 'stored_theme_unreadable',
            'reason' => ThemeStore::PATH . ' ' . $problem,
            'remedy' => 'mend that file, or go to Milpa defaults with ui:theme:reset, which keeps its bytes in ' . ThemeStore::PREVIOUS_PATH,
        ];
    }

    /**
     * Merges a partial theme patch onto the current spec while preserving unknown keys so
     * {@see SafeThemeMorph::fromArray()} can still refuse any unallowed key loudly.
     *
     * @param array<string, mixed> $base
     * @param array<string, mixed> $patch
     *
     * @return array<string, mixed>
     */
    private static function mergePatch(array $base, array $patch): array
    {
        foreach ($patch as $key => $value) {
            if (\is_array($value) && isset($base[$key]) && \is_array($base[$key]) && !array_is_list($value)) {
                $base[$key] = self::mergePatch($base[$key], $value);
            } else {
                $base[$key] = $value;
            }
        }

        return $base;
    }
}
