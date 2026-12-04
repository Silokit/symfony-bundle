<?php

declare(strict_types=1);

namespace SiloKit\Symfony\Messenger;

/** One Core outbox envelope on the message bus (contracts event/envelope). */
final class SiloKitEventMessage
{
    /** @param array<string, mixed> $envelope */
    public function __construct(public readonly array $envelope)
    {
        if (!\is_string($envelope['event_id'] ?? null)) {
            throw new \InvalidArgumentException('An event envelope has an event_id.');
        }
    }
}
