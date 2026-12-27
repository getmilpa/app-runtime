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

/**
 * Static dependency graph analyzer for house-defined {@see ComponentWords}.
 *
 * Runs Tarjan's strongly connected components algorithm to detect direct and transitive cycles
 * (returning the exact cycle witness path) and computes saturating tree depth and expanded node
 * weights to block exponential Billion-Laughs word expansions at define time before anything is
 * written to `config/components.json`.
 */
final class ComponentWordGraph
{
    public const MAX_DEPTH = RenderBudget::DEFAULT_MAX_DEPTH;
    public const MAX_EXPANSION_NODES = RenderBudget::DEFAULT_MAX_NODES;

    /**
     * Verifies that the complete word graph is acyclic and that every word expands within
     * {@see MAX_DEPTH} and {@see MAX_EXPANSION_NODES}.
     *
     * @param array<string, array<string, mixed>> $words Map of word name => word definition.
     *
     * @return array<string, array{depth: int, expandedNodes: int}>
     *
     * @throws InvalidScreenTree Naming the exact cycle witness or expansion overflow.
     */
    public static function assertAcyclicAndBounded(array $words): array
    {
        /** @var array<string, list<string>> $edges */
        $edges = [];
        foreach ($words as $name => $word) {
            $composition = \is_array($word['composition'] ?? null) ? $word['composition'] : [];
            $refs = [];
            foreach (self::collectTypes($composition) as $type) {
                if (\array_key_exists($type, $words)) {
                    $refs[] = $type;
                }
            }
            $edges[(string) $name] = array_values(array_unique($refs));
        }

        // Tarjan's strongly connected components for deterministic cycle detection.
        $index = 0;
        /** @var array<string, int> $indices */
        $indices = [];
        /** @var array<string, int> $lowlink */
        $lowlink = [];
        /** @var list<string> $stack */
        $stack = [];
        /** @var array<string, bool> $onStack */
        $onStack = [];

        $strongConnect = static function (string $v) use (
            &$index,
            &$indices,
            &$lowlink,
            &$stack,
            &$onStack,
            $edges,
            &$strongConnect,
        ): void {
            $indices[$v] = $index;
            $lowlink[$v] = $index;
            $index++;
            $stack[] = $v;
            $onStack[$v] = true;

            foreach ($edges[$v] ?? [] as $w) {
                if ($w === $v) {
                    throw new InvalidScreenTree(
                        'composition',
                        sprintf('cyclic component word reference detected: %s -> %s', $v, $v),
                    );
                }
                if (!isset($indices[$w])) {
                    $strongConnect($w);
                    $lowlink[$v] = min($lowlink[$v], $lowlink[$w]);
                } elseif (($onStack[$w] ?? false) === true) {
                    $lowlink[$v] = min($lowlink[$v], $indices[$w]);
                }
            }

            if ($lowlink[$v] === $indices[$v]) {
                $scc = [];
                do {
                    $w = array_pop($stack);
                    if ($w === null) {
                        break;
                    }
                    $onStack[$w] = false;
                    $scc[] = $w;
                } while ($w !== $v);

                if (\count($scc) > 1) {
                    $witness = self::cycleWitness($scc, $edges);
                    throw new InvalidScreenTree(
                        'composition',
                        'cyclic component word reference detected: ' . implode(' -> ', $witness),
                    );
                }
            }
        };

        foreach (array_keys($edges) as $node) {
            if (!isset($indices[$node])) {
                $strongConnect((string) $node);
            }
        }

        // Memoized saturating expansion weight and nesting depth check (anti-Billion-Laughs).
        /** @var array<string, array{depth: int, expandedNodes: int}> $metrics */
        $metrics = [];
        foreach (array_keys($words) as $name) {
            $name = (string) $name;
            $m = self::measureWord($name, $words, $metrics);
            if ($m['depth'] > self::MAX_DEPTH) {
                throw new InvalidScreenTree(
                    'composition',
                    sprintf('word «%s» expands to depth %d, exceeding maximum depth of %d', $name, $m['depth'], self::MAX_DEPTH),
                );
            }
            if ($m['expandedNodes'] > self::MAX_EXPANSION_NODES) {
                throw new InvalidScreenTree(
                    'composition',
                    sprintf(
                        'word «%s» expands to %d nodes, exceeding maximum budget of %d nodes',
                        $name,
                        $m['expandedNodes'],
                        self::MAX_EXPANSION_NODES,
                    ),
                );
            }
        }

        return $metrics;
    }

    /**
     * Returns every word in `$words` that directly or transitively composes `$wordName`.
     *
     * @param array<string, array<string, mixed>> $words
     *
     * @return list<string>
     */
    public static function dependentsOf(string $wordName, array $words): array
    {
        /** @var array<string, list<string>> $reverse */
        $reverse = [];
        foreach ($words as $name => $word) {
            $composition = \is_array($word['composition'] ?? null) ? $word['composition'] : [];
            foreach (array_unique(self::collectTypes($composition)) as $ref) {
                if ($ref !== $name) {
                    $reverse[$ref][] = (string) $name;
                }
            }
        }

        $visited = [];
        $queue = $reverse[$wordName] ?? [];
        while ($queue !== []) {
            $current = array_shift($queue);
            if (isset($visited[$current])) {
                continue;
            }
            $visited[$current] = true;
            foreach ($reverse[$current] ?? [] as $parent) {
                if (!isset($visited[$parent])) {
                    $queue[] = $parent;
                }
            }
        }

        $dependents = array_keys($visited);
        sort($dependents);

        return $dependents;
    }

