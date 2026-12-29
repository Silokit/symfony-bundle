<?php

declare(strict_types=1);

namespace SiloKit\Symfony\Agents;

use SiloKit\Contracts\Authentication\AgentDelegations;
use SiloKit\Contracts\Authentication\DelegationScope;
use SiloKit\Contracts\Context\SiloContext;
use SiloKit\Contracts\Context\SiloResolver;
use SiloKit\Contracts\Error\ContractViolation;
use SiloKit\Contracts\Error\ErrorCode;
use SiloKit\Contracts\Error\SiloKitException;
use SiloKit\Contracts\Identifier\Id;
use SiloKit\Contracts\Identifier\IdType;
use SiloKit\Symfony\Auth\SignInBridge;

/**
 * OAuth for agents acting for a person (D73 AG1–AG3), over module-auth's AgentDelegations. The endpoints are
 * RegistrationController, TokenController and MetadataController; the consent page is the application's own: it signs
 * the person in as it always does, calls consentRequest() with the query, shows the agent and each scope's sentence,
 * then redirects to grant() or deny().
 *
 * Registration, the token exchange and refresh run as the integration principal of the Silo; the person's yes runs
 * as the person. The integration needs Policy for REGISTER and READ on `auth_agent_client`, and EXCHANGE, REFRESH,
 * VERIFY on `auth_delegation`; the person's role needs DELEGATE (and REVOKE_OWN) on `auth_delegation`.
 * Codes, verifiers and tokens are never logged here.
 */
final class AgentAuthorization
{
    public function __construct(
        private readonly AgentDelegations $agents,
        private readonly SiloResolver $resolver,
        private readonly SignInBridge $bridge,
    ) {
    }

    /**
     * RFC 7591 dynamic registration (AG1). Returns the RFC 7591 response.
     *
     * @param array<string, mixed> $body the client's registration request
     * @return array<string, mixed>
     * @throws SiloKitException VALIDATION_FAILED, RATE_LIMITED
     */
    public function register(array $body, ?string $siloId = null): array
    {
        $known = ['client_name', 'client_uri', 'redirect_uris', 'grant_types', 'token_endpoint_auth_method'];
        $client = $this->agents->registerClient($this->integration($siloId), array_intersect_key($body, array_flip($known))); // other RFC 7591 fields are ignored

        return ['client_id' => $client['agent_client_id'], 'client_name' => $client['client_name'], 'client_uri' => $client['client_uri'],
            'redirect_uris' => $client['redirect_uris'], 'grant_types' => ['authorization_code', 'refresh_token'], 'response_types' => ['code'],
            'token_endpoint_auth_method' => 'none', 'client_id_issued_at' => strtotime($client['registered_at'])];
    }

    /**
     * Checks an authorization request (the query of the application's consent page) before anything is shown.
     *
     * @param array<string, mixed> $query
     * @throws AgentRequestRefused
     */
    public function consentRequest(array $query, ?string $siloId = null): ConsentRequest
    {
        $clientId = \is_string($query['client_id'] ?? null) ? $query['client_id'] : '';
        $redirect = \is_string($query['redirect_uri'] ?? null) ? $query['redirect_uri'] : '';
        try {
            $client = preg_match('/^agc_[0-9A-HJKMNP-TV-Z]{26}$/D', $clientId) === 1
                ? $this->agents->client($this->integration($siloId), Id::of(IdType::AgentClient, $clientId)) : null;
        } catch (SiloKitException $e) {
            $client = $e->errorCode === ErrorCode::ResourceNotFound ? null : throw $e;
        }
        if ($client === null || !\in_array($redirect, $client['redirect_uris'], true)) {
            throw new AgentRequestRefused('invalid_request', 'This agent is unknown here, or asked to return somewhere it did not register.');
        }
        $state = \is_string($query['state'] ?? null) ? $query['state'] : '';
        $back = static fn (string $error, string $why): AgentRequestRefused => new AgentRequestRefused($error, $why,
            self::withQuery($redirect, ['error' => $error, 'error_description' => $why] + ($state === '' ? [] : ['state' => $state])));
        if ($client['status'] === 'blocked') {
            throw $back('access_denied', 'This agent is blocked here.');
        }
        if (($query['response_type'] ?? null) !== 'code' || ($query['code_challenge_method'] ?? null) !== 'S256'
            || preg_match('/^[A-Za-z0-9_-]{43}$/D', (string) ($query['code_challenge'] ?? '')) !== 1 || \strlen($state) < 16 || \strlen($state) > 512) {
            throw $back('invalid_request', 'A code request with PKCE S256 and a state of 16 to 512 characters is needed.');
        }
        $asked = array_values(array_unique(preg_split('/ +/', trim((string) ($query['scope'] ?? '')), -1, PREG_SPLIT_NO_EMPTY) ?: []));
        $declared = [];
        foreach ($this->agents->scopes() as $s) {
            $declared[$s->scope] = $s;
        }
        if ($asked === [] || array_diff($asked, array_keys($declared)) !== []) {
            throw $back('invalid_scope', 'Ask for one or more of: ' . implode(' ', array_keys($declared)) . '.');
        }

        return new ConsentRequest($client, array_map(static fn (string $n): DelegationScope => $declared[$n], $asked), $redirect, $state,
            $this->agents->maxDays(), ['response_type' => 'code', 'client_id' => $clientId, 'redirect_uri' => $redirect, 'scope' => $asked,
                'state' => $state, 'code_challenge' => $query['code_challenge'], 'code_challenge_method' => 'S256']);
    }

