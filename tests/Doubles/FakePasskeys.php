<?php

declare(strict_types=1);

namespace SiloKit\Symfony\Tests\Doubles;

use SiloKit\Contracts\Authentication\Passkeys;
use SiloKit\Contracts\Context\SiloContext;
use SiloKit\Contracts\Identifier\Id;

/** Records each call and what it was asked; answers with the shape module-auth gives. */
final class FakePasskeys implements Passkeys
{
    /** @var list<array{string, SiloContext, mixed}> */
    public array $calls = [];

    public function issueEnrollment(SiloContext $caller, Id $personId, string $reason): array
    {
        $this->calls[] = ['issueEnrollment', $caller, [$personId->value, $reason]];

        return ['enrollment' => 'pke_' . str_repeat('e', 43), 'person_id' => $personId->value, 'expires_at' => '2026-12-18T10:00:00Z'];
    }

    public function beginRegistration(SiloContext $caller, string $sessionId): array
    {
        $this->calls[] = ['beginRegistration', $caller, $sessionId];

        return ['challenge_id' => 'pkc_01J00000000000000000000001', 'expires_at' => '2026-12-17T10:05:00Z', 'public_key' => ['challenge' => 'abc']];
    }

    public function finishRegistration(SiloContext $caller, array $request): array
    {
        $this->calls[] = ['finishRegistration', $caller, $request];

        return ['passkey_id' => 'pky_01J00000000000000000000001', 'status' => 'active'];
    }

    public function beginAssertion(SiloContext $caller, array $request): array
    {
        $this->calls[] = ['beginAssertion', $caller, $request];

        return ['challenge_id' => 'pkc_01J00000000000000000000002', 'expires_at' => '2026-12-17T10:05:00Z', 'public_key' => ['challenge' => 'def']];
    }

    public function finishAssertion(SiloContext $caller, array $request): array
    {
        $this->calls[] = ['finishAssertion', $caller, $request];

        return ['grant' => 'pkg_' . str_repeat('g', 43), 'passkey_id' => 'pky_01J00000000000000000000001', 'purpose' => 'sign_in',
            'binding_digest' => 'sha256:' . str_repeat('b', 64), 'expires_at' => '2026-12-17T10:02:00Z'];
    }

    public function passkeys(SiloContext $caller, Id $personId): array
    {
        $this->calls[] = ['passkeys', $caller, $personId->value];

        return [];
    }

    public function revokeOwn(SiloContext $caller, string $sessionId, string $passkeyId, string $passkeyGrant): array
    {
        $this->calls[] = ['revokeOwn', $caller, [$sessionId, $passkeyId, $passkeyGrant]];

        return ['passkey_id' => $passkeyId, 'status' => 'revoked'];
    }

    public function revokePasskey(SiloContext $caller, string $passkeyId, string $reason): array
    {
        $this->calls[] = ['revokePasskey', $caller, [$passkeyId, $reason]];

        return ['passkey_id' => $passkeyId, 'status' => 'revoked'];
    }
}
