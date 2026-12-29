<?php

declare(strict_types=1);

namespace SiloKit\Symfony\Mcp;

use SiloKit\Contracts\Authentication\AgentDelegations;
use SiloKit\Symfony\Agents\AgentOrigins;
use SiloKit\Core\Boot\Application;
use SiloKit\Mcp\McpServer;
use SiloKit\Mcp\McpTool;

/** Builds silokit/mcp's server from the application's McpTool services and module-auth's declared scopes. */
final class McpServices
{
    /**
     * @param iterable<McpTool> $tools
     * @param list<string> $origins
     */
    public static function server(Application $app, AgentDelegations $agents, iterable $tools, string $issuer, array $origins,
        string $name, string $version, ?string $instructions): McpServer
    {
        return new McpServer($tools, $agents->scopes(), AgentOrigins::resourceMetadata($issuer), $app->kernel->audit(), $origins, $name, $version, $instructions);
    }
}
