<?php

/** Apache-2.0 · (c) Rodrigo Vicente - TeamX Agency */

declare(strict_types=1);

namespace Milpa\AppRuntime\Agent;

use Milpa\Agent\SessionStore;
use Milpa\EventStore\{Event, EventStoreInterface};

/**
 * The two caller declarations share the same append-once boundary. Their payloads,
 * schemas and execution cutoffs remain distinct. Late or corrupt evidence is never
 * interpreted as permission to append a replacement.
 *
 * @internal
 */
enum SessionDeclarationLedger: string
{
    case Delivery = 'expected';
    case Diagnostic = 'criterion';

    private const EXECUTION = ['session.turn', 'session.model_called', 'session.tool_called', 'session.trial_run_recorded'];

    /** Read the declaration and verify the entire ordered stream, even past the first match.
     * @param list<Event> $events
     *
     * @return array<string,mixed>|null
     */
    public function read(array $events, string $session): ?array
    {
        return $this->scan($events, $session)[0];
    }

    /** Parse before checking execution. An identical durable declaration can be replayed.
     * @param list<Event> $events
     *
     * @return array{array<string,mixed>,bool} Normalized value and whether a new record is needed.
     */
    public function validate(array $events, string $session, mixed $input): array
    {
        $value = $this->parse($input);
        if ($this === self::Diagnostic && (DeliveryExpectation::read($events, $session) !== null
            || DeliveryScope::read($events, $session) !== null)) {
            throw new \InvalidArgumentException('Use a separate session for diagnosis and work delivery.');
        }
        [$found, $executed] = $this->scan($events, $session);
        if ($found !== null && $found[$this->value] !== $value) {
            throw new \InvalidArgumentException($this === self::Delivery
                ? 'The delivery expectation is immutable; use a new session.'
                : 'The diagnostic contract is immutable; use a new session.');
        }
        if ($found === null && $executed) {
            throw new \InvalidArgumentException($this === self::Delivery
                ? 'Declare the delivery expectation before model or tool execution.'
                : 'Declare the diagnostic before model or tool execution.');
        }
        return [$value, $found === null];
    }

    /** Record observed caller provenance only when validation found no previous declaration.
     * @param array<string,mixed> $input
     */
    public function record(EventStoreInterface $events, string $session, array $input, ObservedExecutor $caller): void
    {
        [$value, $new] = $this->validate((new SessionStore($events))->stream($session), $session, $input);
        if ($new) {
            $events->append(new Event(
                SessionStore::PREFIX . $session,
                $this->event(),
                $this->payload($session, $value) + ['provenance' => ['source' => 'agent_invocation',
                    'channel' => $caller->source, 'principal' => $caller->principal?->toArray()]],
                $events->nextSeq(),
            ));
        }
    }

    /** @param list<Event> $events
     * @return array{array<string,mixed>|null,bool}
     */
    private function scan(array $events, string $session): array
    {
        $found = null;
        $executed = false;
        $previous = 0;
        foreach ($events as $event) {
            if ($event->streamId !== SessionStore::PREFIX . $session || $event->seq <= $previous) {
                throw new \UnexpectedValueException($this === self::Delivery
                    ? 'Invalid expectation stream provenance.' : 'Invalid diagnostic stream provenance.');
            }
            $previous = $event->seq;
            if ($event->type === $this->event()) {
                $found = $this->declaration($event, $session, $executed || $found !== null);
            }
            $executed = $executed || in_array($event->type, self::EXECUTION, true)
                || ($this === self::Delivery && $event->type === DeliveryScope::EVENT);
        }
        return [$found, $executed];
    }

    /** @return array<string,mixed> */
    private function declaration(Event $event, string $session, bool $late): array
    {
        $p = $event->payload;
        $canonical = $this->payload($session, $this->parse($p[$this->value] ?? null));
        if ($late || array_replace($p, $canonical) !== $p
            || ($p['provenance']['source'] ?? null) !== 'agent_invocation'
            || !is_string($p['provenance']['channel'] ?? null)) {
            throw new \UnexpectedValueException($this === self::Delivery
                ? 'The durable delivery expectation is inconsistent or late.'
                : 'The diagnostic declaration is inconsistent or late.');
        }
        return $p + ['seq' => $event->seq];
    }

    /** @param array<string,mixed> $value
     * @return array<string,mixed>
     */
    private function payload(string $session, array $value): array
    {
        return [
            'schema' => $this === self::Delivery ? 'milpa.delivery-expectation/v1' : 'milpa.diagnostic-contract/v1',
            'session' => $session, $this->value => $value,
            'sha256' => hash('sha256', json_encode($value, JSON_THROW_ON_ERROR)),
        ];
    }

    /** @return array<string,mixed> */
    private function parse(mixed $input): array
    {
        return $this === self::Delivery ? DeliveryExpectation::parse($input) : DiagnosticContract::parse($input);
    }

    private function event(): string
    {
        return $this === self::Delivery ? DeliveryExpectation::EVENT : DiagnosticContract::EVENT;
    }
}
