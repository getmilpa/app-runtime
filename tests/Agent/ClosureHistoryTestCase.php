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

namespace Milpa\AppRuntime\Tests\Agent;

use Milpa\Agent\SessionStore;
use Milpa\AppRuntime\Agent\ClosureVerdict;
use Milpa\AppRuntime\Agent\LegClosure;
use Milpa\AppRuntime\Agent\SessionProgressProbe;
use Milpa\EventStore\Event;
use Milpa\EventStore\InMemoryEventStore;
use PHPUnit\Framework\TestCase;

/** Shared in-memory session and promotion receipts used by the closure regressions. */
abstract class ClosureHistoryTestCase extends TestCase
{
    protected const MULTI_GOAL = "Build a complete vertical rentals module:\n"
        . "1. SQL persistence with 4 tables and reversible migrations.\n"
        . "2. Five domain operations with input validation and a bilingual CSRF HTML form.\n"
        . "3. Role authorization, an idempotent job, OpenAPI drift check, health endpoint GET /ping, and a declarative view.\n"
        . '4. Full automated test suite without hidden global state.';

    protected const SINGLE_GOAL = 'Build a Rentals plugin that serves health endpoint GET /ping without cookies.';

    protected const OP_FILE = 'src/Plugins/Rentals/Operations/BookProperty.php';

    protected InMemoryEventStore $events;

    protected SessionStore $store;

    protected int $trials = 0;

    protected function setUp(): void
    {
        $this->events = new InMemoryEventStore();
        $this->store = new SessionStore($this->events);
        $this->trials = 0;
    }

    /**
     * @param list<array<string, mixed>> $operations
     */
    protected function promotePingAndRentals(array $operations): int
    {
        $this->trial('implement', ['plugin' => 'Rentals', 'class' => 'PingController'], ['src/Plugins/Rentals/Controllers/PingController.php' => 'added']);

        return $this->promote(['src/Plugins/Rentals/Controllers/PingController.php', 'src/Plugins/Rentals/Rentals.php'], $operations, [$this->served('/ping')]);
    }

    /**
     * @param array<string, mixed>  $arguments
     * @param array<string, string> $changed
     */
    protected function trial(string $tool, array $arguments, array $changed): void
    {
        $this->store->recordToolCall('s', $tool, $arguments, (string) json_encode([
            'ran_in_trial' => true,
            'applied' => false,
            'workspace' => 'w' . ++$this->trials,
            'changed' => $changed,
            'output' => ['ok' => true],
        ]), mutating: true);
    }

    /**
     * @param list<string>               $paths
     * @param list<array<string, mixed>> $operations
     * @param list<array<string, mixed>> $observed
     */
    protected function promote(array $paths, array $operations, array $observed): int
    {
        $workspace = 'w' . $this->trials;

        return $this->store->recordToolCall('s', 'sandbox_promote', ['workspace' => $workspace], (string) json_encode([
            'ok' => true,
            'promoted' => $paths,
            'evidence' => [
                'predicate' => 'promoted',
                'subject' => $workspace,
                'environment' => ['kind' => 'house'],
                'from' => ['kind' => 'trial', 'workspace' => $workspace],
                'paths' => $paths,
            ],
            'observed' => $observed,
            'capabilities' => [[
                'predicate' => 'declared',
                'subject' => 'Rentals',
                'environment' => ['kind' => 'house'],
                'operations' => $operations,
            ]],
        ]), mutating: true);
    }

    /** @return list<array<string, mixed>> */
    protected function wholeOperations(): array
    {
        return [['name' => 'rentals:book', 'file' => self::OP_FILE, 'mutating' => true, 'effects' => true, 'scoped' => true]];
    }

    /** @return array<string, mixed> */
    protected function served(string $path): array
    {
        return [
            'predicate' => 'served',
            'route' => "GET {$path}",
            'subject' => $path,
            'status' => 200,
            'environment' => ['kind' => 'house'],
            'servedAt' => $path,
            'bytes' => 47,
            'sha256' => str_repeat('e', 64),
        ];
    }

    /** @return array<string, mixed> */
    protected function verdict(): array
    {
        $session = $this->store->load('s');
        self::assertNotNull($session);

        return ClosureVerdict::derive($session, $this->store->facts('s'), $this->store->stream('s'));
    }

    /** @return array<string, mixed>|null */
    protected function betweenSteps(): ?array
    {
        $session = $this->store->load('s');
        self::assertNotNull($session);

        return LegClosure::betweenSteps($session, $this->store->stream('s'));
    }

    /** @return array<string, mixed>|null */
    protected function step(SessionProgressProbe $probe, int $step): ?array
    {
        $this->events->append(new Event(SessionStore::PREFIX . 's', 'session.model_called', [], $this->events->nextSeq()));

        return $probe->afterStep($step);
    }

    /** @return list<array<string, mixed>> */
    protected function facts(string $type): array
    {
        return array_values(array_map(
            static fn (Event $e): array => $e->payload,
            array_filter($this->events->replay(SessionStore::PREFIX . 's'), static fn (Event $e): bool => $e->type === $type),
        ));
    }
}
