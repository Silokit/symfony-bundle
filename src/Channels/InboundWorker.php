<?php

declare(strict_types=1);

namespace SiloKit\Symfony\Channels;

use SiloKit\Contracts\Channels\Channels;
use SiloKit\Contracts\Channels\InboundHandler;
use SiloKit\Contracts\Context\SiloResolver;
use SiloKit\Symfony\Auth\SignInBridge;

/**
 * Hands stored WhatsApp messages to the application's InboundHandler (D60 W4), one sender at a time, in each Silo
 * that owns a connection, as that Silo's integration principal. Call it from the application's scheduler or a
 * console command, every few seconds: it returns how many messages it handed on, so a loop can run again at once
 * while there is work. The handler is the application's service aliased to SiloKit\Contracts\Channels\InboundHandler;
 * returning marks a message handled, throwing retries it later (rule channels.handler-retry).
 */
final class InboundWorker
{
    /**
     * @param array<string, string> $connections connection id => Silo id
     * @param string|null $owner the Silo that owns every connection not listed
     */
    public function __construct(
        private readonly Channels $channels,
        private readonly SiloResolver $resolver,
        private readonly SignInBridge $bridge,
        private readonly InboundHandler $handler,
        private readonly array $connections,
        private readonly ?string $owner = null,
    ) {
    }

    /** @param string|null $siloId one Silo, or every Silo that owns a connection */
    public function handOnDue(?string $siloId = null, int $limit = 50): int
    {
        $n = 0;
        foreach ($this->silos($siloId) as $silo) {
            $n += $this->channels->handOnDue($this->resolver->resolve($this->bridge->integrationRequest($silo)), $this->handler, $limit);
        }

        return $n;
    }

    /** Removes closed inbound records past the Silo's retention (D60 W9). */
    public function purgeClosed(?string $siloId = null, int $limit = 500): int
    {
        $n = 0;
        foreach ($this->silos($siloId) as $silo) {
            $n += $this->channels->purgeClosed($this->resolver->resolve($this->bridge->integrationRequest($silo)), $limit);
        }

        return $n;
    }

    /** @return list<string> */
    private function silos(?string $siloId): array
    {
        $all = array_values(array_unique([...($this->owner === null ? [] : [$this->owner]), ...array_values($this->connections)]));
        if ($siloId === null) {
            return $all;
        }

        return \in_array($siloId, $all, true) ? [$siloId] : throw new \InvalidArgumentException('No connection belongs to that Silo.');
    }
}
