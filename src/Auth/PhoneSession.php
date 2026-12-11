<?php

declare(strict_types=1);

namespace SiloKit\Symfony\Auth;

/**
 * A phone sign-in's outcome: the session, its tokens and the PERSONAs. A `pending` session is held until the
 * person answers "was it you?" from another trusted session: its access token authenticates nothing yet.
 * The tokens are secrets: keep them server-side (the Symfony session) or in the app's secure storage.
 */
final class PhoneSession
{
    /** @param array<string, mixed> $session contracts authentication/session */
    private function __construct(
        public readonly array $session,
        #[\SensitiveParameter] public readonly string $accessToken,
        #[\SensitiveParameter] public readonly string $refreshToken,
        public readonly bool $firstSignIn,
        public readonly SignedIn $signedIn,
    ) {
    }

    /** @param array<string, mixed> $signIn contracts authentication/sign-in */
    public static function from(#[\SensitiveParameter] array $signIn, SignedIn $signedIn): self
    {
        return new self($signIn['session'], $signIn['tokens']['access']['token'], $signIn['tokens']['refresh']['token'],
            (bool) $signIn['first_sign_in'], $signedIn);
    }

    public function sessionId(): string
    {
        return $this->session['session_id'];
    }

    public function isHeld(): bool
    {
        return $this->session['status'] !== 'active';
    }

    /** @return array<string, never> tokens stay out of dumps */
    public function __debugInfo(): array
    {
        return [];
    }
}
