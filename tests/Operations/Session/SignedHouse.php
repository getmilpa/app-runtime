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

namespace Milpa\AppRuntime\Tests\Operations\Session;

use Milpa\Agent\PendingQuestion;
use Milpa\Agent\SessionStore;
use Milpa\AppRuntime\Operations\Session\SessionHouse;
use Milpa\AppRuntime\Operations\SessionOperations;
use Milpa\AppRuntime\Tests\Agent\BuiltHouse;
use Milpa\Container\DIContainer;
use Milpa\EventStore\EventStoreInterface;
use Milpa\EventStore\InMemoryEventStore;
use Milpa\Runtime\Kernel;
use Milpa\ToolRuntime\Identity\GrantedAuthorization;
use Milpa\ToolRuntime\Identity\OperationAuthorization;
use Milpa\ToolRuntime\Identity\VerifiedSigner;

/** A house with a ledger, a session store and — when the test says so — a signature over the call. */
trait SignedHouse
{
    use BuiltHouse;

    /** A key no line of this house enrolled. */
    private const STRANGER = 'D00D0000111122223333444455556666777788889';

    /** An app over that root; without a root it has no kernel. */
    private function app(?string $root = null, ?Kernel $kernel = null): DIContainer
    {
        $c = new DIContainer();
        $kernel ??= $root === null ? null : $this->kernel($root, []);
        if ($kernel !== null) {
            $c->registerService(Kernel::class, $kernel);
        }
        $events = new InMemoryEventStore();
        $c->registerService(EventStoreInterface::class, $events);
        $c->registerService(SessionStore::class, new SessionStore($events));

        return $c;
    }

    /** The store the operations of that app write to. */
    private function store(DIContainer $c): SessionStore
    {
        $store = (new SessionHouse($c))->sessions();
        self::assertNotNull($store);

        return $store;
    }

    /** @param array<string, mixed> $arguments */
    private function signed(DIContainer $c, string $operation, array $arguments, string $fingerprint = self::HUMAN): DIContainer
    {
        $authorization = new OperationAuthorization(operation: $operation, arguments: $arguments, host: 'lab-host', issuedAt: '2026-10-07T00:00:00+00:00', nonce: 'n-1');
        $c->{$c->has(GrantedAuthorization::class) ? 'replaceService' : 'registerService'}(GrantedAuthorization::class, new GrantedAuthorization(
            authorization: $authorization,
            signer: new VerifiedSigner($fingerprint, 'Lab <lab@example.invalid>'),
            payload: $authorization->canonical(),
            signature: 'exact-signature-bytes',
        ));

        return $c;
    }

    /**
     * What an operation of the catalogue answers, through its own handler.
     *
     * @param array<string, mixed> $input
     *
     * @return array<string, mixed>
     */
    private function call(DIContainer $c, string $operation, array $input, mixed ...$context): array
    {
        foreach ((new SessionOperations($c))->operations() as $op) {
            if ($op->name === $operation) {
                self::assertIsCallable($op->handler);

                /** @var array<string, mixed> */
                return ($op->handler)($input, ...$context);
            }
        }
        self::fail($operation . ' is not offered');
    }

    /** @param array<string, mixed>|string|null $why */
    private function asks(DIContainer $c, string $session, string $question, array|string|null $why = null): PendingQuestion
    {
        $asked = new PendingQuestion($question, 'May I?', ['yes', 'no'], \is_array($why) ? (string) json_encode($why) : $why);
        $this->store($c)->ask($session, $asked);

        return $asked;
    }
}
