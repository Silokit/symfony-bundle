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
use SiloKit\Contracts\Identifier\SiloId;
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
    /** @var array<string, Id> Silo id => that Silo's integration service principal */
    private readonly array $integrations;

    /**
     * @param list<array{role: string, attributes?: array<string, string|bool|int>}> $onboarding PERSONAs a user gets in the Silo they sign in to
     * @param string $siloId the default sign-in Silo, when signIn() names none
     * @param array<string, string> $integrationPrincipals other Silos the application signs users in to => the
     *        integration service principal scoped to each (Core scopes a service principal to one Silo)
     */
    public function __construct(
        private readonly PersonDirectory $directory,
        private readonly string $applicationId,
        string $integrationPrincipal,
        private readonly string $siloId,
        private readonly array $onboarding,
        array $integrationPrincipals = [],
    ) {
        $this->integration = Id::of(IdType::ServicePrincipal, $integrationPrincipal); // spn_…, or it fails at boot
        $integrations = [];
        foreach ($integrationPrincipals as $silo => $principal) {
            $integrations[SiloId::of((string) $silo)->value] = Id::of(IdType::ServicePrincipal, (string) $principal);
        }
        $this->integrations = $integrations + [$siloId => $this->integration];
        AuthRef::application($applicationId, 'probe'); // the application id is valid in an auth_ref
    }

    /**
     * @param string $userId the application's stable, opaque user id; never an email address or phone number
     * @param string $displayName used only when the PERSON is created
     * @param string|null $siloId the Silo to sign in to, as the application chooses it (framework-integration
     *        §2.1), for example the user's country Silo; null: the configured one. The PERSON is the Hub's, one
     *        per auth_ref whatever the Silo; PERSONAs and onboarding are per Silo.
     */
    public function signIn(string $userId, string $displayName, ?string $method = null, ?string $siloId = null): SignedIn
    {
        $silo = $this->silo($siloId);
        if (str_contains($userId, '@') || preg_match('/^\+[0-9 ()-]{7,}$/D', $userId) === 1) {
            throw new \InvalidArgumentException('The auth_ref subject is an opaque user id, never an email address or phone number.');
        }
        $ref = AuthRef::application($this->applicationId, $userId);
        try {
            $person = $this->directory->findByAuthRef($this->asIntegration($silo), $ref);
        } catch (SiloKitException $e) {
            if ($e->errorCode !== ErrorCode::ResourceNotFound) {
                throw $e;
            }
            $person = $this->directory->create($this->asIntegration($silo), $displayName, $ref, self::key('person', "{$ref->provider}\n{$ref->subject}"));
        }
        if ($person['status'] !== 'active') {
            throw new SiloKitException(ErrorCode::PersonaInvalid, 'This PERSON cannot sign in.');
        }

        return $this->onboard(Id::of(IdType::Person, $person['person_id']), $silo, "{$ref->provider}\n{$ref->subject}", $method, $person['preferred_locale'] ?? null);
    }

    /**
     * The same hand-off for a PERSON SiloKit itself signed in: module-auth's phone sign-in (D52) found or
     * created the PERSON, so only the PERSONAs remain. The PERSON's preferred locale is read (getPerson), so
     * a language saved earlier applies from sign-in on.
     *
     * @param string|null $siloId as in signIn()
     */
    public function signInPerson(Id $personId, ?string $method = null, ?string $siloId = null): SignedIn
    {
        if ($personId->type !== IdType::Person) {
            throw new \InvalidArgumentException('signInPerson takes a PERSON id.');
        }
        $silo = $this->silo($siloId);

        $person = $this->directory->get($this->asIntegration($silo), $personId);
        if ($person['status'] !== 'active') {
            throw new SiloKitException(ErrorCode::PersonaInvalid, 'This PERSON cannot sign in.');
        }

        return $this->onboard($personId, $silo, "person\n{$personId->value}", $method, $person['preferred_locale'] ?? null);
    }

    /**
     * The integration service principal's request for a Silo, as the application's own SiloKit calls make
     * it (Auth\PhoneSignIn resolves it into a Silo context).
     */
    public function integrationRequest(?string $siloId = null): AuthenticatedRequest
    {
        return $this->asIntegration($this->silo($siloId));
    }

    private function silo(?string $siloId): string
    {
        $silo = $siloId === null ? $this->siloId : SiloId::of($siloId)->value;
        if (!isset($this->integrations[$silo])) {
            throw new \LogicException("No integration principal is configured for {$silo} (silokit.integration_principals).");
        }

        return $silo;
    }

    /** Gives the PERSON the onboarding PERSONAs it lacks in the Silo; keys derive from $seed, so retries create each once. */
    private function onboard(Id $personId, string $silo, string $seed, ?string $method, ?string $locale): SignedIn
    {
        $personas = array_values(array_filter($this->directory->personas($this->asIntegration($silo), $personId),
            static fn (array $p): bool => $p['status'] === 'active'));
        $have = array_column($personas, 'role');
        foreach ($this->onboarding as $grant) {
            if (!\in_array($grant['role'], $have, true)) {
                $personas[] = $this->directory->createPersona($this->asIntegration($silo), $personId, $grant['role'], $grant['attributes'] ?? [],
                    self::key("persona:{$silo}:{$grant['role']}", $seed));
            }
        }

        return new SignedIn($personId, array_map(static fn (array $p): Principal => Principal::persona($personId, Id::of(IdType::Persona, $p['persona_id'])), $personas),
            array_column($personas, 'role'), $method, $locale, $silo);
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

    private function asIntegration(?string $silo = null): AuthenticatedRequest
    {
        $silo ??= $this->siloId;

        return new AuthenticatedRequest(Principal::service($this->integrations[$silo]), Id::generate(IdType::Request), Id::generate(IdType::Correlation),
            new SecurityContext(null, null, AuthenticationAssurance::MultiFactor, RiskLevel::Low), $silo);
    }

    /** Derived from the auth_ref (or the PERSON), so every retry and every racing first sign-in uses the same key. */
    private static function key(string $purpose, string $seed): IdempotencyKey
    {
        return IdempotencyKey::of('sib-' . hash('sha256', "{$purpose}\n{$seed}"));
    }
}
