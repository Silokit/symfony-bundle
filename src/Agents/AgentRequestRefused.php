<?php

declare(strict_types=1);

namespace SiloKit\Symfony\Agents;

/**
 * An authorization request the consent page must not show (RFC 6749 §4.1.2.1). With a redirect URL, send the person
 * back to the agent with the error; without one (an unknown agent, or a redirect it never registered), show the
 * error on the application's own page and never redirect.
 */
final class AgentRequestRefused extends \RuntimeException
{
    public function __construct(public readonly string $error, string $description, public readonly ?string $redirectUrl = null)
    {
        parent::__construct($description);
    }
}
