<?php

declare(strict_types=1);

namespace SiloKit\Symfony\Auth;

use SiloKit\Contracts\Authentication\PhoneAuthentication;
use SiloKit\Contracts\Context\SiloContext;
use SiloKit\Contracts\Context\SiloResolver;
use SiloKit\Contracts\Error\ErrorCode;
use SiloKit\Contracts\Error\SiloKitException;
use SiloKit\Contracts\Identifier\Id;
use SiloKit\Contracts\Identifier\IdType;
use SiloKit\Contracts\Idempotency\IdempotencyKey;

/**
 * Phone sign-in for a Symfony application (D52): module-auth's challenges and sessions, called as the
 * application's integration service principal in the Silo the person signs in to, then the PERSONA hand-off
 * (SignInBridge::signInPerson). The application keeps the tokens (PhoneSession) and authenticates later
 * requests with them (Http\AccessTokenPrincipal). Codes, grants and tokens are never logged here.
 *
 * The integration principal needs Policy for module-auth's actions (PhoneAuthentication lists them), and
 * module-communications SEND on message, in each Silo it signs people in to.
 */
final class PhoneSignIn
{
    public function __construct(
        private readonly PhoneAuthentication $auth,
        private readonly SiloResolver $resolver,
        private readonly SignInBridge $bridge,
    ) {
    }

    /**
     * Sends a sign-in code to a phone (E.164). Returns the challenge, contracts authentication/challenge:
     * keep its challenge_id for verify().
     *
     * @return array<string, mixed>
     * @throws \SiloKit\Contracts\Error\SiloKitException RATE_LIMITED, VALIDATION_FAILED
     */
    public function sendCode(#[\SensitiveParameter] string $phone, string $audience, string $channel, ?string $siloId = null,
        string $delivery = 'sms', ?string $locale = null): array
    {
        $request = ['purpose' => 'sign_in', 'binding' => ['action' => 'auth.sign_in', 'channel' => $channel, 'audience' => $audience],
            'target' => ['phone' => $phone], 'delivery' => $delivery] + ($locale === null ? [] : ['locale' => $locale]);

        return $this->auth->issueChallenge($this->caller($siloId), $request, IdempotencyKey::of('psi-' . bin2hex(random_bytes(16))));
    }

