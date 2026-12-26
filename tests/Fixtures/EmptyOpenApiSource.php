<?php

/**
 * This file is part of milpa/app-runtime — the runtime an app composes to expose its operations.
 *
 * (c) Rodrigo Vicente - TeamX Agency — https://teamx.agency <hola@teamx.agency>
 *
 * @license Apache-2.0
 *
 * @link    https://github.com/getmilpa/app-runtime
 */

declare(strict_types=1);

namespace Milpa\AppRuntime\Tests\Fixtures;

use Milpa\OpenApi\OpenApiInfo;
use Milpa\OpenApi\OpenApiSourceInterface;

/** The source that a house's own plugin binds, for houses booted in another process. */
final class EmptyOpenApiSource implements OpenApiSourceInterface
{
    public function info(): OpenApiInfo
    {
        return new OpenApiInfo('Explicit');
    }

    public function operations(): array
    {
        return [];
    }

    public function routes(): array
    {
        return [];
    }
}
