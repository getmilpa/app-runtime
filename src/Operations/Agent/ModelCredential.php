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

/**
 * Whom a leg asks: a provider, the key it is sent and the model it is asked for.
 */
final readonly class ModelCredential
{
    /** Hold the three together; the key is never printed by anything that receives this. */
    public function __construct(public string $provider, #[\SensitiveParameter] public string $key, public string $model)
    {
    }
}