    /**
     * The person said yes (AG2): their delegation, for $days (at most the request's maxDays). Returns where to
     * redirect them: back to the agent with the code and state.
     *
     * @param SiloContext $person the signed-in person's context (CurrentContext), never the integration's
     */
    public function grant(SiloContext $person, ConsentRequest $request, int $days, ?\DateTimeImmutable $now = null): string
    {
        if ($days < 1 || $days > $request->maxDays) {
            throw ContractViolation::validation("A delegation lasts 1 to {$request->maxDays} days.");
        }
        $out = $this->agents->authorize($person, $request->request, ($now ?? new \DateTimeImmutable())->modify("+{$days} days"));

        return self::withQuery($request->redirectUri, ['code' => $out['code'], 'state' => $request->state]);
    }

    /** The person said no: back to the agent with access_denied. */
    public function deny(ConsentRequest $request): string
    {
        return self::withQuery($request->redirectUri, ['error' => 'access_denied', 'state' => $request->state]);
    }

    /**
     * The token endpoint (RFC 6749 §3.2, a public client with PKCE): the code exchange, or a refresh.
     *
     * @param array<string, mixed> $form the POSTed form
     * @return array{0: int, 1: array<string, mixed>} HTTP status and the JSON body
     */
    public function token(array $form, ?string $siloId = null): array
    {
        $str = static fn (string $k): string => \is_string($form[$k] ?? null) ? $form[$k] : '';
        try {
            $pair = match ($form['grant_type'] ?? null) {
                'authorization_code' => preg_match('/^agc_[0-9A-HJKMNP-TV-Z]{26}$/D', $str('client_id')) === 1
                    ? $this->agents->exchange($this->integration($siloId), $str('code'), $str('code_verifier'), Id::of(IdType::AgentClient, $str('client_id')), $str('redirect_uri'))
                    : throw new SiloKitException(ErrorCode::Unauthenticated, 'Unknown client.'),
                'refresh_token' => $this->agents->refresh($this->integration($siloId), $str('refresh_token')),
                default => null,
            };
        } catch (SiloKitException $e) {
            return match ($e->errorCode) {
                ErrorCode::Unauthenticated => [400, ['error' => 'invalid_grant', 'error_description' => 'The code or refresh token is not valid.']],
                ErrorCode::RateLimited => [429, ['error' => 'slow_down', 'error_description' => 'Too many requests. Try again in a minute.']],
                ErrorCode::ValidationFailed => [400, ['error' => 'invalid_request', 'error_description' => $e->getMessage()]],
                default => throw $e,
            };
        }
        if ($pair === null) {
            return [400, ['error' => 'unsupported_grant_type', 'error_description' => 'authorization_code or refresh_token.']];
        }
        $claims = json_decode((string) base64_decode(strtr(explode('.', $pair['access']['token'])[1] ?? '', '-_', '+/'), true), true) ?: [];

        return [200, ['access_token' => $pair['access']['token'], 'token_type' => 'Bearer',
            'expires_in' => max(0, strtotime($pair['access']['expires_at']) - time()), 'refresh_token' => $pair['refresh']['token'],
            'scope' => implode(' ', \is_array($claims['scp'] ?? null) ? $claims['scp'] : [])]];
    }

    /**
     * RFC 8414 authorization server metadata, for `/.well-known/oauth-authorization-server`.
     *
     * @param array{authorization: string, token: string, registration: string} $paths
     * @return array<string, mixed>
     */
    public function serverMetadata(string $issuer, array $paths): array
    {
        $issuer = rtrim($issuer, '/');

        return ['issuer' => $issuer, 'authorization_endpoint' => $issuer . $paths['authorization'], 'token_endpoint' => $issuer . $paths['token'],
            'registration_endpoint' => $issuer . $paths['registration'], 'response_types_supported' => ['code'],
            'grant_types_supported' => ['authorization_code', 'refresh_token'], 'code_challenge_methods_supported' => ['S256'],
            'token_endpoint_auth_methods_supported' => ['none'], 'scopes_supported' => $this->scopeNames()];
    }

    /**
     * RFC 9728 protected resource metadata (MC4), for `/.well-known/oauth-protected-resource`.
     *
     * @return array<string, mixed>
     */
    public function resourceMetadata(string $issuer, string $resource): array
    {
        return ['resource' => $resource, 'authorization_servers' => [rtrim($issuer, '/')], 'scopes_supported' => $this->scopeNames(),
            'bearer_methods_supported' => ['header']];
    }

    /** @return list<string> */
    private function scopeNames(): array
    {
        return array_map(static fn (DelegationScope $s): string => $s->scope, $this->agents->scopes());
    }

    private function integration(?string $siloId): SiloContext
    {
        return $this->resolver->resolve($this->bridge->integrationRequest($siloId));
    }

    /** @param array<string, string> $params */
    private static function withQuery(string $url, array $params): string
    {
        return $url . (str_contains($url, '?') ? '&' : '?') . http_build_query($params, '', '&', PHP_QUERY_RFC3986);
    }
}
