<?php

declare(strict_types=1);

namespace SiloKit\Symfony\Tests\Doubles;

use SiloKit\Contracts\Context\AuthenticatedRequest;
use SiloKit\Contracts\Error\ContractViolation;
use SiloKit\Contracts\Error\ErrorCode;
use SiloKit\Contracts\Error\SiloKitException;
use SiloKit\Contracts\Identifier\Id;
use SiloKit\Contracts\Identifier\IdType;
use SiloKit\Contracts\Idempotency\IdempotencyKey;
use SiloKit\Contracts\Identity\AuthRef;
use SiloKit\Contracts\Identity\PersonDirectory;

/** Tests only: the directory's observable rules (exact lookup, one PERSON per auth_ref, key replay). */
final class InMemoryPersonDirectory implements PersonDirectory
{
    /** @var array<string, array<string, mixed>> */
    public array $persons = [];
    /** @var array<string, string> provider|subject => person id */
    public array $refs = [];
    /** @var list<array<string, mixed>> */
    public array $personas = [];
    /** @var array<string, array<string, mixed>> key => result */
    private array $replays = [];
    /** @var list<string> the principal kind of each call */
    public array $callers = [];
    /** @var list<string> the service principal of each persona call */
    public array $servicePrincipals = [];

    public function findByAuthRef(AuthenticatedRequest $caller, AuthRef $ref): array
    {
        $this->callers[] = $caller->principal->isService() ? 'service' : 'user';
        $id = $this->refs["{$ref->provider}|{$ref->subject}"] ?? throw new SiloKitException(ErrorCode::ResourceNotFound, 'none');

        return $this->persons[$id];
    }

    public function get(AuthenticatedRequest $caller, Id $personId): array
    {
        $this->callers[] = $caller->principal->isService() ? 'service' : 'user';

        return $this->persons[$personId->value] ?? throw new SiloKitException(ErrorCode::ResourceNotFound, 'none');
    }

    public function create(AuthenticatedRequest $caller, string $displayName, AuthRef $ref, IdempotencyKey $key): array
    {
        $this->callers[] = $caller->principal->isService() ? 'service' : 'user';

        return $this->replays['create' . $key->value] ??= (function () use ($ref, $displayName): array {
            if (isset($this->refs["{$ref->provider}|{$ref->subject}"])) {
                throw ContractViolation::validation('taken');
            }
            $id = Id::generate(IdType::Person)->value;
            $this->refs["{$ref->provider}|{$ref->subject}"] = $id;

            return $this->persons[$id] = ['person_id' => $id, 'status' => 'active', 'display_name' => $displayName, 'auth_refs' => [$ref->toContract()]];
        })();
    }

    public function linkAuthRef(AuthenticatedRequest $caller, Id $personId, AuthRef $ref, string $reason, IdempotencyKey $key): array
    {
        throw new \LogicException('not used');
    }

    public function createPersona(AuthenticatedRequest $caller, Id $personId, string $role, array $attributes, IdempotencyKey $key): array
    {
        $this->callers[] = $caller->principal->isService() ? 'service' : 'user';
        $this->servicePrincipals[] = (string) $caller->principal->servicePrincipalId?->value;

        return $this->replays['persona' . $key->value] ??= $this->personas[] = ['persona_id' => Id::generate(IdType::Persona)->value,
            'person_id' => $personId->value, 'silo_id' => $caller->requestedSiloId, 'role' => $role, 'attributes' => (object) $attributes, 'status' => 'active'];
    }

    public function personas(AuthenticatedRequest $caller, Id $personId): array
    {
        $this->callers[] = $caller->principal->isService() ? 'service' : 'user';

        return array_values(array_filter($this->personas, static fn (array $p): bool => $p['person_id'] === $personId->value && $p['silo_id'] === $caller->requestedSiloId));
    }

    public function setPreferredLocale(AuthenticatedRequest $caller, Id $personId, ?string $locale, IdempotencyKey $key): array
    {
        $this->callers[] = $caller->principal->isService() ? 'service' : 'user';

        return $this->replays['locale' . $key->value] ??= (function () use ($personId, $locale): array {
            $person = $this->persons[$personId->value] ?? throw new SiloKitException(ErrorCode::ResourceNotFound, 'none');
            if ($locale === null) {
                unset($person['preferred_locale']);
            } else {
                $person['preferred_locale'] = $locale;
            }

            return $this->persons[$personId->value] = $person;
        })();
    }

    public function orderErasure(AuthenticatedRequest $caller, Id $personId, string $retentionPlanRef, string $reason, IdempotencyKey $key): array
    {
        throw new \LogicException('not used');
    }

    public function erasure(AuthenticatedRequest $caller, Id $personId): array
    {
        throw new \LogicException('not used');
    }

    public function placeLegalHold(AuthenticatedRequest $caller, Id $personId, string $holdRef, string $reason): array
    {
        throw new \LogicException('not used');
    }

    public function releaseLegalHold(AuthenticatedRequest $caller, Id $personId, string $holdRef, string $reason): array
    {
        throw new \LogicException('not used');
    }
}
