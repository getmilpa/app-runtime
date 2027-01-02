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
 * Known synthesis limits: JSON Schema `pattern` regexes, `multipleOf` constraints, strings
 * longer than {@see self::MAX_SYNTHETIC_LENGTH} (`1024`), and emails longer than the RFC 5321
 * 254-character limit are not synthesized beyond those bounds.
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
     * @param array<string, mixed> $observedValues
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
     * Validates a candidate value against declared `type`, `format`, UTF-8 string length bounds,
     * and numeric bounds (`minimum`, `maximum`, `exclusiveMinimum`, `exclusiveMaximum`).
     *
     * @param array<string, mixed> $declared
     */
    public static function satisfiesSchema(mixed $value, array $declared): bool
    {
        if (!self::matchesType($value, $declared['type'] ?? null)) {
            return false;
        }
        if (\is_int($value) || \is_float($value)) {
            return self::satisfiesNumericBounds($value, $declared);
        }
        if (\is_string($value)) {
            return self::satisfiesStringConstraints($value, $declared);
        }

        return true;
    }

    /**
     * @param array<string, mixed> $declared
     * @param array<string, mixed> $observedValues
     */
    private static function valueForField(string $name, array $declared, int|string|null $observedId, array $observedValues): mixed
    {
        if (\is_array($declared['enum'] ?? null) && $declared['enum'] !== []) {
            $members = array_values($declared['enum']);
            foreach ($members as $member) {
                if (self::satisfiesSchema($member, $declared)) {
                    return $member;
                }
            }

            return $members[0];
        }
        $type = $declared['type'] ?? null;
        $type = \is_array($type) ? (array_values(array_diff($type, ['null']))[0] ?? null) : $type;

        return match (true) {
            $type === 'boolean' => true,
            $type === 'integer', $type === 'number' => self::numericFieldValue($name, $declared, $type === 'integer', $observedId, $observedValues),
            $type === 'array', $type === 'object' => [],
            default => self::stringValue($name, $declared, $observedId, $observedValues),
        };
    }

    /**
     * @param array<string, mixed> $declared
     * @param array<string, mixed> $observedValues
     */
    private static function numericFieldValue(string $name, array $declared, bool $isInteger, int|string|null $observedId, array $observedValues): int|float
    {
        foreach (self::idCandidates($name, $observedId, $observedValues) as $rawId) {
            if (\is_int($rawId) || ctype_digit($rawId)) {
                $candidate = (int) $rawId;
                if (self::satisfiesSchema($candidate, $declared)) {
                    return $candidate;
                }
            }
        }

        return self::numberValue($declared, $isInteger);
    }

    /**
     * @param array<string, mixed> $observedValues
     *
     * @return list<int|string>
     */
    private static function idCandidates(string $name, int|string|null $observedId, array $observedValues): array
    {
        $candidates = [];
        if ($name === 'id') {
            if ($observedId !== null) {
                $candidates[] = $observedId;
            }
        } elseif (str_ends_with($name, '_id') || str_ends_with($name, 'Id')) {
            $parentId = $observedValues['parent_id'] ?? null;
            if (\is_int($parentId) || (\is_string($parentId) && $parentId !== '')) {
                $candidates[] = $parentId;
            }
            if ($observedId !== null) {
                $candidates[] = $observedId;
            }
        }

        return $candidates;
    }

    /** @param array<string, mixed> $declared */
    private static function numberValue(array $declared, bool $isInteger): int|float
    {
        if (self::satisfiesNumericBounds(7, $declared)) {
            return 7;
        }
        $min = self::finiteNumber($declared['minimum'] ?? null);
        $exMin = self::finiteNumber($declared['exclusiveMinimum'] ?? null);
        $max = self::finiteNumber($declared['maximum'] ?? null);
        $exMax = self::finiteNumber($declared['exclusiveMaximum'] ?? null);

        return $isInteger
            ? self::boundedInteger($min, $exMin, $max, $exMax)
            : self::boundedFloat($min, $exMin, $max, $exMax);
    }

    private static function boundedInteger(int|float|null $min, int|float|null $exMin, int|float|null $max, int|float|null $exMax): int
    {
        $lows = [];
        if ($min !== null) {
            $cand = self::intLowerFromMin($min);
            if ($cand === null) {
                return 7;
            }
            $lows[] = $cand;
        }
        if ($exMin !== null) {
            $cand = self::intLowerFromExMin($exMin);
            if ($cand === null) {
                return 7;
            }
            $lows[] = $cand;
        }
        $highs = [];
        if ($max !== null) {
            $cand = self::intUpperFromMax($max);
            if ($cand === null) {
                return 7;
            }
            $highs[] = $cand;
        }
        if ($exMax !== null) {
            $cand = self::intUpperFromExMax($exMax);
            if ($cand === null) {
                return 7;
            }
            $highs[] = $cand;
        }
        $low = $lows === [] ? null : max($lows);
        $high = $highs === [] ? null : min($highs);
        if ($low !== null && $high !== null && $low > $high) {
            return 7;
        }

        return $low ?? $high ?? 7;
    }

    private static function intLowerFromMin(int|float $min): ?int
    {
        if (\is_int($min)) {
            return $min;
        }
        $ceil = ceil($min);
        if ($ceil >= (float) \PHP_INT_MAX) {
            return null;
        }

        return $ceil <= (float) \PHP_INT_MIN ? \PHP_INT_MIN : (int) $ceil;
    }

    private static function intLowerFromExMin(int|float $exMin): ?int
    {
        if (\is_int($exMin)) {
            return $exMin === \PHP_INT_MAX ? null : $exMin + 1;
        }
        $floor = floor($exMin);
        if ($floor >= (float) \PHP_INT_MAX) {
            return null;
        }
        if ($floor < (float) \PHP_INT_MIN) {
            return \PHP_INT_MIN;
        }
        $cand = (int) $floor;

        return $cand === \PHP_INT_MAX ? null : $cand + 1;
    }

    private static function intUpperFromMax(int|float $max): ?int
    {
        if (\is_int($max)) {
            return $max;
        }
        $floor = floor($max);
        if ($floor < (float) \PHP_INT_MIN) {
            return null;
        }

        return $floor >= (float) \PHP_INT_MAX ? \PHP_INT_MAX : (int) $floor;
    }

    private static function intUpperFromExMax(int|float $exMax): ?int
    {
        if (\is_int($exMax)) {
            return $exMax === \PHP_INT_MIN ? null : $exMax - 1;
        }
        $ceil = ceil($exMax);
        if ($ceil <= (float) \PHP_INT_MIN) {
            return null;
        }
        if ($ceil >= (float) \PHP_INT_MAX) {
            return \PHP_INT_MAX;
        }
        $cand = (int) $ceil;

        return $cand === \PHP_INT_MIN ? null : $cand - 1;
    }

    private static function boundedFloat(int|float|null $min, int|float|null $exMin, int|float|null $max, int|float|null $exMax): int|float
    {
        [$lowVal, $lowStrict] = self::tighterLower($min, $exMin);
        [$highVal, $highStrict] = self::tighterUpper($max, $exMax);
        if ($lowVal !== null && $highVal !== null && ($lowVal > $highVal || ($lowVal == $highVal && ($lowStrict || $highStrict)))) {
            return 7;
        }
        if ($lowVal !== null && !$lowStrict) {
            return $lowVal;
        }
        if ($lowVal !== null) {
            return self::stepAbove($lowVal, $highVal, $highStrict);
        }
        if ($highVal !== null) {
            return $highStrict ? self::stepBelow($highVal) : $highVal;
        }

        return 7;
    }

    /** @return array{0: int|float|null, 1: bool} */
    private static function tighterLower(int|float|null $min, int|float|null $exMin): array
    {
        return match (true) {
            $min !== null && $exMin !== null => $exMin >= $min ? [$exMin, true] : [$min, false],
            $exMin !== null => [$exMin, true],
            $min !== null => [$min, false],
            default => [null, false],
        };
    }

    /** @return array{0: int|float|null, 1: bool} */
    private static function tighterUpper(int|float|null $max, int|float|null $exMax): array
    {
        return match (true) {
            $max !== null && $exMax !== null => $exMax <= $max ? [$exMax, true] : [$max, false],
            $exMax !== null => [$exMax, true],
            $max !== null => [$max, false],
            default => [null, false],
        };
    }

    private static function stepAbove(int|float $low, int|float|null $high, bool $highStrict): int|float
    {
        $delta = max(1.0, abs((float) $low) * 1e-12);
        $step = $low + $delta;
        if ($step <= $low) {
            $step = $low + max(1.0, abs((float) $low) * 1e-6);
        }
        if ($high === null) {
            return is_finite((float) $step) && $step > $low ? $step : 7;
        }
        $candidates = [$step, ($low + $high) / 2, ...(!$highStrict ? [$high] : [])];
        foreach ($candidates as $cand) {
            if (is_finite((float) $cand) && $cand > $low && ($highStrict ? $cand < $high : $cand <= $high)) {
                return $cand;
            }
        }

        return 7;
    }

    private static function stepBelow(int|float $high): int|float
    {
        $delta = max(1.0, abs((float) $high) * 1e-12);
        $step = $high - $delta;
        if ($step >= $high) {
            $step = $high - max(1.0, abs((float) $high) * 1e-6);
        }

        return is_finite((float) $step) && $step < $high ? $step : 7;
    }

    /**
     * @param array<string, mixed> $declared
     * @param array<string, mixed> $observedValues
     */
    private static function stringValue(string $name, array $declared, int|string|null $observedId, array $observedValues): string
    {
        foreach (self::idCandidates($name, $observedId, $observedValues) as $rawId) {
            $idString = (string) $rawId;
            if (self::satisfiesSchema($idString, $declared)) {
                return $idString;
            }
        }
        $formatCandidates = self::formatCandidates($declared['format'] ?? null, $declared);
        if ($formatCandidates !== []) {
            foreach ($formatCandidates as $candidate) {
                if (self::satisfiesSchema($candidate, $declared)) {
                    return $candidate;
                }
            }

            return $formatCandidates[0];
        }
        foreach (self::observedStringCandidates($name, $observedValues) as $observed) {
            if (self::satisfiesSchema($observed, $declared)) {
                return $observed;
            }
        }

        return self::boundedString($declared);
    }

    /**
     * @param array<string, mixed> $declared
     *
     * @return list<string>
     */
    private static function formatCandidates(mixed $raw, array $declared): array
    {
        if (!\is_string($raw)) {
            return [];
        }
        $min = \is_int($declared['minLength'] ?? null) && $declared['minLength'] >= 0 ? $declared['minLength'] : null;
        $max = \is_int($declared['maxLength'] ?? null) && $declared['maxLength'] >= 0 ? $declared['maxLength'] : null;

        return match (strtolower(trim($raw))) {
            'email', 'idn-email' => ['exercise@example.test', 'a@b.test', 'a@b.co', ...self::sizedEmails($min, $max)],
            'date-time' => self::sizedDateTimes($min, $max),
            'date' => ['2026-01-01'],
            'time' => ['00:00:00'],
            'uri', 'url', 'iri' => ['https://example.test', 'https://a.co', 'http://a.b', ...self::sizedUris($min)],
            'uuid' => ['00000000-0000-4000-8000-000000000001'],
            'ipv4' => ['192.0.2.1', '1.1.1.1'],
            'ipv6' => ['2001:db8::1', '::1'],
            default => [],
        };
    }

    /** @return list<string> */
    private static function sizedDateTimes(?int $min, ?int $max): array
    {
        $out = [
            '2026-01-01T00:00:00+00:00',
            '2026-01-01T00:00:00.000Z',
            '2026-01-01T00:00:00Z',
        ];
        if ($min === null && $max === null) {
            return $out;
        }
        $low = max(22, $min ?? 22);
        $high = min(29, $max ?? 29);
        for ($len = $low; $len <= $high; ++$len) {
            $out[] = '2026-01-01T00:00:00.' . str_repeat('1', $len - 21) . 'Z';
        }

        return $out;
    }

    /** @return list<string> */
    private static function sizedEmails(?int $min, ?int $max): array
    {
        if ($min === null && $max === null) {
            return [];
        }
        $target = max(6, $min ?? 6);
        if ($max !== null && $target > $max) {
            return [];
        }
        $built = self::rfc5321Email($target);

        return $built !== null ? [$built] : [];
    }

    /**
     * Synthesizes an RFC-5321-valid email of exact length `$target` (`6..254`):
     * local-part `1..64` chars and dot-separated domain labels each `1..63` chars.
     */
    private static function rfc5321Email(int $target): ?string
    {
        if ($target < 6 || $target > 254) {
            return null;
        }
        $domain = match (true) {
            $target <= 7 => 'b.co',
            $target <= 13 => 'b.test',
            default => 'example.test',
        };
        $remaining = $target - 1 - \strlen($domain);
        $localLen = min(64, $remaining);
        $extra = $remaining - $localLen;
        if ($extra === 1) {
            --$localLen;
            ++$extra;
        }
        $prefix = '';
        while ($extra > 0) {
            if ($extra <= 64) {
                $prefix .= str_repeat('b', $extra - 1) . '.';
                $extra = 0;
            } else {
                $labelLen = ($extra - 64 === 1) ? 62 : 63;
                $prefix .= str_repeat('b', $labelLen) . '.';
                $extra -= ($labelLen + 1);
            }
        }

        return str_repeat('a', $localLen) . '@' . $prefix . $domain;
    }

    /** @return list<string> */
    private static function sizedUris(?int $min): array
    {
        if ($min === null) {
            return [];
        }
        $target = min($min, self::MAX_SYNTHETIC_LENGTH);
        $out = [];
        foreach (['https://a.co/', 'http://a.b/'] as $prefix) {
            $pad = max(0, $target - \strlen($prefix));
            $out[] = $prefix . str_repeat('a', $pad);
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $observedValues
     *
     * @return list<string>
     */
    private static function observedStringCandidates(string $name, array $observedValues): array
    {
        $candidates = [];
        $add = static function (mixed $raw) use (&$candidates): void {
            $val = self::scalarString($raw);
            if ($val !== null) {
                $candidates[] = $val;
            }
        };
        if ($name === 'slug') {
            $add($observedValues['slug'] ?? null);
            $add($observedValues['parent_slug'] ?? null);
        } elseif (str_ends_with($name, '_slug') || str_ends_with($name, 'Slug')) {
            $add($observedValues[$name] ?? null);
            $add($observedValues['parent_slug'] ?? null);
            $add($observedValues['slug'] ?? null);
        } else {
            $add($observedValues[$name] ?? null);
        }

        return $candidates;
    }

    private static function scalarString(mixed $raw): ?string
    {
        if (\is_int($raw)) {
            return (string) $raw;
        }

        return self::nonEmptyString($raw);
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
        if ($min !== null && mb_strlen($val, 'UTF-8') < $min) {
            $val = str_pad($val, min($min, self::MAX_SYNTHETIC_LENGTH), 'a');
        }
        if ($max !== null && mb_strlen($val, 'UTF-8') > $max) {
            $val = mb_substr($val, 0, $max, 'UTF-8');
        }

        return $val;
    }

    private static function matchesType(mixed $value, mixed $declaredType): bool
    {
        if ($declaredType === null) {
            return true;
        }
        $types = \is_array($declaredType) ? $declaredType : (\is_string($declaredType) ? [$declaredType] : []);
        if ($types === []) {
            return true;
        }
        foreach ($types as $type) {
            if (!\is_string($type)) {
                continue;
            }
            $ok = match ($type) {
                'null' => $value === null,
                'boolean' => \is_bool($value),
                'integer' => \is_int($value),
                'number' => \is_int($value) || \is_float($value),
                'string' => \is_string($value),
                'array' => \is_array($value) && array_is_list($value),
                'object' => \is_array($value),
                default => true,
            };
            if ($ok) {
                return true;
            }
        }

        return false;
    }

    /** @param array<string, mixed> $declared */
    private static function satisfiesNumericBounds(int|float $value, array $declared): bool
    {
        $min = self::finiteNumber($declared['minimum'] ?? null);
        $exMin = self::finiteNumber($declared['exclusiveMinimum'] ?? null);
        $max = self::finiteNumber($declared['maximum'] ?? null);
        $exMax = self::finiteNumber($declared['exclusiveMaximum'] ?? null);

        return ($min === null || $value >= $min)
            && ($exMin === null || $value > $exMin)
            && ($max === null || $value <= $max)
            && ($exMax === null || $value < $exMax);
    }

    /** @param array<string, mixed> $declared */
    private static function satisfiesStringConstraints(string $value, array $declared): bool
    {
        $len = mb_strlen($value, 'UTF-8');
        $min = \is_int($declared['minLength'] ?? null) && $declared['minLength'] >= 0 ? $declared['minLength'] : null;
        $max = \is_int($declared['maxLength'] ?? null) && $declared['maxLength'] >= 0 ? $declared['maxLength'] : null;
        if (($min !== null && $len < $min) || ($max !== null && $len > $max)) {
            return false;
        }
        $format = \is_string($declared['format'] ?? null) ? strtolower(trim($declared['format'])) : '';

        return match ($format) {
            'email', 'idn-email' => filter_var($value, \FILTER_VALIDATE_EMAIL) !== false,
            'uuid' => preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i', $value) === 1,
            'date' => preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $value) === 1,
            'time' => preg_match('/\A\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:Z|[+-]\d{2}:\d{2})?\z/i', $value) === 1,
            'date-time' => preg_match('/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:Z|[+-]\d{2}:\d{2})\z/i', $value) === 1,
            'uri', 'url', 'iri' => preg_match('/\Ahttps?:\/\/\S+\z/i', $value) === 1,
            'ipv4' => filter_var($value, \FILTER_VALIDATE_IP, \FILTER_FLAG_IPV4) !== false,
            'ipv6' => filter_var($value, \FILTER_VALIDATE_IP, \FILTER_FLAG_IPV6) !== false,
            default => true,
        };
    }

    private static function finiteNumber(mixed $value): int|float|null
    {
        return (\is_int($value) || \is_float($value)) && is_finite((float) $value) ? $value : null;
    }

    private static function nonEmptyString(mixed $value): ?string
    {
        if (!\is_string($value)) {
            return null;
        }
        $hasGraph = @preg_match('/\S/u', $value);

        return ($hasGraph === 1 || ($hasGraph === false && trim($value) !== '')) ? $value : null;
    }
}
