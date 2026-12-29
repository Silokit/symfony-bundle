<?php

declare(strict_types=1);

namespace SiloKit\Symfony\Http;

use SiloKit\Contracts\Authentication\AgentDelegations;
use SiloKit\Contracts\Context\AuthenticationAssurance;
use SiloKit\Contracts\Context\Principal;
use SiloKit\Contracts\Context\RiskLevel;
use SiloKit\Contracts\Context\SecurityContext;
use SiloKit\Contracts\Context\SiloResolver;
use SiloKit\Contracts\Error\ErrorCode;
use SiloKit\Contracts\Error\SiloKitException;
use SiloKit\Contracts\Identifier\Id;
use SiloKit\Contracts\Identifier\IdType;
use SiloKit\Contracts\Identity\PersonDirectory;
use SiloKit\Symfony\Auth\SignInBridge;
use Symfony\Component\HttpFoundation\Request;

/**
 * Requests an agent makes for a person (D73 AG3, AG6): `Authorization: Bearer` with an agent token. module-auth
 * checks the token and its delegation live (revoked, expired or blocked fails now) and counts the request (AG8);
 * the context then carries the delegation, `initiated_via: agent` and assurance `delegated`, so Policy checks the
 * delegation before any rule and audit records the agent. The PERSONA is `X-Persona-Id`, else the person's only
 * active PERSONA in the requested Silo; with several and none named, the request is anonymous.
 *
 * Any other token goes to $others (the application's RequestPrincipal, such as AccessTokenPrincipal), so one
 * service serves both. Alias Http\RequestPrincipal to this when agents are on.
 */
final class AgentAccessPrincipal implements RequestPrincipal
{
    public function __construct(
        private readonly AgentDelegations $agents,
        private readonly SiloResolver $resolver,
        private readonly SignInBridge $bridge,
        private readonly PersonDirectory $persons,
        private readonly ?RequestPrincipal $others = null,
        private readonly ?string $defaultSiloId = null,
        private readonly string $siloHeader = 'X-Silo-Id',
        private readonly ?RequestSilo $silos = null,
        private readonly string $personaHeader = 'X-Persona-Id',
    ) {
    }

    public function principal(Request $request): ?array
    {
        $header = (string) $request->headers->get('Authorization', '');
        $token = str_starts_with($header, 'Bearer ') ? substr($header, 7) : '';
        if (!self::agentToken($token)) {
            return $this->others?->principal($request);
        }
        $silo = $request->headers->get($this->siloHeader) ?? $this->silos?->siloId($request) ?? $this->defaultSiloId;
        try {
            $seen = $this->agents->verifyAgentAccess($this->resolver->resolve($this->bridge->integrationRequest($silo)), $token);
        } catch (SiloKitException $e) {
            if ($e->errorCode === ErrorCode::Unauthenticated) {
                return null;
            }
            throw $e; // RATE_LIMITED keeps its code (AG8)
        }
        $person = Id::of(IdType::Person, $seen['claims']['sub']);
        $persona = $request->headers->get($this->personaHeader) ?? $this->onlyPersona($person, $silo);
        if (!\is_string($persona) || $persona === '') {
            return null;
        }
        $d = $seen['delegation'];

        return [Principal::persona($person, Id::of(IdType::Persona, $persona)),
            (new SecurityContext($request->getClientIp(), null, AuthenticationAssurance::SingleFactor, RiskLevel::Low))->withAgent($d->agentClientId, $d->delegationId),
            $d];
    }

    /** An agent token names audience `agent`; its signature is checked by module-auth, not here. */
    private static function agentToken(string $token): bool
    {
        $parts = explode('.', $token);
        if (\count($parts) !== 3) {
            return false;
        }
        $claims = json_decode((string) base64_decode(strtr($parts[1], '-_', '+/'), true), true);

        return \is_array($claims) && ($claims['aud'] ?? null) === 'agent';
    }

    private function onlyPersona(Id $person, ?string $silo): ?string
    {
        $active = array_values(array_filter($this->persons->personas($this->bridge->integrationRequest($silo), $person),
            static fn (array $p): bool => ($p['status'] ?? null) === 'active'));

        return \count($active) === 1 ? $active[0]['persona_id'] : null;
    }
}
