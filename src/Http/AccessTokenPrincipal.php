<?php

declare(strict_types=1);

namespace SiloKit\Symfony\Http;

use SiloKit\Contracts\Authentication\PhoneAuthentication;
use SiloKit\Contracts\Context\AuthenticationAssurance;
use SiloKit\Contracts\Context\Principal;
use SiloKit\Contracts\Context\RiskLevel;
use SiloKit\Contracts\Context\SecurityContext;
use SiloKit\Contracts\Error\ErrorCode;
use SiloKit\Contracts\Error\SiloKitException;
use SiloKit\Contracts\Identifier\Id;
use SiloKit\Contracts\Identifier\IdType;
use Symfony\Component\HttpFoundation\Request;

/**
 * A RequestPrincipal for applications that sign people in with module-auth (D52). The access token comes
 * from `Authorization: Bearer …`, else from the Symfony session (PhoneSessionStore); the PERSONA the person
 * acts as comes from the `X-Persona-Id` header, else the session. module-auth verifies the token (signature,
 * issuer, audience, expiry, an active session); Core's resolver then checks the PERSONA is the token's
 * PERSON's and a member of the requested Silo. A missing, expired or held token makes the request
 * anonymous: the application refreshes (Auth\PhoneSignIn::refresh) or asks the person to sign in.
 *
 * The assurance is single_factor (D52 A13): possession of one phone.
 */
final class AccessTokenPrincipal implements RequestPrincipal
{
    public function __construct(
        private readonly PhoneAuthentication $auth,
        private readonly string $audience,
        private readonly string $personaHeader = 'X-Persona-Id',
    ) {
    }

    public function principal(Request $request): ?array
    {
        $header = (string) $request->headers->get('Authorization', '');
        $stored = $request->hasSession() && ($request->getSession()->isStarted() || $request->hasPreviousSession())
            ? PhoneSessionStore::read($request->getSession()) : null; // never starts a session for an API request
        $token = str_starts_with($header, 'Bearer ') ? substr($header, 7) : ($stored['access'] ?? null);
        $persona = $request->headers->get($this->personaHeader) ?? ($stored['persona'] ?? null);
        if (!\is_string($token) || $token === '' || !\is_string($persona) || $persona === '') {
            return null;
        }
        try {
            $claims = $this->auth->verifyAccess($token, $this->audience);
        } catch (SiloKitException $e) {
            if ($e->errorCode === ErrorCode::Unauthenticated) {
                return null;
            }
            throw $e;
        }
        if ($claims['sst'] !== 'active') {
            return null;
        }

        return [Principal::persona(Id::of(IdType::Person, $claims['sub']), Id::of(IdType::Persona, $persona)),
            new SecurityContext($request->getClientIp(), null, AuthenticationAssurance::SingleFactor, RiskLevel::Low)];
    }
}