    /**
     * Checks the code. Returns the grant, contracts authentication/grant; pass its `grant` to signIn().
     *
     * @return array<string, mixed>
     * @throws \SiloKit\Contracts\Error\SiloKitException UNAUTHENTICATED (wrong, expired or used), RATE_LIMITED
     */
    public function verify(string $challengeId, #[\SensitiveParameter] string $code, ?string $siloId = null): array
    {
        return $this->auth->verify($this->caller($siloId), $challengeId, $code);
    }

    /**
     * Starts the session with a sign_in grant, then gives the PERSON its onboarding PERSONAs in the Silo.
     *
     * @param string $deviceId the application's opaque, stable id for this browser or app install (never stored by SiloKit)
     * @param string|null $ipCountry ISO 3166-1 alpha-2 of the request's IP, if the application knows it
     * @param string|null $passkeyGrant from PasskeySignIn::prove() for this sign-in (D65): needed where the audience and
     *                    channel require phishing_resistant, which refuses the code alone with ASSURANCE_REQUIRED
     *                    before the code grant is used, so the same grant can follow with a passkey
     */
    public function signIn(#[\SensitiveParameter] string $grant, string $audience, string $channel, string $deviceId,
        ?string $ipCountry = null, ?string $siloId = null, #[\SensitiveParameter] ?string $passkeyGrant = null): PhoneSession
    {
        $request = ['grant' => $grant, 'audience' => $audience, 'channel' => $channel, 'device_id' => $deviceId]
            + ($ipCountry === null ? [] : ['ip_country' => $ipCountry]) + ($passkeyGrant === null ? [] : ['passkey_grant' => $passkeyGrant]);
        $result = $this->auth->startSession($this->caller($siloId), $request);
        $signedIn = $this->bridge->signInPerson(Id::of(IdType::Person, $result['session']['person_id']), 'phone', $siloId);

        return PhoneSession::from($result, $signedIn);
    }

    /**
     * Signs in the sender of a verified WhatsApp message (D52 A7, D60 W5): `$assertion` is the handoff's
     * (InboundHandoff::$assertion), issued by module-channels moments ago. module-auth accepts it only from the
     * service principal configured as `auth.assertion_principals.<channel>`, so make that this Silo's integration
     * principal, and only while `asserted_at` is fresh, so call this in the handler, not later. The first message from
     * a phone creates the PERSON, as a first SMS sign-in would.
     *
     * @param array{channel: string, phone: string, asserted_at: string, provider_message_ref: string} $assertion
     * @throws \SiloKit\Contracts\Error\SiloKitException UNAUTHENTICATED (stale or not from the assertion principal), VALIDATION_FAILED
     */
    public function signInByAssertion(#[\SensitiveParameter] array $assertion, string $audience, string $deviceId, ?string $siloId = null): PhoneSession
    {
        $result = $this->auth->startSessionByAssertion($this->caller($siloId), ['assertion' => $assertion, 'audience' => $audience, 'device_id' => $deviceId]);
        $signedIn = $this->bridge->signInPerson(Id::of(IdType::Person, $result['session']['person_id']), 'phone', $siloId);

        return PhoneSession::from($result, $signedIn);
    }

    /**
     * Rotates the tokens (rule authentication.session-rotation). Presenting a refresh token that was already
     * used revokes the session.
     *
     * @return array<string, mixed> contracts authentication/token-pair
     */
    public function refresh(#[\SensitiveParameter] string $refreshToken, ?string $siloId = null): array
    {
        return $this->auth->refresh($this->caller($siloId), $refreshToken);
    }

    /** Ends the session (reason `logout`). @return array<string, mixed> contracts authentication/session */
    public function signOut(string $sessionId, ?string $siloId = null): array
    {
        return $this->auth->revoke($this->caller($siloId), $sessionId, 'logout');
    }

    /**
     * "Was it you?" answered from another of the person's trusted sessions (rule authentication.new-device).
     *
     * @return array<string, mixed> contracts authentication/session
     */
    public function answer(string $sessionId, bool $wasMe, string $answeredFromSessionId, ?string $siloId = null): array
    {
        return $this->auth->answer($this->caller($siloId), $sessionId, $wasMe, $answeredFromSessionId);
    }

    /**
     * Sends a code to the email a signed-in person wants for recovery (spec v12.1.1 D52; purpose recovery,
     * action auth.recovery_email.set, bound to their session). Check it with verify(), then pass the grant to
     * setRecoveryEmail().
     *
     * @return array<string, mixed> contracts authentication/challenge
     * @throws \SiloKit\Contracts\Error\SiloKitException RATE_LIMITED, VALIDATION_FAILED
     */
    public function sendRecoveryEmailCode(#[\SensitiveParameter] string $email, string $sessionId, ?string $siloId = null, ?string $locale = null): array
    {
        $request = ['purpose' => 'recovery', 'binding' => ['action' => 'auth.recovery_email.set', 'session_id' => $sessionId],
            'target' => ['email' => $email], 'delivery' => 'email'] + ($locale === null ? [] : ['locale' => $locale]);

        return $this->auth->issueChallenge($this->caller($siloId), $request, IdempotencyKey::of('pre-' . bin2hex(random_bytes(16))));
    }

    /**
     * Makes the verified email the session's person's recovery email (operation setRecoveryEmail). Replacing
     * one already set also needs $stepUpGrant, from sendPhoneCode('auth.recovery_email.set', …) and verify();
     * the old email is told (D54). Returns only the masked email: the application keeps nothing more.
     *
     * @return array<string, mixed> contracts authentication/recovery-email
     * @throws \SiloKit\Contracts\Error\SiloKitException UNAUTHENTICATED (a grant not for this session, or no step-up when replacing), VALIDATION_FAILED (another person's email)
     */
    public function setRecoveryEmail(#[\SensitiveParameter] string $grant, string $sessionId, ?string $siloId = null,
        #[\SensitiveParameter] ?string $stepUpGrant = null): array
    {
        return $this->auth->setRecoveryEmail($this->caller($siloId), $grant, $sessionId, $stepUpGrant);
    }

    /**
     * Sends a code to the session's phone to confirm an action (purpose step_up, bound to the action and the
     * session): `auth.recovery_email.set` to replace a recovery email, `auth.recovery_email.remove` to remove
     * it (D54), or one of the application's own actions. Check it with verify().
     *
     * @return array<string, mixed> contracts authentication/challenge
     */
    public function sendPhoneCode(string $action, string $sessionId, ?string $siloId = null, ?string $locale = null): array
    {
        $request = ['purpose' => 'step_up', 'binding' => ['action' => $action, 'session_id' => $sessionId],
            'target' => ['session_id' => $sessionId], 'delivery' => 'sms'] + ($locale === null ? [] : ['locale' => $locale]);

        return $this->auth->issueChallenge($this->caller($siloId), $request, IdempotencyKey::of('psu-' . bin2hex(random_bytes(16))));
    }

    /**
     * Sends a code for one of the application's own purposes (`<application>:<name>`, D52) to a PERSON's phone by
     * SMS, bound to what it confirms (an action of the application's, and the resource, amount or scope it is
     * for). Check it with verify(), then spend the grant with consumeGrant() and the same binding.
     *
     * @param array<string, mixed> $binding contracts authentication/binding
     * @return array<string, mixed> contracts authentication/challenge
     * @throws SiloKitException RATE_LIMITED, RESOURCE_NOT_FOUND (the PERSON has no phone), VALIDATION_FAILED
     */
    public function sendCodeTo(Id $personId, string $purpose, array $binding, ?string $siloId = null, ?string $locale = null): array
    {
        $request = ['purpose' => $purpose, 'binding' => $binding, 'target' => ['person_id' => $personId->value], 'delivery' => 'sms']
            + ($locale === null ? [] : ['locale' => $locale]);

        return $this->auth->issueChallenge($this->caller($siloId), $request, IdempotencyKey::of('pap-' . bin2hex(random_bytes(16))));
    }

    /**
     * Spends a grant from verify() for the purpose and binding it was issued for (operation consumeGrant). A
     * grant is spent once: a second call, another purpose or a changed binding is refused.
     *
     * @param array<string, mixed> $binding
     * @return array<string, mixed> purpose, binding_digest, consumed_at
     * @throws SiloKitException UNAUTHENTICATED (wrong, spent or expired grant), VALIDATION_FAILED
     */
    public function consumeGrant(#[\SensitiveParameter] string $grant, string $purpose, array $binding, ?string $siloId = null): array
    {
        return $this->auth->consume($this->caller($siloId), $grant, $purpose, $binding);
    }

    /**
     * The person's recovery email, masked, or null when none is set (operation getRecoveryEmail).
     *
     * @return array<string, mixed>|null contracts authentication/recovery-email
     */
    public function recoveryEmail(Id $personId, ?string $siloId = null): ?array
    {
        try {
            return $this->auth->recoveryEmail($this->caller($siloId), $personId);
        } catch (SiloKitException $e) {
            if ($e->errorCode !== ErrorCode::ResourceNotFound) {
                throw $e;
            }

            return null;
        }
    }

    /**
     * Removes the recovery email with a grant from sendPhoneCode('auth.recovery_email.remove', …) and verify();
     * the email is told, then deleted (D54).
     *
     * @return array{removed_at: string}
     * @throws \SiloKit\Contracts\Error\SiloKitException UNAUTHENTICATED, RESOURCE_NOT_FOUND (none set)
     */
    public function removeRecoveryEmail(#[\SensitiveParameter] string $grant, string $sessionId, ?string $siloId = null): array
    {
        return $this->auth->removeRecoveryEmail($this->caller($siloId), $grant, $sessionId);
    }

    /**
     * Which of the candidate PERSONs holds this phone, or null (operation matchPhone, D66). Only an active binding,
     * only a candidate, only a PERSON with a PERSONA in the Silo; a phone held by anyone else is answered as unknown.
     * Policy decides MATCH_PHONE on auth_phone by purpose.
     *
     * @param list<string> $candidatePersonIds the PERSONs the caller already knows (1 to 1000)
     * @param string $purpose namespaced, e.g. "rankini:marshal_check"
     * @param ?string $askerPersonId the person asking, when there is one: limits are counted per asker too
     * @throws SiloKitException RATE_LIMITED, POLICY_DENIED, VALIDATION_FAILED
     */
    public function matchPhone(#[\SensitiveParameter] string $e164, array $candidatePersonIds, string $purpose, ?string $askerPersonId = null,
        ?string $siloId = null): ?string
    {
        $request = ['phone' => $e164, 'candidates' => array_values($candidatePersonIds), 'purpose' => $purpose]
            + ($askerPersonId === null ? [] : ['asker_person_id' => $askerPersonId]);

        return $this->auth->matchPhone($this->caller($siloId), $request)['matched_person_id'];
    }

    private function caller(?string $siloId): SiloContext
    {
        return $this->resolver->resolve($this->bridge->integrationRequest($siloId));
    }
}
