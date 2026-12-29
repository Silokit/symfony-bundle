<?php

declare(strict_types=1);

namespace SiloKit\Symfony\Tests\Unit;

use PHPUnit\Framework\TestCase;
use SiloKit\Contracts\Context\InitiatedVia;
use SiloKit\Contracts\Error\ErrorCode;
use SiloKit\Contracts\Error\SiloKitException;
use SiloKit\Symfony\Agents\AgentAuthorization;
use SiloKit\Symfony\Agents\AgentRequestRefused;
use SiloKit\Symfony\Agents\MetadataController;
use SiloKit\Symfony\Agents\RegistrationController;
use SiloKit\Symfony\Agents\TokenController;
use SiloKit\Symfony\Auth\SignInBridge;
use SiloKit\Symfony\Http\AgentAccessPrincipal;
use SiloKit\Symfony\Http\RequestPrincipal;
use SiloKit\Symfony\Http\SiloContextListener;
use SiloKit\Symfony\Tests\Doubles\Contexts;
use SiloKit\Symfony\Tests\Doubles\FakeAgentDelegations as Fake;
use SiloKit\Symfony\Tests\Doubles\InMemoryPersonDirectory;
use SiloKit\Symfony\Tests\Doubles\RecordingResolver;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/** Agents acting for a person (D73): registration, the consent request, the token endpoint, metadata and agent requests. */
final class AgentsTest extends TestCase
{
    private const ZA = 'spn_01JFVR8Z0000000000000000ZA';
    private const REDIRECT = 'https://agent.example/cb';

    private Fake $agents;
    private RecordingResolver $resolver;
    private InMemoryPersonDirectory $directory;
    private SignInBridge $bridge;
    private AgentAuthorization $authorization;

    protected function setUp(): void
    {
        $this->agents = new Fake();
        $this->resolver = new RecordingResolver();
        $this->directory = new InMemoryPersonDirectory();
        $this->bridge = new SignInBridge($this->directory, 'shop', self::ZA, 'SILO-ZA', [['role' => 'client']]);
        $this->authorization = new AgentAuthorization($this->agents, $this->resolver, $this->bridge);
    }

    /** @return array<string, string> */
    private static function query(array $over = []): array
    {
        return $over + ['response_type' => 'code', 'client_id' => Fake::CLIENT, 'redirect_uri' => self::REDIRECT, 'scope' => 'shop:orders.read',
            'state' => str_repeat('s', 16), 'code_challenge' => str_repeat('C', 43), 'code_challenge_method' => 'S256'];
    }

    public function testAnAgentRegistersAsTheIntegrationAndGetsAnRfc7591Answer(): void
    {
        $response = (new RegistrationController($this->authorization))(Request::create('/oauth/register', 'POST', content: json_encode(
            ['client_name' => 'Helper', 'redirect_uris' => [self::REDIRECT], 'software_id' => 'ignored'])));
        self::assertSame(201, $response->getStatusCode());
        $body = json_decode((string) $response->getContent(), true);
        self::assertSame([Fake::CLIENT, 'none', ['code']], [$body['client_id'], $body['token_endpoint_auth_method'], $body['response_types']]);
        [$op, $caller, $request] = $this->agents->calls[0];
        self::assertSame(['registerClient', self::ZA], [$op, $caller->principal->servicePrincipalId?->value]);
        self::assertSame(['client_name' => 'Helper', 'redirect_uris' => [self::REDIRECT]], $request, 'unknown RFC 7591 fields are dropped');
        self::assertSame(400, (new RegistrationController($this->authorization))(Request::create('/oauth/register', 'POST', content: 'no'))->getStatusCode());
    }

