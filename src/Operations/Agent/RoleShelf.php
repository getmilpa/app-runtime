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

namespace Milpa\AppRuntime\Operations\Agent;

use Milpa\AppRuntime\Agent\Role\AgentRole;
use Milpa\AppRuntime\Agent\Role\RoleRegistry;

/**
 * The specialist roles this app declares (`.milpa/agents/*.md`).
 *
 * A role NAMES authority that already governs (deny/first/produces); the skills it lists only suggest — the runtime
 * injects them, it does not govern by them.
 */
final readonly class RoleShelf
{
    /** Where an app keeps its roles, below its root. */
    private const FOLDER = '/.milpa/agents';

    /** Hold the way to the app; its roles are read again on every call. */
    public function __construct(private HouseAccess $house)
    {
    }

    /** The roles a delegation picks from — empty when this app has no kernel to root them in. */
    public function registry(): RoleRegistry
    {
        $kernel = $this->house->kernel();

        return $kernel === null ? new RoleRegistry() : self::at($kernel->root());
    }

    /** The roles the app at this root declares: what a delegation picks from, and what a gate judges its pick by. */
    public static function at(string $root): RoleRegistry
    {
        $registry = new RoleRegistry();
        $registry->loadFrom($root . self::FOLDER);

        return $registry;
    }

    /**
     * Every role this app declares, each with the skills it preloads.
     *
     * @return array{ok: bool, roles: list<array<string, mixed>>}
     */
    public function list(): array
    {
        if ($this->house->kernel() === null) {
            return ['ok' => false, 'roles' => []];
        }

        return ['ok' => true, 'roles' => array_map(static fn (AgentRole $r): array => $r->toArray(), $this->registry()->all())];
    }

    /**
     * Compose a role: write `.milpa/agents/<name>.md`. One without a brief is refused — restrictions with no prose are
     * a muzzle wearing a name, not a specialist (the invariant {@see AgentRole} enforces at construction).
     *
     * @param array<string, mixed> $input
     *
     * @return array{ok: bool, name?: string, path?: string, error?: string}
     */
    public function declare(array $input): array
    {
        if (($kernel = $this->house->kernel()) === null) {
            return ['ok' => false, 'error' => 'no kernel: roles are written under the app root'];
        }

        $name = strtolower(trim((string) ($input['name'] ?? '')));
        if ($name === '' || preg_match('/\A[a-z0-9]([a-z0-9-]*[a-z0-9])?\z/', $name) !== 1) {
            return ['ok' => false, 'error' => 'name must be lowercase letters, numbers and single hyphens'];
        }
        $prompt = trim((string) ($input['prompt'] ?? ''));
        if ($prompt === '') {
            return ['ok' => false, 'error' => 'a role needs a brief: restrictions without a prompt are a muzzle, not a specialist'];
        }

        $dir = $kernel->root() . self::FOLDER;
        if (!is_dir($dir) && !@mkdir($dir, 0o777, true) && !is_dir($dir)) {
            return ['ok' => false, 'error' => "could not create {$dir}"];
        }
        $path = "{$dir}/{$name}.md";
        if (@file_put_contents($path, self::frontMatter($name, $input) . $prompt . "\n") === false) {
            return ['ok' => false, 'error' => "could not write {$path}"];
        }

        return ['ok' => true, 'name' => $name, 'path' => ".milpa/agents/{$name}.md"];
    }

    /** @param array<string, mixed> $input */
    private static function frontMatter(string $name, array $input): string
    {
        $produces = trim((string) ($input['produces'] ?? ''));
        $skills = self::names($input['skills'] ?? null);
        $deny = self::names($input['deny'] ?? null);

        return "---\nname: {$name}\n"
            . ($produces === '' ? '' : "produces: {$produces}\n")
            . ($skills === [] ? '' : 'skills: ' . implode(', ', $skills) . "\n")
            . ($deny === [] ? '' : 'deny: ' . implode(', ', $deny) . "\n")
            . "---\n";
    }

    /** @return list<string> the names in a list or a comma-separated string, trimmed, without the empty ones */
    private static function names(mixed $given): array
    {
        $items = \is_array($given) ? $given : (\is_string($given) ? explode(',', $given) : []);

        return array_values(array_filter(array_map(static fn ($x): string => trim((string) $x), $items), static fn (string $x): bool => $x !== ''));
    }
}
