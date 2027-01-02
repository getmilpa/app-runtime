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

namespace Milpa\AppRuntime\Tests\Fixtures;

use Milpa\Command\CommandProvider;
use Milpa\Command\Effect\Authority;
use Milpa\Command\Effect\EffectProfile;
use Milpa\Command\Effect\Externality;
use Milpa\Command\Effect\Mutation;
use Milpa\Command\Effect\Reversibility;
use Milpa\Command\Effect\Subject;
use Milpa\Command\Operation;

/** Fixture authoring provider that writes a partial file inside the trial copy before failing. */
final class PartialFailureAuthoringOperations implements CommandProvider
{
    /** @return list<Operation> */
    public function operations(): array
    {
        return [
            new Operation(
                name: 'make',
                description: 'Writes a partial file and fails',
                handler: [self::class, 'write'],
                mutating: true,
                effects: new EffectProfile(
                    mutation: Mutation::Persistent,
                    externality: Externality::None,
                    reversibility: Reversibility::Compensatable,
                    authority: Authority::WriteAsUser,
                    subject: Subject::Executable,
                ),
            ),
        ];
    }

    /**
     * @param array<string, mixed> $input
     *
     * @return array<string, mixed>
     */
    public function write(array $input): array
    {
        $plugin = \is_string($input['plugin'] ?? null) ? $input['plugin'] : 'Owned';
        file_put_contents('src/Plugins/' . $plugin . '/partial.txt', 'partial');

        return ['ok' => false, 'error' => 'partial write before failure'];
    }
}
