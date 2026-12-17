<?php

declare(strict_types=1);

namespace SiloKit\Symfony\Tests\Doubles;

use SiloKit\Contracts\Authentication\PhoneAuthentication;
use SiloKit\Contracts\Context\SiloContext;
use SiloKit\Contracts\Error\ErrorCode;
use SiloKit\Contracts\Error\SiloKitException;
use SiloKit\Contracts\Identifier\Id;
use SiloKit\Contracts\Idempotency\IdempotencyKey;

/** Records calls; signs in one fixed PERSON; access tokens are "ok:<status>" or anything else (refused). */
final class FakePhoneAuthentication implements PhoneAuthentication
{
    /** @var list<array{string, SiloContext, mixed}> */
    public array $calls = [];
    public string $personId;
    public string $status = 'active';

    public function __construct()
    {
        $this->personId = Id::generate(\SiloKit\Contracts\Identifier\IdType::Person)->value;
    }

    public function issueChallenge(SiloContext $caller, array $request, IdempotencyKey $key): array
    {
        $this->calls[] = ['issueChallenge', $caller, $request];

        return ['challenge_id' => 'chl_01J00000000000000000000001', 'status' => 'issued'];
    }

    public function challenge(SiloContext $caller, string $challengeId): array
    {
        return [];
    }

    public function verify(SiloContext $caller, string $challengeId, string $code): array
    {
        $this->calls[] = ['verify', $caller, [$challengeId, $code]];
        if ($code !== '4821') {
            throw new SiloKitException(ErrorCode::Unauthenticated, 'Wrong code.');
        }

        return ['grant' => 'grt_x', 'purpose' => 'sign_in'];
    }

    public function consume(SiloContext $caller, string $grant, string $purpose, array $binding): array
    {
        $this->calls[] = ['consume', $caller, [$grant, $purpose, $binding]];

        return ['purpose' => $purpose, 'binding_digest' => 'sha256:' . str_repeat('b', 64), 'consumed_at' => '2026-12-11T10:06:00Z'];
    }

    public function startSession(SiloContext $caller, array $request): array
    {
        $this->calls[] = ['startSession', $caller, $request];

        return ['first_sign_in' => true, 'session' => ['session_id' => 'ses_01J00000000000000000000001', 'person_id' => $this->personId, 'status' => $this->status],
            'tokens' => ['access' => ['token' => "ok:{$this->status}"], 'refresh' => ['token' => 'rft_secret']]];
    }

    public function startSessionByAssertion(SiloContext $caller, array $request): array
    {
        $this->calls[] = ['startSessionByAssertion', $caller, $request];

        return ['first_sign_in' => false, 'session' => ['session_id' => 'ses_01J00000000000000000000002', 'person_id' => $this->personId, 'status' => $this->status],
            'tokens' => ['access' => ['token' => "ok:{$this->status}"], 'refresh' => ['token' => 'rft_secret']]];
    }

    public function refresh(SiloContext $caller, string $refreshToken): array
    {
        $this->calls[] = ['refresh', $caller, $refreshToken];

        return ['access' => ['token' => 'ok:active'], 'refresh' => ['token' => 'rft_next']];
    }

    public function revoke(SiloContext $caller, string $sessionId, string $reason): array
    {
        $this->calls[] = ['revoke', $caller, [$sessionId, $reason]];

        return [];
    }

    public function answer(SiloContext $caller, string $sessionId, bool $wasMe, string $answeredFromSessionId): array
    {
        return [];
    }

    public function sessions(SiloContext $caller, Id $personId): array
    {
        return [];
    }

    public function devices(SiloContext $caller, Id $personId): array
    {
        return [];
    }

    public ?array $recoveryEmail = null;

    public function setRecoveryEmail(SiloContext $caller, string $grant, string $sessionId, ?string $stepUpGrant = null): array
    {
        $this->calls[] = ['setRecoveryEmail', $caller, [$grant, $sessionId, $stepUpGrant]];

        return ['masked_email' => 't***@e***.com', 'email_fingerprint' => str_repeat('a', 64), 'verified_at' => '2026-12-11T10:00:00Z'];
    }

    public function recoveryEmail(SiloContext $caller, Id $personId): array
    {
        $this->calls[] = ['recoveryEmail', $caller, [$personId->value]];

        return $this->recoveryEmail ?? throw new SiloKitException(ErrorCode::ResourceNotFound, 'none');
    }

    public function removeRecoveryEmail(SiloContext $caller, string $grant, string $sessionId): array
    {
        $this->calls[] = ['removeRecoveryEmail', $caller, [$grant, $sessionId]];

        return ['removed_at' => '2026-12-11T10:05:00Z'];
    }

    public ?string $matched = null;

    public function matchPhone(SiloContext $caller, array $request): array
    {
        $this->calls[] = ['matchPhone', $caller, $request];

        return ['matched_person_id' => $this->matched];
    }

    public function startRecovery(SiloContext $caller, array $request, IdempotencyKey $key): array
    {
        return [];
    }

    public function recovery(SiloContext $caller, string $recoveryId): array
    {
        return [];
    }

    public function proveRecoveryEmail(SiloContext $caller, string $recoveryId, string $grant): array
    {
        return [];
    }

    public function recordRecoveryProof(SiloContext $caller, string $recoveryId, bool $accepted, string $proofKind): array
    {
        return [];
    }

    public function decideRecovery(SiloContext $caller, string $recoveryId, string $decision, string $reason): array
    {
        return [];
    }

    public function completeRecovery(SiloContext $caller, string $recoveryId, string $grant): array
    {
        return [];
    }

    public function verifyAccess(string $accessToken, string $audience): array
    {
        if (!str_starts_with($accessToken, 'ok:') || $audience !== 'client') {
            throw new SiloKitException(ErrorCode::Unauthenticated, 'Not a valid access token.');
        }

        return ['sub' => $this->personId, 'aud' => $audience, 'sst' => substr($accessToken, 3)];
    }
}
