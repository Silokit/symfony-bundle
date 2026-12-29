<?php

declare(strict_types=1);

namespace SiloKit\Symfony\Tests\Doubles;

use SiloKit\Contracts\Authentication\AgentClientStatus;
use SiloKit\Contracts\Authentication\AgentDelegations;
use SiloKit\Contracts\Authentication\DelegationRevokeReason;
use SiloKit\Contracts\Authentication\DelegationScope;
use SiloKit\Contracts\Context\SiloContext;
use SiloKit\Contracts\Error\ErrorCode;
use SiloKit\Contracts\Error\SiloKitException;
use SiloKit\Contracts\Identifier\Id;
use SiloKit\Contracts\Policy\PolicyDelegation;

/** module-auth's AgentDelegations as the bundle sees it: records each call and its caller. */
final class FakeAgentDelegations implements AgentDelegations
{
    public const CLIENT = 'agc_01JX0000000000000000000001';
    public const DELEGATION = 'dlg_01JX0000000000000000000001';
    public const PERSON = 'per_01JX0000000000000000000001';

    /** @var list<array{0: string, 1: SiloContext, 2: mixed}> */
    public array $calls = [];
    public string $status = 'unverified';
    public ?ErrorCode $refuse = null;

    private static function scp(): string
    {
        return rtrim(strtr(base64_encode(json_encode(['aud' => 'agent', 'scp' => ['shop:orders.read']])), '+/', '-_'), '=');
    }

    public static function accessToken(): string
    {
        return 'eyJhbGciOiJIUzI1NiJ9.' . self::scp() . '.sig';
    }

    public function scopes(): array
    {
        return [new DelegationScope('shop:orders.read', 'See your orders', [['action' => 'READ', 'resource_type' => 'order']]),
            new DelegationScope('shop:orders.write', 'Order for you to pay', [['action' => 'CREATE', 'resource_type' => 'order']])];
    }

    public function maxDays(): int
    {
        return 30;
    }

    public function registerClient(SiloContext $caller, array $request): array
    {
        $this->calls[] = ['registerClient', $caller, $request];

        return $this->clientDoc() + ['client_name' => $request['client_name']];
    }

    public function client(SiloContext $caller, Id $agentClientId): array
    {
        $this->calls[] = ['client', $caller, $agentClientId->value];
        if ($agentClientId->value !== self::CLIENT) {
            throw new SiloKitException(ErrorCode::ResourceNotFound, 'No such agent.');
        }

        return $this->clientDoc();
    }

    public function setClientStatus(SiloContext $admin, Id $agentClientId, AgentClientStatus $status, ?string $reason): array
    {
        throw new \LogicException('not used by the bundle');
    }

    public function clients(SiloContext $admin, ?AgentClientStatus $status = null, int $limit = 100): array
    {
        throw new \LogicException('not used by the bundle');
    }

    public function authorize(SiloContext $person, array $request, \DateTimeImmutable $expiresAt): array
    {
        $this->calls[] = ['authorize', $person, [$request, $expiresAt]];

        return ['code' => 'acd_' . str_repeat('c', 43), 'delegation' => ['delegation_id' => self::DELEGATION]];
    }

    public function exchange(SiloContext $integration, string $code, string $verifier, Id $agentClientId, string $redirectUri): array
    {
        $this->calls[] = ['exchange', $integration, [$code, $verifier, $agentClientId->value, $redirectUri]];
        if ($this->refuse !== null) {
            throw new SiloKitException($this->refuse, 'refused');
        }

        return $this->pair();
    }

    public function refresh(SiloContext $integration, string $refreshToken): array
    {
        $this->calls[] = ['refresh', $integration, $refreshToken];

        return $this->pair();
    }

    public function verifyAgentAccess(SiloContext $integration, string $accessToken): array
    {
        $this->calls[] = ['verifyAgentAccess', $integration, $accessToken];
        if ($this->refuse !== null) {
            throw new SiloKitException($this->refuse, 'refused');
        }

        return ['claims' => ['sub' => self::PERSON, 'aud' => 'agent', 'scp' => ['shop:orders.read']],
            'delegation' => new PolicyDelegation(Id::of(\SiloKit\Contracts\Identifier\IdType::AgentClient, self::CLIENT),
                Id::of(\SiloKit\Contracts\Identifier\IdType::Delegation, self::DELEGATION), AgentClientStatus::from($this->status),
                ['shop:orders.read'], [['action' => 'READ', 'resource_type' => 'order']])];
    }

    public function delegations(SiloContext $caller, Id $personId): array
    {
        return [];
    }

    public function revoke(SiloContext $caller, Id $delegationId, DelegationRevokeReason $reason): array
    {
        throw new \LogicException('not used by the bundle');
    }

    /** @return array<string, mixed> */
    private function clientDoc(): array
    {
        return ['agent_client_id' => self::CLIENT, 'client_name' => 'Helper', 'client_uri' => null, 'redirect_uris' => ['https://agent.example/cb'],
            'status' => $this->status, 'registered_at' => '2026-12-29T10:00:00Z', 'status_changed_at' => '2026-12-29T10:00:00Z', 'blocked_reason' => null];
    }

    /** @return array<string, mixed> */
    private function pair(): array
    {
        return ['session_id' => 'ses_01JX0000000000000000000001', 'session_status' => 'active',
            'access' => ['token' => self::accessToken(), 'expires_at' => gmdate('Y-m-d\TH:i:s\Z', time() + 900)],
            'refresh' => ['token' => 'rft_' . str_repeat('r', 43), 'expires_at' => '2027-01-28T10:00:00Z']];
    }
}
