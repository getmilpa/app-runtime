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
    /** Upper bound on synthetic string padding from JSON Schema `minLength`. */
    private const int MAX_SYNTHETIC_LENGTH = 1024;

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
     * Extract a non-empty string slug produced by an answering operation (top-level, nested array,
     * first list element, or `*_slug` / `*Slug` key) so sibling priming can forward real slugs.
     */
    public static function extractSlug(mixed $output): ?string
    {
        if (!\is_array($output)) {
            return null;
        }
        $direct = self::nonEmptyString($output['slug'] ?? null);
        if ($direct !== null) {
            return $direct;
        }
        foreach ($output as $value) {
            if (!\is_array($value)) {
                continue;
            }
            $nested = self::nonEmptyString($value['slug'] ?? null);
            if ($nested !== null) {
                return $nested;
            }
            $first = $value[0] ?? null;
            if (\is_array($first)) {
                $listed = self::nonEmptyString($first['slug'] ?? null);
                if ($listed !== null) {
                    return $listed;
                }
            }
        }
        foreach ($output as $key => $value) {
            if (\is_string($key) && (str_ends_with($key, '_slug') || str_ends_with($key, 'Slug'))) {
                $suffixed = self::nonEmptyString($value);
                if ($suffixed !== null) {
                    return $suffixed;
                }
            }
        }

        return null;
    }

    /**
     * Synthesize one value per required input from `$operation->inputSchema`, honoring `enum`, `format`,
     * `minLength`/`maxLength`, numeric bounds, `$observedId`, and `$observedValues`.
     *
     * @param array<string, int|string> $observedValues
     *
     * @return array<string, mixed>
     */
    public static function forOperation(Operation $operation, int|string|null $observedId = null, array $observedValues = []): array
    {
        $schema = $operation->inputSchema ?? [];
        $properties = \is_array($schema['properties'] ?? null) ? $schema['properties'] : [];
        $input = [];
        foreach (\is_array($schema['required'] ?? null) ? $schema['required'] : [] as $name) {
            if (!\is_string($name)) {
                continue;
            }
            $declared = \is_array($properties[$name] ?? null) ? $properties[$name] : [];
            $input[$name] = self::valueForField($name, $declared, $observedId, $observedValues);
        }

        return $input;
    }

    /**
     * @param array<string, mixed>      $declared
     * @param array<string, int|string> $observedValues
     */
    private static function valueForField(string $name, array $declared, int|string|null $observedId, array $observedValues): mixed
    {
        if (\is_array($declared['enum'] ?? null) && $declared['enum'] !== []) {
            return array_values($declared['enum'])[0];
        }
        $type = $declared['type'] ?? null;
        $type = \is_array($type) ? (array_values(array_diff($type, ['null']))[0] ?? null) : $type;
        $isIdField = $observedId !== null && ($name === 'id' || str_ends_with($name, '_id') || str_ends_with($name, 'Id'));

        return match (true) {
            $type === 'boolean' => true,
            $type === 'integer', $type === 'number' => $isIdField && (\is_int($observedId) || ctype_digit((string) $observedId))
                ? (int) $observedId
                : self::numberValue($declared, $type === 'integer'),
            $type === 'array', $type === 'object' => [],
            default => self::stringValue($name, $declared, $isIdField ? (string) $observedId : null, $observedValues),
        };
    }

    /** @param array<string, mixed> $declared */
    private static function numberValue(array $declared, bool $isInteger): int|float
    {
        $min = self::finiteNumber($declared['minimum'] ?? null);
        $exMin = self::finiteNumber($declared['exclusiveMinimum'] ?? null);
        $max = self::finiteNumber($declared['maximum'] ?? null);
        $exMax = self::finiteNumber($declared['exclusiveMaximum'] ?? null);
        $defaultFits = ($min === null || 7 >= $min)
            && ($exMin === null || 7 > $exMin)
            && ($max === null || 7 <= $max)
            && ($exMax === null || 7 < $exMax);
        if ($defaultFits) {
            return 7;
        }
        if ($isInteger) {
            return self::boundedInteger($min, $exMin, $max, $exMax);
        }

        return self::boundedFloat($min, $exMin, $max, $exMax);
    }

    private static function boundedInteger(int|float|null $min, int|float|null $exMin, int|float|null $max, int|float|null $exMax): int
    {
        $lows = array_filter([
            $min !== null ? (int) ceil($min) : null,
            $exMin !== null ? (int) floor($exMin) + 1 : null,
        ], 'is_int');
        $highs = array_filter([
            $max !== null ? (int) floor($max) : null,
            $exMax !== null ? (int) ceil($exMax) - 1 : null,
        ], 'is_int');
        $low = $lows === [] ? null : max($lows);
        $high = $highs === [] ? null : min($highs);
        if ($low !== null && $high !== null && $low > $high) {
            return 7;
        }

        return $low ?? $high ?? 7;
    }

    private static function boundedFloat(int|float|null $min, int|float|null $exMin, int|float|null $max, int|float|null $exMax): int|float
    {
        [$lowVal, $lowStrict] = match (true) {
            $min !== null && $exMin !== null => $exMin >= $min ? [$exMin, true] : [$min, false],
            $exMin !== null => [$exMin, true],
            $min !== null => [$min, false],
            default => [null, false],
        };
        [$highVal, $highStrict] = match (true) {
            $max !== null && $exMax !== null => $exMax <= $max ? [$exMax, true] : [$max, false],
            $exMax !== null => [$exMax, true],
            $max !== null => [$max, false],
            default => [null, false],
        };
        if ($lowVal !== null && $highVal !== null && ($lowVal > $highVal || ($lowVal == $highVal && ($lowStrict || $highStrict)))) {
            return 7;
        }
        if ($lowVal !== null && !$lowStrict) {
            return $lowVal;
        }
        if ($lowVal !== null) {
            if ($highVal === null) {
                return $lowVal + 1;
            }
            $step = $lowVal + 1;

            return (!$highStrict && $step <= $highVal) || ($highStrict && $step < $highVal) ? $step : ($lowVal + $highVal) / 2;
        }
        if ($highVal !== null) {
            return $highStrict ? $highVal - 1 : $highVal;
        }

        return 7;
    }

    /**
     * @param array<string, mixed>      $declared
     * @param array<string, int|string> $observedValues
     */
    private static function stringValue(string $name, array $declared, ?string $idValue, array $observedValues): string
    {
        if ($idValue !== null) {
            return $idValue;
        }
        $formatted = self::formattedString($declared['format'] ?? null);
        if ($formatted !== null) {
            return $formatted;
        }
        $observed = self::observedValueFor($name, $observedValues);
        if ($observed !== null) {
            return $observed;
        }

        return self::boundedString($declared);
    }

    private static function formattedString(mixed $raw): ?string
    {
        if (!\is_string($raw)) {
            return null;
        }

        return match (strtolower(trim($raw))) {
            'email', 'idn-email' => 'exercise@example.test',
            'date-time' => '2026-01-01T00:00:00+00:00',
            'date' => '2026-01-01',
            'time' => '00:00:00',
            'uri', 'url', 'iri' => 'https://example.test',
            'uuid' => '00000000-0000-4000-8000-000000000001',
            'ipv4' => '192.0.2.1',
            'ipv6' => '2001:db8::1',
            default => null,
        };
    }

    /** @param array<string, int|string> $observedValues */
    private static function observedValueFor(string $name, array $observedValues): ?string
    {
        if (isset($observedValues[$name]) && trim((string) $observedValues[$name]) !== '') {
            return (string) $observedValues[$name];
        }
        if (isset($observedValues['slug'])
            && trim((string) $observedValues['slug']) !== ''
            && ($name === 'slug' || str_ends_with($name, '_slug') || str_ends_with($name, 'Slug'))) {
            return (string) $observedValues['slug'];
        }

        return null;
    }

    /** @param array<string, mixed> $declared */
    private static function boundedString(array $declared): string
    {
        $min = \is_int($declared['minLength'] ?? null) && $declared['minLength'] >= 0 ? $declared['minLength'] : null;
        $max = \is_int($declared['maxLength'] ?? null) && $declared['maxLength'] >= 0 ? $declared['maxLength'] : null;
        if ($min !== null && $max !== null && $min > $max) {
            return '7';
        }
        $val = '7';
        if ($min !== null && \strlen($val) < $min) {
            $val = str_pad($val, min($min, self::MAX_SYNTHETIC_LENGTH), 'a');
        }
        if ($max !== null && \strlen($val) > $max) {
            $val = substr($val, 0, $max);
        }

        return $val;
    }

    private static function finiteNumber(mixed $value): int|float|null
    {
        return (\is_int($value) || \is_float($value)) && is_finite((float) $value) ? $value : null;
    }

    private static function nonEmptyString(mixed $value): ?string
    {
        return \is_string($value) && trim($value) !== '' ? $value : null;
    }
}
