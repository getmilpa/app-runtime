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

namespace Milpa\AppRuntime\Support;

use Milpa\Command\Operation;
use Milpa\OpenApi\OpenApiInfo;
use Milpa\OpenApi\OpenApiSourceInterface;
use Milpa\Runtime\Kernel;

/**
 * Document only HTTP operations selected by the application (decision 0278).
 * The live catalogue omits vetoed providers. The synthesizer derives paths
 * from those operations without importing unrelated HTML routes.
 *
 * @internal
 */
final readonly class HouseOpenApiSource implements OpenApiSourceInterface
{
    public function __construct(private Kernel $kernel, private string $title, private string $version)
    {
    }

    /** {@inheritDoc} */
    public function info(): OpenApiInfo
    {
        return new OpenApiInfo($this->title, $this->version);
    }

    /**
     * Select explicitly exposed operations that can run on the HTTP surface.
     *
     * @return list<Operation>
     */
    public function operations(): array
    {
        $root = $this->kernel->root();
        $names = self::exposure($root);
        if ($names === []) {
            return [];
        }

        $catalogue = array_column(Operations::all($this->kernel, $root), null, 'name');
        $selected = [];
        foreach (\in_array('*', $names, true) ? array_keys($catalogue) : $names as $name) {
            if (isset($catalogue[$name]) && $catalogue[$name]->supportsSurface('http')) {
                $selected[$name] = $catalogue[$name];
            }
        }

        return array_values($selected);
    }

    /** @return list<string> */
    private static function exposure(string $root): array
    {
        $file = $root . '/config/http.php';
        $http = is_file($file) ? require $file : [];
        $names = $http['expose'] ?? [];
        if (!\is_array($names) || !array_is_list($names) || array_filter($names, 'is_string') !== $names) {
            throw new \InvalidArgumentException("config/http.php 'expose' must be a list of operation names.");
        }

        return $names;
    }

    /** {@inheritDoc} */
    public function routes(): array
    {
        return [];
    }
}
