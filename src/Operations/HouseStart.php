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

namespace Milpa\AppRuntime\Operations;

use Milpa\AppRuntime\Support\Capabilities;

/**
 * The first screen and the steps the current application can actually offer.
 *
 * @internal
 *
 * @phpstan-type Catalogue array{installed: list<array<string, mixed>>, available: list<array<string, mixed>>, grow?: string}
 * @phpstan-type Step array{step: string, command: string, why: string}
 */
final class HouseStart
{
    public const array OUTPUT = [
        'type' => 'object',
        'properties' => [
            'ok' => ['type' => 'boolean'],
            'app' => ['type' => 'object', 'description' => 'name, root and the foundation verdict'],
            'capabilities' => ['type' => 'object', 'description' => 'installed ids, and every available one with the command that switches it on'],
            'routes' => ['type' => 'object', 'description' => 'count and paths, as routes:list folds them'],
            'next' => ['type' => 'array', 'items' => ['type' => 'object'], 'description' => 'the next real steps, in order: each {step, command, why} — every command is one this app offers today'],
            'error' => ['type' => 'string'],
        ],
        'required' => ['ok'],
    ];

    /**
     * Keep both names a reader needs to follow a package from invitation to installation
     * (decision 0307). Scalar cells keep both tables compact in PlainTextCliRenderer.
     * The full catalogue still owns the lists of contracts and commands (decision 0305).
     *
     * @param Catalogue $state
     *
     * @return array{installed: list<array{capability: string, package: string}>, available: list<array{package: string, title: string, command: string}>}
     */
    public static function capabilities(array $state): array
    {
        return [
            'installed' => array_map(static fn (array $c): array => [
                'capability' => (string) $c['id'],
                'package' => (string) $c['package'],
            ], $state['installed']),
            'available' => array_map(static fn (array $c): array => [
                'package' => (string) $c['package'],
                'title' => (string) $c['title'],
                'command' => (string) $c['command'],
            ], $state['available']),
        ];
    }

    /**
     * Order the steps from discovery through serving and omit unavailable commands.
     *
     * @param Catalogue             $state
     * @param array<string, string> $offered Operation names indexed by name
     *
     * @return list<Step>
     */
    public static function next(array $state, array $offered, string $root, bool $unfounded): array
    {
        $enable = isset($offered['capabilities:enable']) ? array_column($state['available'], 'command', 'package') : [];
        $next = [];
        // Discover the catalogue first, then lead with the panel (decision 0241).
        if (isset($state['grow'], $offered['capabilities:refresh'])) {
            $next[] = [
                'step' => 'see what exists',
                'command' => $state['grow'],
                'why' => 'this catalogue is the offline floor — the packages this runtime knows by name, without reaching the network. Deriving the registry index is what puts everything else the family publishes on the list below',
            ];
        }
        if (isset($enable['milpa/admin'])) {
            $next[] = [
                'step' => 'open the panel',
                'command' => $enable['milpa/admin'],
                'why' => 'the admin panel: where a human equips the house, sees its routes and plugins, and gives the agent a place to work — served in the browser, no build step. `--sign` authorizes this exact call with your key; swap it for `--dry-run` to see what it would do without doing it',
            ];
        }
        if (isset($enable['milpa/devtools'])) {
            $next[] = [
                'step' => 'switch on the generators',
                'command' => $enable['milpa/devtools'],
                'why' => 'make, validate and doctor: scaffold plugins, entities, controllers and tools, and let the house check them',
            ];
        }
        if (($step = self::foundationStep($root, $unfounded, $offered, $enable)) !== null) {
            $next[] = $step;
        }
        if (isset($enable['milpa/auth'])) {
            $next[] = [
                'step' => 'put a door on it',
                'command' => $enable['milpa/auth'],
                'why' => 'identity: a passkey session becomes the principal of every operation over HTTP',
            ];
        }
        if (isset($offered['serve'])) {
            $next[] = [
                'step' => 'see it',
                'command' => Capabilities::cli() . 'serve',
                'why' => 'the development server, and the URL to open',
            ];
        }

        return $next;
    }

    /**
     * Recipes need the session store to record pauses (evidence 0562). Only an
     * unfounded house can take the founding step itself (decision 0305).
     *
     * @param array<string, string> $offered
     * @param array<string, string> $enable
     *
     * @return Step|null
     */
    private static function foundationStep(string $root, bool $unfounded, array $offered, array $enable): ?array
    {
        $recipe = isset($offered['recipe:apply']) ? (glob($root . '/recipes/*.json')[0] ?? null) : null;

        return match (true) {
            $recipe !== null && isset($enable['milpa/agent']) => [
                'step' => 'switch on the governed runtime',
                'command' => $enable['milpa/agent'],
                'why' => 'sessions that pause and are recorded: recipe:apply and sequence:run run through them',
            ],
            !$unfounded => null,
            $recipe !== null => [
                'step' => 'become a domain',
                'command' => Capabilities::cli() . 'recipe:apply --recipe=' . basename($recipe, '.json'),
                'why' => 'a recipe originates governed work: the foundation, the capabilities it needs and the scaffolds, each through the gate — it pauses for your consent; answer with agent:answer and call it again',
            ],
            isset($offered['foundation:found']) => [
                'step' => 'found the house',
                'command' => Capabilities::cli() . 'foundation:found',
                'why' => 'until a domain and an objective are declared, the agent can only read',
            ],
            default => null,
        };
    }
}
