<?php

declare(strict_types=1);

namespace SiloKit\Symfony\Mcp;

use SiloKit\Mcp\McpRequest;
use SiloKit\Mcp\McpServer;
use SiloKit\Symfony\Http\CurrentContext;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The MCP endpoint (D73 MC2): silokit/mcp's server at one path. The route is the application's, POST (GET and DELETE
 * get 405 from the server), with no session or CSRF check: the agent's Bearer token is the proof, and
 * Http\AgentAccessPrincipal has already turned it into the request's context.
 *
 *     silokit_mcp:
 *         path: /mcp
 *         controller: SiloKit\Symfony\Mcp\McpController
 *         methods: [GET, POST, DELETE]
 */
final class McpController
{
    public function __construct(private readonly McpServer $server, private readonly CurrentContext $context)
    {
    }

    public function __invoke(Request $request): Response
    {
        $headers = [];
        foreach ($request->headers->all() as $name => $values) {
            $headers[$name] = (string) ($values[0] ?? '');
        }
        $out = $this->server->handle(new McpRequest($request->getMethod(), $headers, (string) $request->getContent(),
            $this->context->has() ? $this->context->get() : null));

        return new Response($out->content(), $out->status, $out->headers + ($out->body === null ? [] : ['Content-Type' => 'application/json']));
    }
}
