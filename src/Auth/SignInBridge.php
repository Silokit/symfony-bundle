<?php

declare(strict_types=1);

namespace SiloKit\Symfony\Auth;

use SiloKit\Contracts\Context\AuthenticatedRequest;
use SiloKit\Contracts\Context\AuthenticationAssurance;
use SiloKit\Contracts\Context\Principal;
use SiloKit\Contracts\Context\RiskLevel;
use SiloKit\Contracts\Context\SecurityContext;
use SiloKit\Contracts\Error\ErrorCode;
use SiloKit\Contracts\Error\SiloKitException;
use SiloKit\Contracts\Identifier\Id;
use SiloKit\Contracts\Identifier\IdType;
use SiloKit\Contracts\Idempotency\IdempotencyKey;
use SiloKit\Contracts\Identity\AuthRef;
use SiloKit\Contracts\Identity\PersonDirectory;
use SiloKit\Contracts\Localization\LocaleRules;

/**
 * Authentication hand-off (contracts docs/framework-integration.md §1). The application authenticates
 * its own users; this turns "user X signed in" into the PERSON and PERSONA SiloKit knows them by.
 *
 * Every directory call is made as the application's integration **service principal**, never as the
 * user. The PERSON is found by exact auth_ref (`app:<application-id>`, the application's stable user
 * id), or created on first sign-in with the onboarding PERSONAs. Idempotency keys are derived from the
 * auth_ref, so a retry or concurrent first sign-ins create one PERSON and one PERSONA per role.
 */
final class SignInBridge
{
    private readonly Id $integration;

    /**
     * @param list<array{role: string, attributes?: array<string, string|bool|int>}> $onboarding PERSONAs a new user gets in $siloId
     */
    public function __construct(
        private readonly PersonDirectory $directory,
        private readonly string $applicationId,
        string $integrationPrincipal,
        private readonly string $siloId,
        private readonly array $onboarding,
    ) {
        $this->integration = Id::of(IdType::ServicePrincipal, $integrationPrincipal); // spn_…, or it fails at boot
        AuthRef::application($applicationId, 'probe'); // the application id is valid in an auth_ref
    }

    /**
     * @param string $userId the application's stable, opaque user id; never an email address or phone number
     * @param string $displayName used only when the PERSON is created
     */
    public function signIn(string $userId, string $displayName, ?string $method = null): SignedIn
    {
        if (str_contains($userId, '@') || preg_match('/^\+[0-9 ()-]{7,}$/D', $userId) === 1) {
            throw new \InvalidArgumentException('The auth_ref subject is an opaque user id, never an email address or phone number.');
        }
        $ref = AuthRef::application($this->applicationId, $userId);
        try {
            $person = $this->directory->findByAuthRef($this->asIntegration(), $ref);
        } catch (SiloKitException $e) {
            if ($e->errorCode !== ErrorCode::ResourceNotFound) {
                throw $e;
            }
            $person = $this->directory->create($this->asIntegration(), $displayName, $ref, self::key('person', $ref));
        }
        if ($person['status'] !== 'active') {
            throw new SiloKitException(ErrorCode::PersonaInvalid, 'This PERSON cannot sign in.');
        }
        $personId = Id::of(IdType::Person, $person['person_id']);
        $personas = array_values(array_filter($this->directory->personas($this->asIntegration(), $personId),
            static fn (array $p): bool => $p['status'] === 'active'));
        $have = array_column($personas, 'role');
        foreach ($this->onboarding as $grant) {
            if (!\in_array($grant['role'], $have, true)) {
                $personas[] = $this->directory->createPersona($this->asIntegration(), $personId, $grant['role'], $grant['attributes'] ?? [],
                    self::key("persona:{$this->siloId}:{$grant['role']}", $ref));
            }
        }

        return new SignedIn($personId, array_map(static fn (array $p): Principal => Principal::persona($personId, Id::of(IdType::Persona, $p['persona_id'])), $personas),
            array_column($personas, 'role'), $method, $person['preferred_locale'] ?? null);
    }

    /**
     * Saves the language a person chose, for example from a language switcher (D50 L2; rule
     * localization.preference): a Hub identity change through the PERSON directory, made by the integration
     * principal on the person's behalf under Policy UPDATE on person, and audited by Core. Null clears it. A
     * locale the Silo does not offer is kept but not used there. Pass the same key to retry the same choice;
     * by default each call is a new change.
     *
     * @return array<string, mixed> the PERSON, contracts identity/person
     */
    public function setPreferredLocale(Id $personId, ?string $locale, ?IdempotencyKey $key = null): array
    {
        return $this->directory->setPreferredLocale($this->asIntegration(), $personId, $locale === null ? null : LocaleRules::canonical($locale),
            $key ?? IdempotencyKey::of('sib-' . bin2hex(random_bytes(16))));
    }

    private function asIntegration(): AuthenticatedRequest
    {
        return new AuthenticatedRequest(Principal::service($this->integration), Id::generate(IdType::Request), Id::generate(IdType::Correlation),
            new SecurityContext(null, null, AuthenticationAssurance::MultiFactor, RiskLevel::Low), $this->siloId);
    }

    /** Derived from the auth_ref, so every retry and every racing first sign-in uses the same key. */
    private static function key(string $purpose, AuthRef $ref): IdempotencyKey
    {
        return IdempotencyKey::of('sib-' . hash('sha256', "{$purpose}\n{$ref->provider}\n{$ref->subject}"));
    }
}
