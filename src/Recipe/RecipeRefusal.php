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

namespace Milpa\AppRuntime\Recipe;

/**
 * Only an explicit refusal from the recipe runner may supply a diagnostic.
 * Provider exceptions can carry private inputs and never cross this boundary.
 *
 * @internal
 */
final class RecipeRefusal extends \RuntimeException
{
}
