<?php

declare(strict_types=1);

namespace SiloKit\Symfony\Http;

use SiloKit\Contracts\Context\Principal;
use SiloKit\Contracts\Context\SecurityContext;
use Symfony\Component\HttpFoundation\Request;

/**
 * Implemented by the application: who is acting on this request, as the application authenticated
 * them. Return null for an anonymous request (it then gets no Silo context). The assurance in the
 * SecurityContext is what the application actually verified, never more (§1.4).
 */
interface RequestPrincipal
{
    /** @return array{0: Principal, 1: SecurityContext, 2?: \SiloKit\Contracts\Policy\PolicyDelegation}|null the delegation for an agent's request only (D73, AgentAccessPrincipal) */
    public function principal(Request $request): ?array;
}
