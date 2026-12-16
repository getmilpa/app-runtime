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
 * Per-compilation and per-render safety budget that bounds component tree nesting depth and
 * total expanded node count, preventing recursive or exponential expansion bombs at runtime.
 */
final class RenderBudget
{
    public const DEFAULT_MAX_DEPTH = 16;
    public const DEFAULT_MAX_NODES = 2500;

    private int $nodes = 0;

    public function __construct(
        private readonly int $maxDepth = self::DEFAULT_MAX_DEPTH,
        private readonly int $maxNodes = self::DEFAULT_MAX_NODES,
    ) {
    }

    /**
     * Records entry into one component node at `$depth` and throws when either safety bound is crossed.
     *
     * @throws InvalidScreenTree When `$depth` exceeds max depth or total nodes exceed max nodes.
     */
    public function enter(int $depth, string $path = 'composition'): void
    {
        if ($depth > $this->maxDepth) {
            throw new InvalidScreenTree(
                $path,
                sprintf('component tree exceeds maximum nesting depth of %d', $this->maxDepth),
            );
        }

        $this->nodes++;
        if ($this->nodes > $this->maxNodes) {
            throw new InvalidScreenTree(
                $path,
                sprintf('component tree exceeds maximum expanded node budget of %d', $this->maxNodes),
            );
        }
    }

    /**
     * Returns the number of component nodes entered so far under this budget.
     */
    public function count(): int
    {
        return $this->nodes;
    }
}
