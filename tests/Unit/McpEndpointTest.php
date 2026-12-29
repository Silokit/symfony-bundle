<?php

declare(strict_types=1);

namespace SiloKit\Symfony\Tests\Unit;

use PHPUnit\Framework\TestCase;
use SiloKit\Contracts\Context\SiloContext;
use SiloKit\Contracts\Idempotency\IdempotencyKey;
use SiloKit\Contracts\Mcp\Tool;
use SiloKit\Contracts\Mcp\ToolEffect;
use SiloKit\Mcp\McpServer;
use SiloKit\Mcp\McpTool;
use SiloKit\Symfony\Auth\SignInBridge;
use SiloKit\Symfony\Http\AgentAccessPrincipal;
use SiloKit\Symfony\Http\CurrentContext;
use SiloKit\Symfony\Http\SiloContextListener;
use SiloKit\Symfony\Mcp\McpController;
use SiloKit\Symfony\Tests\Doubles\FakeAgentDelegations as Fake;
use SiloKit\Symfony\Tests\Doubles\InMemoryPersonDirectory;
use SiloKit\Symfony\Tests\Doubles\RecordingResolver;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/** D73 MC2: the MCP endpoint end to end, from an agent's Bearer token to a tool handler called with the agent's context. */
final class McpEndpointTest extends TestCase
{
    public ?SiloContext $seen = null;

    public function testAnAgentCallsATool(): void
    {
        $agents = new Fake();
        $resolver = new RecordingResolver();
        $directory = new InMemoryPersonDirectory();
        $directory->personas[] = ['persona_id' => 'psn_01JX0000000000000000000001', 'person_id' => Fake::PERSON, 'silo_id' => 'SILO-ZA', 'status' => 'active'];
        $bridge = new SignInBridge($directory, 'shop', 'spn_01JFVR8Z0000000000000000ZA', 'SILO-ZA', [['role' => 'client']]);
        $tool = new class($this) implements McpTool {
            public function __construct(private readonly McpEndpointTest $test)
            {
            }

            public function tool(): Tool
            {
                return new Tool('my_orders', 'My orders', 'Your recent orders.', ['type' => 'object', 'properties' => [], 'additionalProperties' => false],
                    ['type' => 'object'], 'READ', 'order', 'shop:orders.read', ToolEffect::Read);
            }

            public function call(?SiloContext $context, array $arguments, ?IdempotencyKey $key): array
            {
                $this->test->seen = $context;

                return ['orders' => []];
            }
        };
        $stack = new RequestStack();
        $controller = new McpController(new McpServer([$tool], $agents->scopes(), 'https://shop.example/.well-known/oauth-protected-resource'), new CurrentContext($stack));
        $listener = new SiloContextListener($resolver, new AgentAccessPrincipal($agents, $resolver, $bridge, $directory, null, 'SILO-ZA'), 'SILO-ZA');

        $body = json_encode(['jsonrpc' => '2.0', 'id' => 7, 'method' => 'tools/call', 'params' => ['name' => 'my_orders', 'arguments' => (object) [],
            '_meta' => ['io.modelcontextprotocol/protocolVersion' => '2026-07-28', 'io.modelcontextprotocol/clientCapabilities' => (object) []]]]);
        $call = static fn (array $headers): Request => Request::create('/mcp', 'POST', server: $headers + ['HTTP_MCP_PROTOCOL_VERSION' => '2026-07-28',
            'HTTP_MCP_METHOD' => 'tools/call', 'HTTP_MCP_NAME' => 'my_orders', 'CONTENT_TYPE' => 'application/json'], content: $body);

        $anonymous = $call([]);
        $stack->push($anonymous);
        $listener(new RequestEvent($this->createStub(HttpKernelInterface::class), $anonymous, HttpKernelInterface::MAIN_REQUEST));
        $response = $controller($anonymous);
        self::assertSame(401, $response->getStatusCode());
        self::assertStringContainsString('resource_metadata="https://shop.example/.well-known/oauth-protected-resource"', (string) $response->headers->get('WWW-Authenticate'));
        $stack->pop();

        $agent = $call(['HTTP_AUTHORIZATION' => 'Bearer ' . Fake::accessToken()]);
        $stack->push($agent);
        $listener(new RequestEvent($this->createStub(HttpKernelInterface::class), $agent, HttpKernelInterface::MAIN_REQUEST));
        $response = $controller($agent);
        self::assertSame([200, 'application/json'], [$response->getStatusCode(), $response->headers->get('Content-Type')]);
        self::assertFalse(json_decode((string) $response->getContent(), true)['result']['isError']);
        self::assertSame(Fake::DELEGATION, $this->seen?->delegation?->delegationId->value, 'the handler gets the agent context');

        self::assertSame(405, $controller(Request::create('/mcp', 'GET'))->getStatusCode());
    }
}
