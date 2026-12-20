<?php

/**
 * This file is part of milpa/app-runtime.
 *
 * (c) Rodrigo Vicente - TeamX Agency — https://teamx.agency <hola@teamx.agency>
 *
 * @license Apache-2.0
 *
 * @link    https://github.com/getmilpa/app-runtime
 */

declare(strict_types=1);

namespace Milpa\AppRuntime\Tests\Fixtures;

use Milpa\AppRuntime\Agent\PluginAuthoringPolicy;
use Milpa\Command\CommandProvider;
use Milpa\Command\Effect\EffectProfile;
use Milpa\Command\Operation;
use Milpa\Console\OperationBoundary;
use Milpa\Interfaces\Di\DIContainerInterface;

/** A configured provider that makes the selected boot and the number of calls observable. */
final class RepairTools implements CommandProvider
{
    public function __construct(private readonly DIContainerInterface $container)
    {
    }

    /** @return list<Operation> */
    public function operations(): array
    {
        $boundary = $this->container->get(OperationBoundary::class);

        return array_map(static fn (string $name): Operation => new Operation(
            name: $name,
            description: 'Report which operation ran',
            handler: static function (array $input) use ($name, $boundary): array {
                if ($input['fail'] ?? false) {
                    fwrite(\STDERR, 'attempt');
                    throw new \RuntimeException('repair refused');
                }

                return ['ok' => $boundary instanceof PluginAuthoringPolicy, 'ran' => $name];
            },
            scopes: $name === 'source:read' ? ['probe:read'] : [],
            effects: EffectProfile::readOnly(),
        ), [
            'make', 'implement', 'edit', 'source:read', 'source:page', 'artifact:list', 'artifact:contract', 'contract:search',
            'package:artifacts', 'test:list', 'test:show', 'discover',
            'test', 'test:delta', 'plugins.register', 'domain:run', 'source:other', 'edit:more',
        ]);
    }
}
