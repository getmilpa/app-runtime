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

use Milpa\AppRuntime\Operations\Conditions;
use Milpa\Command\DeclaredCondition;

/**
 * Why the live wire is not mounted, and what mounts it: two answers for whoever reads fields, one sentence for whoever
 * reads text (greenhouse decisions/0674).
 *
 * A remedy names a key or a command. It never carries the value of a secret.
 */
final readonly class Unmounted implements \Stringable
{
    /** The condition an operation declares when it cannot work without the live wire, asked where {@see LivePlugin} boots. */
    public const CONDITION = 'live.registry_mounted';

    public function __construct(public string $reason, public ?string $remedy = null)
    {
    }

    /**
     * That condition, as an operation declares it.
     *
     * @return list<DeclaredCondition>
     */
    public static function condition(): array
    {
        return Conditions::of([self::CONDITION => 'the live wire of this house is mounted: milpa/live-web is installed and `live.secret` is declared']);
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