    /**
     * The words a use of `$wordName` expands, itself included, however deep they are.
     *
     * @param array<string, array<string, mixed>> $words
     *
     * @return array<string, array<string, mixed>>
     */
    public static function madeOf(string $wordName, array $words): array
    {
        $parts = [];
        $queue = [$wordName];
        while ($queue !== []) {
            $name = array_shift($queue);
            if (isset($words[$name]) && !isset($parts[$name])) {
                $parts[$name] = $words[$name];
                $queue = [...$queue, ...self::collectTypes(\is_array($words[$name]['composition'] ?? null) ? $words[$name]['composition'] : [])];
            }
        }

        return $parts;
    }

    /**
     * Resolves all leaf/primitive component types transitively referenced by `$wordName`.
     *
     * @param array<string, array<string, mixed>> $words
     *
     * @return list<string>
     */
    public static function transitivePrimitives(string $wordName, array $words): array
    {
        $primitives = [];
        $visited = [];
        $walk = static function (string $name) use ($words, &$primitives, &$visited, &$walk): void {
            if (isset($visited[$name]) || !isset($words[$name])) {
                return;
            }
            $visited[$name] = true;
            $composition = \is_array($words[$name]['composition'] ?? null) ? $words[$name]['composition'] : [];
            foreach (self::collectTypes($composition) as $type) {
                if (isset($words[$type])) {
                    $walk($type);
                } elseif ($type !== '') {
                    $primitives[$type] = true;
                }
            }
        };

        $walk($wordName);

        return array_keys($primitives);
    }

    /**
     * @param array<string, array<string, mixed>>                  $words
     * @param array<string, array{depth: int, expandedNodes: int}> $memo
     *
     * @return array{depth: int, expandedNodes: int}
     */
    private static function measureWord(string $name, array $words, array &$memo): array
    {
        if (isset($memo[$name])) {
            return $memo[$name];
        }

        $composition = \is_array($words[$name]['composition'] ?? null) ? $words[$name]['composition'] : [];
        $memo[$name] = self::measureNode($composition, $words, $memo);

        return $memo[$name];
    }

    /**
     * @param array<string, mixed>                                 $node
     * @param array<string, array<string, mixed>>                  $words
     * @param array<string, array{depth: int, expandedNodes: int}> $memo
     *
     * @return array{depth: int, expandedNodes: int}
     */
    private static function measureNode(array $node, array $words, array &$memo): array
    {
        $type = \is_string($node['type'] ?? null) ? $node['type'] : '';
        $cap = self::MAX_EXPANSION_NODES + 1;

        if ($type !== '' && isset($words[$type])) {
            return self::measureWord($type, $words, $memo);
        }

        $children = \is_array($node['props']['children'] ?? null) ? $node['props']['children'] : [];
        $maxChildDepth = 0;
        $totalNodes = 1;

        foreach ($children as $child) {
            if (!\is_array($child)) {
                continue;
            }
            $childMetrics = self::measureNode($child, $words, $memo);
            $maxChildDepth = max($maxChildDepth, $childMetrics['depth']);
            $totalNodes = min($cap, $totalNodes + $childMetrics['expandedNodes']);
        }

        return [
            'depth' => 1 + $maxChildDepth,
            'expandedNodes' => $totalNodes,
        ];
    }

    /**
     * @param list<string>                $scc
     * @param array<string, list<string>> $edges
     *
     * @return list<string>
     */
    private static function cycleWitness(array $scc, array $edges): array
    {
        $set = array_fill_keys($scc, true);
        sort($scc);
        $start = $scc[0];
        $path = [$start];
        $seen = [$start => 0];
        $current = $start;

        while (true) {
            $next = null;
            foreach ($edges[$current] ?? [] as $candidate) {
                if (isset($set[$candidate])) {
                    $next = $candidate;
                    break;
                }
            }
            if ($next === null) {
                return [...$scc, $start];
            }
            if (isset($seen[$next])) {
                return [...array_slice($path, $seen[$next]), $next];
            }
            $seen[$next] = \count($path);
            $path[] = $next;
            $current = $next;
        }
    }

    /**
     * @param array<string, mixed> $tree
     *
     * @return list<string>
     */
    private static function collectTypes(array $tree): array
    {
        $type = \is_string($tree['type'] ?? null) ? $tree['type'] : '';
        $types = $type !== '' ? [$type] : [];
        foreach (\is_array($tree['props']['children'] ?? null) ? $tree['props']['children'] : [] as $child) {
            if (\is_array($child)) {
                $types = [...$types, ...self::collectTypes($child)];
            }
        }

        return $types;
    }
}
