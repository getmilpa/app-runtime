<?php

/** Apache-2.0 · (c) Rodrigo Vicente - TeamX Agency */
declare(strict_types=1);

namespace Milpa\AppRuntime\Agent;

use Milpa\EventStore\{Event, EventStoreInterface};

/** One immutable caller expectation before execution; candidate binding is a later fact (0403/0721). */
final class DeliveryExpectation
{
    public const EVENT = 'session.delivery_expected';

    /** Parse an explicit SDK object or CLI JSON string, never model prose.
     * @return array<string,mixed>
     */
    public static function parse(mixed $input): array
    {
        return DeliveryScope::parseExpected($input);
    }

    /** Read native provenance; malformed, duplicate and late expectations never become absence.
     * @param list<Event> $events
     *
     * @return array<string,mixed>|null
     */
    public static function read(array $events, string $session): ?array
    {
        return SessionDeclarationLedger::Delivery->read($events, $session);
    }

    /** Validate before invocation side effects; same input is idempotent even after execution.
     * @param list<Event> $events
     *
     * @return array<string,mixed>
     */
    public static function validate(array $events, string $session, mixed $input): array
    {
        return SessionDeclarationLedger::Delivery->validate($events, $session, $input)[0];
    }

    /** Record once through the trusted invocation boundary, with observed caller provenance.
     * @param array<string,mixed> $expected
     */
    public static function record(EventStoreInterface $events, string $session, array $expected, ObservedExecutor $caller): void
    {
        SessionDeclarationLedger::Delivery->record($events, $session, $expected, $caller);
    }
}
