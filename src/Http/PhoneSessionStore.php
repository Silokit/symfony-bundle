<?php

declare(strict_types=1);

namespace SiloKit\Symfony\Http;

use SiloKit\Symfony\Auth\PhoneSession;
use Symfony\Component\HttpFoundation\Session\SessionInterface;

/**
 * Keeps a web sign-in's tokens in the server-side Symfony session, never in a cookie the browser can read,
 * for AccessTokenPrincipal. The session id is migrated on sign-in and sign-out (no fixation).
 */
final class PhoneSessionStore
{
    public const KEY = '_silokit_phone';

    /** Remembers the sign-in, acting as the PERSONA with $role (null: the first one the person has). */
    public static function store(SessionInterface $session, PhoneSession $signIn, ?string $role = null): void
    {
        $principal = $role === null ? ($signIn->signedIn->principals[0] ?? null) : $signIn->signedIn->as($role);
        $session->migrate(true);
        $session->set(self::KEY, [
            'session_id' => $signIn->sessionId(),
            'access' => $signIn->accessToken,
            'refresh' => $signIn->refreshToken,
            'persona' => $principal?->personaId?->value,
            'person' => $signIn->signedIn->personId->value,
            'silo' => $signIn->signedIn->siloId,
            'roles' => $signIn->signedIn->roles,
            'personas' => array_map(static fn ($p): string => $p->personaId->value, $signIn->signedIn->principals),
        ]);
    }

    /** Acts as another of the person's PERSONAs (switching persona changes the menu, not the account). */
    public static function actAs(SessionInterface $session, string $role): bool
    {
        $s = self::read($session);
        $i = $s === null ? false : array_search($role, $s['roles'], true);
        if ($i === false) {
            return false;
        }
        $s['persona'] = $s['personas'][$i];
        $session->set(self::KEY, $s);

        return true;
    }

    /** @param array<string, mixed> $tokens contracts authentication/token-pair, from PhoneSignIn::refresh */
    public static function rotate(SessionInterface $session, #[\SensitiveParameter] array $tokens): void
    {
        $s = self::read($session) ?? throw new \LogicException('No phone sign-in to rotate.');
        $session->set(self::KEY, ['access' => $tokens['access']['token'], 'refresh' => $tokens['refresh']['token']] + $s);
    }

    /** @return array{session_id: string, access: string, refresh: string, persona: ?string, person: string, silo: ?string, roles: list<string>, personas: list<string>}|null */
    public static function read(SessionInterface $session): ?array
    {
        $s = $session->get(self::KEY);

        return \is_array($s) && isset($s['access'], $s['refresh'], $s['session_id']) ? $s : null;
    }

    public static function forget(SessionInterface $session): void
    {
        $session->remove(self::KEY);
        $session->migrate(true);
    }
}
