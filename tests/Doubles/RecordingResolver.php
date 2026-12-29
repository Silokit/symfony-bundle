<?php

declare(strict_types=1);

namespace SiloKit\Symfony\Tests\Doubles;

use SiloKit\Contracts\Context\AuthenticatedRequest;
use SiloKit\Contracts\Context\SiloContext;
use SiloKit\Contracts\Context\SiloResolver;
use SiloKit\Contracts\Identifier\SiloId;

/** Resolves every request into the Silo it asked for, keeping the principal; remembers what it resolved. */
final class RecordingResolver implements SiloResolver
{
    /** @var list<AuthenticatedRequest> */
    public array $resolved = [];

    public function resolve(AuthenticatedRequest $request, bool $requireLiveMembership = false): SiloContext
    {
        $this->resolved[] = $request;

        return new SiloContext(SiloId::of((string) $request->requestedSiloId), $request->principal, $request->requestId, $request->correlationId,
            $request->security, [], 'silo_main', new \DateTimeImmutable(), $request->delegation);
    }
}
