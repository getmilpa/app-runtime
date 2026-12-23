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
 * Scaffolds still standing in one history, folded in landing order (0554, 0556, 0595).
 *
 * A rehearsal changes nothing until it lands. The last writer of a file can replace a scaffold,
 * but even then an observed copy of its original bytes remains a scaffold on any route.
 *
 * @internal
 *
 * @phpstan-type Writer array{tool: ?string, arguments: array<mixed>, changed: ?list<string>}
 * @phpstan-type Scaffold array{file: ?string, plugin: ?string, standing: bool, body: ?string}
 */
final class ObservedScaffolds
{
    private const ROUTED = ['controller', 'crud', 'resource'];

    /** @var array<string, list<Writer>> Rehearsed writers, by workspace. */
    private array $trials = [];

    /** @var array<string, true> Plugins whose code, tests or registration actually landed. */
    private array $plugins = [];

    /** Whether this session has landed a change to the named plugin. */
    public function touched(string $plugin): bool
    {
        return isset($this->plugins[$plugin]);
    }

    /** @var array<string, Scaffold> Controller scaffolds by route. */
    private array $routes = [];

    /** @var array<string, true> SHA-256 of each body learned while its scaffold was standing. */
    private array $bodies = [];

    /** @var array<string, bool> Files where make landed an operation, in first landing order. */
    private array $unfilled = [];

    /**
     * Remember a trial writer until a promotion names its workspace.
     *
     * @param array<string, mixed> $payload
     * @param array<mixed>         $result
     */
    public function rehearse(array $payload, array $result): void
    {
        if (\is_string($result['workspace'] ?? null)) {
            $this->trials[$result['workspace']][] = self::writer($payload, $result);
        }
    }

    /**
     * Fold all writers of a landing together. Only a landing made entirely by routed generators
     * identifies a newly observed route as a generated scaffold. A generator need not name a plugin.
     *
     * @param array<string, mixed> $payload
     * @param array<mixed>         $result
     * @param array<mixed>         $evidence
     *
     * @return array{plugin: ?string}|null
     */
    public function land(array $payload, array $result, array $evidence): ?array
    {
        $writers = $this->writersOf($payload, $result, $evidence);
        $this->recordPlugins($writers, $result, $evidence);
        $generated = $writers !== [];
        $plugin = null;
        foreach ($writers as $writer) {
            $args = $writer['arguments'];
            $owner = \is_string($args['plugin'] ?? null) ? $args['plugin'] : null;
            if ($writer['tool'] === 'make') {
                $this->make($args, $owner, $writer['changed']);
                $generated = $generated && \in_array($args['what'] ?? null, self::ROUTED, true);
                $plugin = $owner ?? $plugin;
            } else {
                $this->replace($owner, $writer['changed']);
                $generated = false;
            }
        }

        return $generated ? ['plugin' => $plugin] : null;
    }

    /**
     * The promoted paths are authoritative even when only some writers appear in the stream.
     * A registry edit widens observation to all plugins, yet only the registered name was changed.
     *
     * @param list<Writer> $writers
     * @param array<mixed> $result
     * @param array<mixed> $evidence
     */
    private function recordPlugins(array $writers, array $result, array $evidence): void
    {
        $promotion = ($evidence['predicate'] ?? null) === 'promoted';
        $landed = $result['promoted'] ?? ($promotion ? ($evidence['paths'] ?? null) : null);
        $paths = \is_array($landed)
            ? array_filter($landed, 'is_string')
            : array_merge(...array_values(array_filter(array_column($writers, 'changed'))));
        $dirs = array_diff($paths, HouseRouteObserver::REGISTRY_PATHS);
        $this->plugins += array_fill_keys(HouseRouteObserver::touchedPlugins(array_values($dirs)), true);
        foreach ($writers as $writer) {
            $candidate = self::writerPlugin($writer, $paths, $promotion || \is_array($landed));
            $name = \is_string($candidate) ? basename(str_replace('\\', '/', trim($candidate, '\\'))) : '';
            if (preg_match('/\A[A-Za-z_][A-Za-z0-9_]*\z/', $name) === 1) {
                $this->plugins[$name] = true;
            }
        }
    }

