<?php

declare(strict_types=1);

namespace SiloKit\Symfony\Tests\Unit;

use PHPUnit\Framework\TestCase;
use SiloKit\Symfony\Agents\AgentOrigins;

/** D73: the issuer and resource are https, or http on a loopback host; an %env() value is checked when first used. */
final class AgentOriginsTest extends TestCase
{
    public function testHttpsAndLoopbackHttpAreAccepted(): void
    {
        self::assertSame('https://shop.example', AgentOrigins::issuer('https://shop.example/'));
        foreach (['http://localhost', 'http://localhost:8088', 'http://127.0.0.1:8000', 'http://[::1]:9000', 'https://shop.example:8443'] as $ok) {
            self::assertSame($ok, AgentOrigins::issuer($ok));
        }
        self::assertSame('https://shop.example/mcp', AgentOrigins::resource('https://shop.example/mcp', 'https://shop.example'));
        self::assertSame('http://localhost:8088/mcp', AgentOrigins::resource('http://localhost:8088/mcp', 'http://localhost:8088'));
        self::assertSame('https://shop.example', AgentOrigins::resource(null, 'https://shop.example/'), 'no resource: the issuer');
        self::assertSame('https://shop.example/.well-known/oauth-protected-resource', AgentOrigins::resourceMetadata('https://shop.example/'));
    }

    public function testAnythingElseIsRefused(): void
    {
        foreach (['http://shop.example', 'https://shop.example/app', 'https://user@shop.example', 'http://localhost.shop.example',
            'http://127.0.0.2', 'ftp://shop.example', '', 'shop.example', 'https://shop.example?x=1'] as $bad) {
            try {
                AgentOrigins::issuer($bad);
                self::fail("refused: {$bad}");
            } catch (\InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
        foreach (['http://shop.example/mcp', 'mcp', 'https://user@shop.example/mcp'] as $bad) {
            try {
                AgentOrigins::resource($bad, 'https://shop.example');
                self::fail("refused: {$bad}");
            } catch (\InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
    }

    public function testEnvValuesAreLeftForRuntime(): void
    {
        $placeholder = (new \Symfony\Component\DependencyInjection\ParameterBag\EnvPlaceholderParameterBag())->get('env(SHOP_ORIGIN)');
        self::assertTrue(AgentOrigins::fromEnv($placeholder));
        self::assertTrue(AgentOrigins::fromEnv('%env(SHOP_ORIGIN)%'));
        self::assertFalse(AgentOrigins::fromEnv('https://shop.example'));
        self::assertFalse(AgentOrigins::fromEnv(null));
    }
}
