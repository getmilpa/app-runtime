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
 * Why the live wire is not mounted, and what mounts it: two answers for whoever reads fields, one sentence for whoever
 * reads text (greenhouse decisions/0674).
 *
 * A remedy names a key or a command. It never carries the value of a secret.
 */
final readonly class Unmounted implements \Stringable
{
    public function __construct(public string $reason, public ?string $remedy = null)
    {
    }

    /** What a host said, as this class: a sentence is a reason with no remedy, and a host that says nothing leaves only the fact. */
    public static function from(string|\Stringable|null $said): self
    {
        return $said instanceof self ? $said : new self($said === null ? 'live screen registry is not mounted' : (string) $said);
    }

    public function __toString(): string
    {
        return $this->reason . ($this->remedy === null ? '' : ' — ' . $this->remedy);
    }
}
