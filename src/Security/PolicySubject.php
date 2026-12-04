<?php

declare(strict_types=1);

namespace SiloKit\Symfony\Security;

/** The resource a SiloKit vote is about: its id, the attributes Policy conditions read, and whether the action is sensitive (audited when allowed). */
final class PolicySubject
{
    /** @param array<string, scalar|null> $attributes */
    public function __construct(
        public readonly ?string $resourceId = null,
        public readonly array $attributes = [],
        public readonly bool $sensitive = false,
    ) {
    }
}