    /**
     * A registration names the class under `name`. Trust a direct call without a path
     * receipt, but never claim a registration omitted from a promotion.
     *
     * @param Writer        $writer
     * @param array<string> $paths
     */
    private static function writerPlugin(array $writer, array $paths, bool $promoted): mixed
    {
        $args = $writer['arguments'];
        $direct = !$promoted && $writer['changed'] === null;
        if (\in_array($writer['tool'], ['plugins_register', 'plugins:register', 'plugins.register'], true)
            && ($direct || array_intersect(HouseRouteObserver::REGISTRY_PATHS, $paths, $writer['changed'] ?? $paths) !== [])) {
            return $args['name'] ?? $args['plugin'] ?? null;
        }

        return $direct ? ($args['plugin'] ?? null) : null;
    }

    /**
     * Identify the files the generator wrote for this class. A second make never counts as
     * implementing the first. Operation files are tracked separately from routed controllers.
     *
     * @param array<mixed>      $args
     * @param list<string>|null $changed
     */
    private function make(array $args, ?string $plugin, ?array $changed): void
    {
        $name = $args['name'] ?? null;
        $files = \is_string($name) && $name !== ''
            ? array_values(array_filter($changed ?? [], static fn (string $path): bool => str_ends_with($path, "/{$name}.php")))
            : [];
        $route = self::scaffoldedRoute($args);
        if ($route !== null) {
            $this->routes[$route] = ['file' => $files[0] ?? null, 'plugin' => $plugin, 'standing' => true, 'body' => null];
        } elseif (($args['what'] ?? null) === 'operation') {
            $this->unfilled = array_replace($this->unfilled, array_fill_keys($files, true));
        }
    }

    /**
     * A writer replaces the scaffold of its file. When either writer lacks paths the plugin
     * is the narrowest available boundary for a controller.
     *
     * @param list<string>|null $changed
     */
    private function replace(?string $plugin, ?array $changed): void
    {
        foreach ($this->routes as $key => $route) {
            if ($route['file'] !== null && $changed !== null
                ? \in_array($route['file'], $changed, true)
                : $plugin !== null && $plugin === $route['plugin']) {
                $this->routes[$key]['standing'] = false;
            }
        }
        foreach ($changed ?? [] as $file) {
            if (isset($this->unfilled[$file])) {
                $this->unfilled[$file] = false;
            }
        }
    }

    /**
     * A served route can be answering with its own scaffold or a body first seen on another route.
     * Retain the distinction so a refusal can say which happened.
     *
     * @param array{plugin: ?string}|null $generated
     */
    public function body(string $subject, ?string $sha, ?array $generated): ?string
    {
        $key = trim($subject, '/');
        if ($generated !== null) {
            $this->routes[$key] ??= ['file' => null, 'plugin' => $generated['plugin'], 'standing' => true, 'body' => null];
        }
        if (isset($this->routes[$key]) && $this->ownBody($key, $sha)) {
            return 'its';
        }

        return $sha !== null && isset($this->bodies[$sha]) ? 'a' : null;
    }

    private function ownBody(string $key, ?string $sha): bool
    {
        $route = $this->routes[$key];
        if ($route['standing'] && $route['body'] === null && $sha !== null) {
            $this->routes[$key]['body'] = $sha;
            $this->bodies[$sha] = true;
        }
        return $sha === null ? $route['standing'] : $this->routes[$key]['body'] === $sha;
    }

    /**
     * The operation files that still contain the class make wrote.
     *
     * @return list<string>
     */
    public function standing(): array
    {
        return array_keys(array_filter($this->unfilled));
    }

