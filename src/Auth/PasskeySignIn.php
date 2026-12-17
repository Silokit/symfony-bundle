<?php

declare(strict_types=1);

namespace SiloKit\Symfony\Auth;

use SiloKit\Contracts\Authentication\Passkeys;
use SiloKit\Contracts\Context\SiloContext;
use SiloKit\Contracts\Context\SiloResolver;
use SiloKit\Contracts\Identifier\Id;

/**
 * Passkeys for a Symfony application (D65): module-auth's WebAuthn ceremonies, called as the application's
 * integration service principal in the Silo, like PhoneSignIn. A passkey is a second factor beside the phone.
 *
 * The browser side is `public/passkeys.js` (bundles/silokit/passkeys.js after assets:install): give it the
 * `public_key` options from a *Options() call, and post back the credential JSON it returns.
 *
 * Signing in where phishing_resistant is required: PhoneSignIn::sendCode() and verify() as usual, then
 * signInOptions() with the code grant, the browser's answer to prove(), and PhoneSignIn::signIn() with both grants.
 *
 * Every refused ceremony is the same UNAUTHENTICATED: tell the person to try again, never why.
 */
final class PasskeySignIn
{
    public function __construct(
        private readonly Passkeys $passkeys,
        private readonly SiloResolver $resolver,
        private readonly SignInBridge $bridge,
    ) {
    }

    /**
     * Options to add a passkey to a signed-in person's session (navigator.credentials.create()).
     *
     * @return array{challenge_id: string, expires_at: string, public_key: array<string, mixed>}
     */
    public function registrationOptions(string $sessionId, ?string $siloId = null): array
    {
        return $this->passkeys->beginRegistration($this->caller($siloId), $sessionId);
    }

    /**
     * Keeps the passkey the browser made. The person's first passkey needs `$enrollment` (from an operator's
     * issueEnrollment(), within minutes of a phone sign-in); later ones need `$passkeyGrant` from
     * stepUpOptions('auth.passkey.register', …) and prove().
     *
     * @param array<string, mixed> $credential the PublicKeyCredential JSON from the browser
     * @return array<string, mixed> contracts authentication/passkey
     * @throws \SiloKit\Contracts\Error\SiloKitException UNAUTHENTICATED, VALIDATION_FAILED
     */
    public function register(string $challengeId, string $sessionId, string $name, #[\SensitiveParameter] array $credential,
        #[\SensitiveParameter] ?string $enrollment = null, #[\SensitiveParameter] ?string $passkeyGrant = null, ?string $siloId = null): array
    {
        $request = ['challenge_id' => $challengeId, 'session_id' => $sessionId, 'name' => $name, 'credential' => $credential]
            + ($enrollment === null ? [] : ['enrollment' => $enrollment]) + ($passkeyGrant === null ? [] : ['passkey_grant' => $passkeyGrant]);

        return $this->passkeys->finishRegistration($this->caller($siloId), $request);
    }

    /**
     * Options to sign in with a passkey after the phone code (navigator.credentials.get()), bound to this sign-in.
     * The code grant is not used here: PhoneSignIn::signIn() uses it.
     *
     * @return array{challenge_id: string, expires_at: string, public_key: array<string, mixed>}
     * @throws \SiloKit\Contracts\Error\SiloKitException RESOURCE_NOT_FOUND (the person has no passkey), UNAUTHENTICATED
     */
    public function signInOptions(#[\SensitiveParameter] string $grant, string $audience, string $channel, ?string $siloId = null): array
    {
        return $this->passkeys->beginAssertion($this->caller($siloId), ['purpose' => 'sign_in', 'grant' => $grant,
            'binding' => ['action' => 'auth.sign_in', 'channel' => $channel, 'audience' => $audience]]);
    }

    /**
     * Options to confirm a passkey change with a passkey: `auth.passkey.register` (adding another) or
     * `auth.passkey.revoke` with `$passkeyId` (removing one's own).
     *
     * @return array{challenge_id: string, expires_at: string, public_key: array<string, mixed>}
     */
    public function stepUpOptions(string $action, string $sessionId, ?string $passkeyId = null, ?string $siloId = null): array
    {
        $binding = ['action' => $action, 'session_id' => $sessionId] + ($passkeyId === null ? [] : ['resource_ref' => $passkeyId]);

        return $this->passkeys->beginAssertion($this->caller($siloId), ['purpose' => 'step_up', 'binding' => $binding, 'session_id' => $sessionId]);
    }

    /**
     * Checks the browser's answer; returns a passkey grant (pkg_…, two minutes, once) for what the options were bound to.
     *
     * @param array<string, mixed> $credential
     * @return array{grant: string, passkey_id: string, purpose: string, binding_digest: string, expires_at: string}
     * @throws \SiloKit\Contracts\Error\SiloKitException UNAUTHENTICATED
     */
    public function prove(string $challengeId, #[\SensitiveParameter] array $credential, ?string $siloId = null): array
    {
        return $this->passkeys->finishAssertion($this->caller($siloId), ['challenge_id' => $challengeId, 'credential' => $credential]);
    }

    /** @return list<array<string, mixed>> contracts authentication/passkey, newest first */
    public function passkeys(Id $personId, ?string $siloId = null): array
    {
        return $this->passkeys->passkeys($this->caller($siloId), $personId);
    }

    /** The holder removes one of theirs, with a grant from stepUpOptions('auth.passkey.revoke', …, $passkeyId) and prove(). */
    public function revokeOwn(string $sessionId, string $passkeyId, #[\SensitiveParameter] string $passkeyGrant, ?string $siloId = null): array
    {
        return $this->passkeys->revokeOwn($this->caller($siloId), $sessionId, $passkeyId, $passkeyGrant);
    }

    /**
     * An operator lets a person add their first passkey (or replace lost ones): the token goes to the person out of
     * band. Called as the operator (Policy ENROLL on auth_passkey, sensitive), not as the integration.
     *
     * @return array{enrollment: string, person_id: string, expires_at: string}
     */
    public function issueEnrollment(SiloContext $operator, Id $personId, string $reason): array
    {
        return $this->passkeys->issueEnrollment($operator, $personId, $reason);
    }

    /** An operator revokes a passkey (Policy REVOKE on auth_passkey, sensitive); its sessions end. */
    public function revoke(SiloContext $operator, string $passkeyId, string $reason): array
    {
        return $this->passkeys->revokePasskey($operator, $passkeyId, $reason);
    }

    private function caller(?string $siloId): SiloContext
    {
        return $this->resolver->resolve($this->bridge->integrationRequest($siloId));
    }
}