    public function testTheConsentRequestIsCheckedBeforeAnythingIsShownAndNeverRedirectsToAnUnregisteredPlace(): void
    {
        $consent = $this->authorization->consentRequest(self::query(['scope' => 'shop:orders.read shop:orders.write']));
        self::assertSame(['See your orders', 'Order for you to pay'], array_map(static fn ($s) => $s->consentText, $consent->scopes));
        self::assertFalse($consent->verified(), 'the page says the agent is not checked');
        self::assertSame(30, $consent->maxDays);

        foreach ([['redirect_uri' => 'https://evil.example/cb'], ['client_id' => 'agc_01JX0000000000000000000009'], ['client_id' => 'nope']] as $bad) {
            try {
                $this->authorization->consentRequest(self::query($bad));
                self::fail('refused: ' . json_encode($bad));
            } catch (AgentRequestRefused $e) {
                self::assertNull($e->redirectUrl, 'shown on the page, never redirected: ' . json_encode($bad));
            }
        }
        foreach ([[['scope' => 'shop:payouts'], 'invalid_scope'], [['code_challenge_method' => 'plain'], 'invalid_request'], [['state' => 'short'], 'invalid_request']] as [$bad, $error]) {
            try {
                $this->authorization->consentRequest(self::query($bad));
                self::fail('refused: ' . json_encode($bad));
            } catch (AgentRequestRefused $e) {
                self::assertSame($error, $e->error);
                self::assertStringStartsWith(self::REDIRECT . '?error=' . $error, (string) $e->redirectUrl);
            }
        }
        $this->agents->status = 'blocked';
        try {
            $this->authorization->consentRequest(self::query());
            self::fail('a blocked agent');
        } catch (AgentRequestRefused $e) {
            self::assertSame('access_denied', $e->error);
        }
    }

    public function testThePersonsYesRunsAsThePersonAndSendsThemBackWithTheCode(): void
    {
        $consent = $this->authorization->consentRequest(self::query());
        $person = Contexts::context('SILO-ZA');
        $now = new \DateTimeImmutable('2026-12-29T10:00:00Z');
        $url = $this->authorization->grant($person, $consent, 7, $now);
        self::assertSame(self::REDIRECT . '?code=acd_' . str_repeat('c', 43) . '&state=' . str_repeat('s', 16), $url);
        [$op, $caller, [$request, $expires]] = end($this->agents->calls);
        self::assertSame(['authorize', $person, ['shop:orders.read'], '2027-01-05T10:00:00+00:00'], [$op, $caller, $request['scope'], $expires->format('c')]);
        self::assertSame(self::REDIRECT . '?error=access_denied&state=' . str_repeat('s', 16), $this->authorization->deny($consent));
        $this->expectException(\SiloKit\Contracts\Error\ContractViolation::class);
        $this->authorization->grant($person, $consent, 31, $now);
    }

    public function testTheTokenEndpointExchangesRefreshesAndAnswersOAuthErrors(): void
    {
        $token = new TokenController($this->authorization);
        $ok = $token(Request::create('/oauth/token', 'POST', ['grant_type' => 'authorization_code', 'code' => 'acd_x', 'code_verifier' => 'v',
            'client_id' => Fake::CLIENT, 'redirect_uri' => self::REDIRECT]));
        self::assertSame(200, $ok->getStatusCode());
        self::assertStringContainsString('no-store', (string) $ok->headers->get('Cache-Control'));
        $body = json_decode((string) $ok->getContent(), true);
        self::assertSame(['Bearer', 'shop:orders.read', 'rft_' . str_repeat('r', 43)], [$body['token_type'], $body['scope'], $body['refresh_token']]);
        self::assertGreaterThan(800, $body['expires_in']);
        self::assertSame(['exchange', self::ZA], [$this->agents->calls[0][0], $this->agents->calls[0][1]->principal->servicePrincipalId?->value]);

        self::assertSame(200, $token(Request::create('/oauth/token', 'POST', ['grant_type' => 'refresh_token', 'refresh_token' => 'rft_x']))->getStatusCode());
        $error = static fn ($r): array => [$r->getStatusCode(), json_decode((string) $r->getContent(), true)['error']];
        self::assertSame([400, 'unsupported_grant_type'], $error($token(Request::create('/oauth/token', 'POST', ['grant_type' => 'password']))));
        self::assertSame([400, 'invalid_grant'], $error($token(Request::create('/oauth/token', 'POST', ['grant_type' => 'authorization_code', 'client_id' => 'x']))));
        $this->agents->refuse = ErrorCode::Unauthenticated;
        self::assertSame([400, 'invalid_grant'], $error($token(Request::create('/oauth/token', 'POST', ['grant_type' => 'authorization_code',
            'client_id' => Fake::CLIENT, 'code' => 'acd_x', 'code_verifier' => 'v', 'redirect_uri' => self::REDIRECT]))));
    }

