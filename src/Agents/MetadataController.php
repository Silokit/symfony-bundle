<?php

declare(strict_types=1);

namespace SiloKit\Symfony\Agents;

use Symfony\Component\HttpFoundation\JsonResponse;

/**
 * Where agents find the endpoints (D73): RFC 8414 authorization server metadata and RFC 9728 protected resource
 * metadata (MC4). The routes are the application's, GET, public:
 *
 *     silokit_agents_server:
 *         path: /.well-known/oauth-authorization-server
 *         controller: SiloKit\Symfony\Agents\MetadataController::server
 *     silokit_agents_resource:
 *         path: /.well-known/oauth-protected-resource
 *         controller: SiloKit\Symfony\Agents\MetadataController::resource
 */
final class MetadataController
{
    /** @param array{authorization: string, token: string, registration: string} $paths */
    public function __construct(
        private readonly AgentAuthorization $agents,
        private readonly string $issuer,
        private readonly array $paths,
        private readonly ?string $resource,
    ) {
    }

    /** @throws \InvalidArgumentException a misconfigured origin, checked here when it came from %env() (AgentOrigins) */
    private function issuer(): string
    {
        return AgentOrigins::issuer($this->issuer);
    }

    public function server(): JsonResponse
    {
        return new JsonResponse($this->agents->serverMetadata($this->issuer(), $this->paths), 200, ['Cache-Control' => 'public, max-age=3600']);
    }

    public function resource(): JsonResponse
    {
        return new JsonResponse($this->agents->resourceMetadata($this->issuer(), AgentOrigins::resource($this->resource, $this->issuer)), 200,
            ['Cache-Control' => 'public, max-age=3600']);
    }
}
