<?php

declare(strict_types=1);

namespace SiloKit\Symfony\Messenger;

use SiloKit\Contracts\Event\BrokerPublisher;

/**
 * Hands a SiloKit event from the bus to the consumers Core dispatches to (Core's Dispatcher), which
 * deduplicate by event_id and commit their receipt with their effect: a duplicate delivery has no
 * second effect. Register it as a Messenger handler for SiloKitEventMessage.
 */
final class SiloKitEventHandler
{
    public function __construct(private readonly BrokerPublisher $consumers)
    {
    }

    public function __invoke(SiloKitEventMessage $message): void
    {
        $this->consumers->publish($message->envelope);
    }
}
