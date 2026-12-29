<?php

declare(strict_types=1);

namespace SiloKit\Symfony\Agents;

use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

/**
 * The token endpoint for agents (D73 AG2, AG3; RFC 6749 §3.2): the code exchange with PKCE, and refresh. The route is
 * the application's, POST only, with no session or CSRF check:
 *
 *     silokit_agents_token:
 *         path: /oauth/token
 *         controller: SiloKit\Symfony\Agents\TokenController
 *         methods: [POST]
 */
final class TokenController
{
    public function __construct(private readonly AgentAuthorization $agents)
    {
    }

    public function __invoke(Request $request): JsonResponse
    {
        [$status, $body] = $this->agents->token($request->request->all());

        return new JsonResponse($body, $status, ['Cache-Control' => 'no-store', 'Pragma' => 'no-cache']);
    }
}