    public function testMetadataNamesTheEndpointsAndTheResource(): void
    {
        $meta = new MetadataController($this->authorization, 'https://shop.example/', ['authorization' => '/oauth/authorize', 'token' => '/oauth/token',
            'registration' => '/oauth/register'], 'https://shop.example/mcp');
        $server = json_decode((string) $meta->server()->getContent(), true);
        self::assertSame(['https://shop.example', 'https://shop.example/oauth/authorize', 'https://shop.example/oauth/token', ['S256'], ['shop:orders.read', 'shop:orders.write']],
            [$server['issuer'], $server['authorization_endpoint'], $server['token_endpoint'], $server['code_challenge_methods_supported'], $server['scopes_supported']]);
        $resource = json_decode((string) $meta->resource()->getContent(), true);
        self::assertSame(['https://shop.example/mcp', ['https://shop.example']], [$resource['resource'], $resource['authorization_servers']]);
    }

    public function testAnAgentsRequestGetsAContextCarryingItsDelegationAndOtherTokensGoToTheApplication(): void
    {
        $others = new class implements RequestPrincipal {
            public int $asked = 0;

            public function principal(Request $request): ?array
            {
                ++$this->asked;

                return null;
            }
        };
        $this->directory->personas[] = ['persona_id' => 'psn_01JX0000000000000000000001', 'person_id' => Fake::PERSON, 'silo_id' => 'SILO-ZA', 'status' => 'active'];
        $principal = new AgentAccessPrincipal($this->agents, $this->resolver, $this->bridge, $this->directory, $others, 'SILO-ZA');
        $listener = new SiloContextListener($this->resolver, $principal, 'SILO-ZA');
        $request = Request::create('/api/orders', server: ['HTTP_AUTHORIZATION' => 'Bearer ' . Fake::accessToken()]);
        $listener(new RequestEvent($this->createStub(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST));
        $context = $request->attributes->get(SiloContextListener::ATTRIBUTE);
        self::assertSame(InitiatedVia::Agent, $context->security->initiatedVia);
        self::assertSame([Fake::DELEGATION, 'psn_01JX0000000000000000000001'], [$context->delegation->delegationId->value, $context->principal->personaId->value]);
        self::assertSame(['verifyAgentAccess', self::ZA], [$this->agents->calls[0][0], $this->agents->calls[0][1]->principal->servicePrincipalId?->value]);
        self::assertSame(0, $others->asked);

        $person = Request::create('/api/orders', server: ['HTTP_AUTHORIZATION' => 'Bearer not.a.agent']);
        self::assertNull($principal->principal($person));
        self::assertSame(1, $others->asked, "a person's token is the application's");

        $this->directory->personas[] = ['persona_id' => 'psn_01JX0000000000000000000002', 'person_id' => Fake::PERSON, 'silo_id' => 'SILO-ZA', 'status' => 'active'];
        self::assertNull($principal->principal($request), 'two PERSONAs and none named');
        $request->headers->set('X-Persona-Id', 'psn_01JX0000000000000000000002');
        self::assertSame('psn_01JX0000000000000000000002', $principal->principal($request)[0]->personaId->value);

        $this->agents->refuse = ErrorCode::Unauthenticated;
        self::assertNull($principal->principal($request), 'revoked: anonymous now');
        $this->agents->refuse = ErrorCode::RateLimited;
        try {
            $principal->principal($request);
            self::fail('rate limited');
        } catch (SiloKitException $e) {
            self::assertSame(ErrorCode::RateLimited, $e->errorCode);
        }
    }
}
