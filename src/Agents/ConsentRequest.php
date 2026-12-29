<?php

declare(strict_types=1);

namespace SiloKit\Symfony\Agents;

use SiloKit\Contracts\Authentication\DelegationScope;

/**
 * An agent's authorization request, checked (D73 AG2): what the application's own consent page shows the signed-in
 * person, and what AgentAuthorization::grant() or deny() takes back. Build it only with AgentAuthorization::consentRequest().
 */
final class ConsentRequest
{
    /**
     * @param array<string, mixed> $client contracts authentication/agent-client
     * @param list<DelegationScope> $scopes the scopes asked for, with their consent sentences
     * @param array<string, mixed> $request contracts authentication/authorization-request
     */
    public function __construct(
        public readonly array $client,
        public readonly array $scopes,
        public readonly string $redirectUri,
        public readonly string $state,
        /** The longest the person may allow, in days (auth.agents.max_days). */
        public readonly int $maxDays,
        public readonly array $request,
    ) {
    }

    /** The consent page says so while the Admin has not checked the agent (AG1). */
    public function verified(): bool
    {
        return $this->client['status'] === 'verified';
    }
}
