<?php

declare(strict_types=1);

namespace SiloKit\Symfony\Auth;

use SiloKit\Contracts\Context\Principal;
use SiloKit\Contracts\Identifier\Id;

/** The PERSON a sign-in resolved to, and the PERSONAs (principals) the user may act as in the configured Silo. */
final class SignedIn
{
    /**
     * @param list<Principal> $principals
     * @param list<string> $roles the role of each principal, same order
     */
    public function __construct(
        public readonly Id $personId,
        public readonly array $principals,
        public readonly array $roles,
        public readonly ?string $method = null,
        /** The PERSON's preferred locale (identity 1.0.0-rc.3), for the application's Localization\PreferredLocale. */
        public readonly ?string $preferredLocale = null,
    ) {
    }

    public function as(string $role): ?Principal
    {
        $i = array_search($role, $this->roles, true);

        return $i === false ? null : $this->principals[$i];
    }
}