    /**
     * Describe the first obstacle to a complete declaration, in precedence order.
     *
     * @param array<mixed> $entry
     */
    public function notWhole(array $entry, int $seq): ?string
    {
        $operations = array_filter(\is_array($entry['operations'] ?? null) ? $entry['operations'] : [], 'is_array');
        $saw = "the house observed «{$entry['subject']}» declaring ";
        if ($operations === []) {
            return "{$saw}no operation (seq {$seq})";
        }
        $of = \count($operations) . ' operation' . (\count($operations) === 1 ? '' : 's');
        $scaffolds = array_filter($operations, fn (array $one): bool => \is_string($one['file'] ?? null) && ($this->unfilled[$one['file']] ?? false));
        if ($scaffolds !== []) {
            return "{$saw}{$of}, " . \count($scaffolds) . " of them still the scaffold «make» landed (seq {$seq}): " . self::names($scaffolds)
                . ' — fill ' . (\count($scaffolds) === 1 ? 'it' : 'them') . ' with implement';
        }

        return self::undeclared($operations, $saw . $of, $seq);
    }

    /** @param array<array<mixed>> $operations */
    private static function undeclared(array $operations, string $saw, int $seq): ?string
    {
        foreach (['effects' => 'declaring no effects', 'scoped' => 'mutating with no scope'] as $field => $problem) {
            $missing = array_filter($operations, static fn (array $one): bool => ($one[$field] ?? null) !== true);
            if ($missing !== []) {
                return "{$saw}, " . \count($missing) . " of them {$problem} (seq {$seq}): " . self::names($missing);
            }
        }

        return null;
    }

    /** @param array<array<mixed>> $operations */
    private static function names(array $operations): string
    {
        return implode(', ', array_map(static fn (array $one): string => \is_string($one['name'] ?? null) ? $one['name'] : '?', $operations));
    }

    /**
     * One writer as the stream recorded it: the tool, its arguments, and the house-relative paths it changed (null when
     * its result does not say).
     *
     * @param array<string, mixed> $payload
     * @param array<mixed>         $result
     *
     * @return Writer
     */
    private static function writer(array $payload, array $result): array
    {
        return [
            'tool' => \is_string($payload['tool'] ?? null) ? $payload['tool'] : null,
            'arguments' => \is_array($payload['arguments'] ?? null) ? $payload['arguments'] : [],
            'changed' => \is_array($result['changed'] ?? null) ? array_map('strval', array_keys($result['changed'])) : null,
        ];
    }

    /**
     * Who wrote what a change landed: for a promotion, the writers that ran in its trial (or, when the stream does not
     * hold them, an unknown writer of every promoted path); for any other change, the call itself.
     *
     * @param array<string, mixed> $payload
     * @param array<mixed>         $result
     * @param array<mixed>         $evidence
     *
     * @return list<Writer>
     */
    private function writersOf(array $payload, array $result, array $evidence): array
    {
        $from = \is_array($evidence['from'] ?? null) ? ($evidence['from']['workspace'] ?? null) : null;
        if (($evidence['predicate'] ?? null) !== 'promoted' || ! \is_string($from)) {
            return [self::writer($payload, $result)];
        }
        $promoted = \is_array($result['promoted'] ?? null) ? array_values(array_filter($result['promoted'], 'is_string')) : null;

        return $this->trials[$from] ?? [['tool' => null, 'arguments' => [], 'changed' => $promoted]];
    }

    /**
     * The route a `make controller` call scaffolds, as milpa/devtools derives it: its `path`, else its `route`, else the
     * controller's name without «Controller», lowercased — without slashes at either end, as observed subjects are
     * compared here. Null for anything `make` writes that is not a controller.
     *
     * @param array<mixed> $arguments
     */
    private static function scaffoldedRoute(array $arguments): ?string
    {
        if (($arguments['what'] ?? null) !== 'controller') {
            return null;
        }
        $route = $arguments['path'] ?? $arguments['route'] ?? null;
        if (\is_string($route) && $route !== '') {
            return trim($route, '/');
        }

        return \is_string($arguments['name'] ?? null) ? strtolower(str_replace('Controller', '', $arguments['name'])) : null;
    }
}
