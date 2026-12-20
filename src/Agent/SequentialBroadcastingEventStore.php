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

namespace Milpa\AppRuntime\Agent;

use Milpa\EventStore\Event;
use Milpa\EventStore\SequentialAppendInterface;

/**
 * Keep the allocation boundary intact when a live surface observes a session.
 * Only load this adapter when the installed store offers sequential appends.
 *
 * @internal
 */
final readonly class SequentialBroadcastingEventStore extends BroadcastingEventStore implements SequentialAppendInterface
{
    public function __construct(private SequentialAppendInterface $store, SurfaceBroadcaster $surface)
    {
        parent::__construct($store, $surface);
    }

    /** {@inheritDoc} */
    public function appendNext(string $streamId, string $type, array $payload): Event
    {
        $event = $this->store->appendNext($streamId, $type, $payload);
        $this->publish($event);

        return $event;
    }
}
