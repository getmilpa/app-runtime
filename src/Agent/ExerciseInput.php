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

namespace Milpa\AppRuntime\Agent;

use Milpa\Command\Operation;

/**
 * Synthesizes schema-conformant exercise inputs and extracts observed entity references
 * from answering exercise outputs for {@see CapabilityExercise}.
 *
 * @internal
 */
final class ExerciseInput
{
    /**
     * Extract a scalar entity identifier produced by an answering operation during pass 1 so pass 2 can target
     * a real stored row rather than bouncing off dummy-id "not found" refusals (greenhouse evidence/1285).
     */
    public static function extractId(mixed $output): int|string|null
    {
        if (!\is_array($output)) {
            return null;
        }
        if (isset($output['id']) && (\is_int($output['id']) || (\is_string($output['id']) && $output['id'] !== ''))) {
            return $output['id'];
        }
        foreach ($output as $value) {
            if (!\is_array($value)) {
                continue;
            }
            if (isset($value['id']) && (\is_int($value['id']) || (\is_string($value['id']) && $value['id'] !== ''))) {
                return $value['id'];
            }
            $first = $value[0] ?? null;
            if (\is_array($first) && isset($first['id']) && (\is_int($first['id']) || (\is_string($first['id']) && $first['id'] !== ''))) {
                return $first['id'];
            }
        }
        foreach ($output as $key => $value) {
            if (\is_string($key) && (str_ends_with($key, '_id') || str_ends_with($key, 'Id'))
                && (\is_int($value) || (\is_string($value) && $value !== ''))) {
                return $value;
            }
        }

        return null;
    }

    /**
     * Synthesize one value per required input from `$operation->inputSchema`, substituting
     * `$observedId` into matching identifier fields.
     *
     * @return array<string, mixed>
     */
    public static function forOperation(Operation $operation, int|string|null $observedId = null): array
    {
        $schema = $operation->inputSchema ?? [];
        $properties = \is_array($schema['properties'] ?? null) ? $schema['properties'] : [];
        $input = [];
        foreach (\is_array($schema['required'] ?? null) ? $schema['required'] : [] as $name) {
            if (!\is_string($name)) {
                continue;
            }
            $declared = \is_array($properties[$name] ?? null) ? $properties[$name] : [];
            $type = $declared['type'] ?? null;
            $type = \is_array($type) ? (array_values(array_diff($type, ['null']))[0] ?? null) : $type;
            $isIdField = $observedId !== null && ($name === 'id' || str_ends_with($name, '_id') || str_ends_with($name, 'Id'));
            $input[$name] = match (true) {
                \is_array($declared['enum'] ?? null) && $declared['enum'] !== [] => array_values($declared['enum'])[0],
                $type === 'boolean' => true,
                $type === 'integer', $type === 'number' => $isIdField && (\is_int($observedId) || ctype_digit((string) $observedId)) ? (int) $observedId : 7,
                $type === 'array', $type === 'object' => [],
                default => $isIdField ? (string) $observedId : '7',
            };
        }

        return $input;
    }
}
