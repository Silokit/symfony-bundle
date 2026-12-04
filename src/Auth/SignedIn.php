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
    ) {
    }

    public function as(string $role): ?Principal
    {
        $i = array_search($role, $this->roles, true);

        return $i === false ? null : $this->principals[$i];
    }
}
