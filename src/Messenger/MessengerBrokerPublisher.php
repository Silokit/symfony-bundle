<?php

declare(strict_types=1);

namespace SiloKit\Symfony\Messenger;

use SiloKit\Contracts\Event\BrokerPublisher;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Core's outbox to Symfony Messenger (rule event.broker-delivery; framework-integration §5). Returns
 * only when the bus accepted the message (for an async transport: the transport stored it); any
 * failure throws, and Core's relay retries, then dead-letters. Delivery is at least once.
 *
 * Order: Core's relay hands messages over in `sequence` order per aggregate. Keep that order by
 * routing SiloKitEventMessage to one transport consumed by one worker; parallel workers may reorder.
 */
final class MessengerBrokerPublisher implements BrokerPublisher
{
    public function __construct(private readonly MessageBusInterface $bus)
    {
    }

    public function publish(array $envelope): void
    {
        $this->bus->dispatch(new SiloKitEventMessage($envelope));
    }
}
