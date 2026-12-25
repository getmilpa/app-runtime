<?php

/** Apache-2.0 · (c) Rodrigo Vicente - TeamX Agency */
declare(strict_types=1);

namespace Milpa\AppRuntime\Agent;

use Milpa\AiGateway\StructuredOutput;
use Milpa\EventStore\{Event, EventStoreInterface};

/** An immutable caller-declared JSON projection, before execution (greenhouse 0418). */
final class DiagnosticContract
{
    public const EVENT = 'session.diagnostic_declared';

    /** Parse only a finite scalar projection of one content-addressed document.
     * @return array{path:string,sha256:string,fields:array<string,string>,equals:array<string,array{string,string}>,output?:string}
     */
    public static function parse(mixed $input): array
    {
        if (is_string($input)) {
            $input = json_decode($input, true, flags: JSON_THROW_ON_ERROR);
        }
        if (!is_array($input) || array_diff(array_keys($input), ['path', 'sha256', 'fields', 'equals', 'output']) !== []
            || !is_string($input['path'] ?? null) || !preg_match('~^[a-zA-Z0-9_.-]+(?:/[a-zA-Z0-9_.-]+)*$~D', $input['path'])
            || array_intersect(explode('/', $input['path']), ['.', '..']) !== []
            || !is_string($input['sha256'] ?? null) || !preg_match('/^[a-f0-9]{64}$/D', $input['sha256'])
            || !is_array($input['fields'] ?? null) || $input['fields'] === [] || !is_array($input['equals'] ?? null)) {
            throw new \InvalidArgumentException('A diagnostic requires path, sha256, fields and equals maps.');
        }
        $key = static fn (string $value): bool => preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $value) === 1;
        $fields = [];
        foreach ($input['fields'] as $name => $field) {
            if (!is_string($name) || !$key($name) || !is_string($field) || !$key($field)) {
                throw new \InvalidArgumentException('Diagnostic fields map output names to top-level document keys.');
            }
            $fields[$name] = $field;
        }
        $equals = [];
        foreach ($input['equals'] as $name => $pair) {
            if (!is_string($name) || !$key($name) || array_key_exists($name, $fields) || !is_array($pair)
                || array_keys($pair) !== [0, 1] || !is_string($pair[0]) || !$key($pair[0]) || !is_string($pair[1]) || !$key($pair[1])) {
                throw new \InvalidArgumentException('Diagnostic equals maps distinct output names to two document keys.');
            }
            $equals[$name] = [$pair[0], $pair[1]];
        }
        if (array_key_exists('output', $input)
            && ($input['output'] !== 'json_schema' || count($fields) + count($equals) > 64
                || array_filter([...array_keys($fields), ...array_keys($equals)], static fn ($v): bool => strlen($v) > 64) !== [])) {
            throw new \InvalidArgumentException('Diagnostic output must be json_schema with at most 64 named scalar fields (64 characters each).');
        }
        ksort($fields);
        ksort($equals);
        return ['path' => $input['path'], 'sha256' => $input['sha256'], 'fields' => $fields, 'equals' => $equals]
            + (array_key_exists('output', $input) ? ['output' => 'json_schema'] : []);
    }

    /** Derive shape solely from the declared projection, without reading source or expected values.
     * @param array<string,mixed> $criterion
     */
    public static function outputFormat(array $criterion): ?StructuredOutput
    {
        $criterion = self::parse($criterion);
        if (!isset($criterion['output'])) {
            return null;
        }
        if (!class_exists(StructuredOutput::class)) {
            throw new \RuntimeException('The gateway does not support diagnostic structured output.');
        }
        $fields = array_fill_keys(array_keys($criterion['fields']), ['string', 'number', 'boolean', 'null']);
        foreach ($criterion['equals'] as $name => $_pair) {
            $fields[$name] = ['boolean'];
        }
        return new StructuredOutput('diagnostic', $fields);
    }

    /** Read native declaration provenance; corrupt, duplicate or late facts cannot become absence.
     * @param list<Event> $events
     *
     * @return array<string,mixed>|null
     */
    public static function read(array $events, string $session): ?array
    {
        return SessionDeclarationLedger::Diagnostic->read($events, $session);
    }

    /** Validate before invocation effects; redeclaring identical scope is idempotent.
     * @param list<Event> $events
     *
     * @return array<string,mixed>
     */
    public static function validate(array $events, string $session, mixed $input): array
    {
        return SessionDeclarationLedger::Diagnostic->validate($events, $session, $input)[0];
    }

    /** Record once at the invocation boundary, without model-callable declaration tools.
     * @param array<string,mixed> $criterion
     */
    public static function record(EventStoreInterface $events, string $session, array $criterion, ObservedExecutor $caller): void
    {
        SessionDeclarationLedger::Diagnostic->record($events, $session, $criterion, $caller);
    }
}
