<?php

declare(strict_types=1);

namespace SiloKit\Symfony\Http;

use Symfony\Component\HttpFoundation\Request;

/**
 * Optional, implemented by the application: which Silo this request asks for, when the application
 * chooses it (framework-integration §2.1), for example the Silo the user signed in to, kept in their
 * session. It is a request, never proof: Core's resolver checks the principal's membership. Return null to
 * fall back to the configured Silo. A client's `X-Silo-Id` header, when sent, comes first.
 */
interface RequestSilo
{
    public function siloId(Request $request): ?string;
}
