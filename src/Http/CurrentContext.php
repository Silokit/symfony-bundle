<?php

declare(strict_types=1);

namespace SiloKit\Symfony\Http;

use SiloKit\Contracts\Context\SiloContext;
use SiloKit\Contracts\Error\ErrorCode;
use SiloKit\Contracts\Error\SiloKitException;
use Symfony\Component\HttpFoundation\RequestStack;

/** The resolved SiloContext of the current request. Business code asks for it; it never builds one. */
final class CurrentContext
{
    public function __construct(private readonly RequestStack $requests)
    {
    }

    /** @throws SiloKitException SILO_CONTEXT_UNVERIFIED when this request has none (anonymous, or not resolved) */
    public function get(): SiloContext
    {
        $context = $this->requests->getMainRequest()?->attributes->get(SiloContextListener::ATTRIBUTE);

        return $context instanceof SiloContext ? $context
            : throw new SiloKitException(ErrorCode::SiloContextUnverified, 'This request has no verified Silo context.');
    }

    public function has(): bool
    {
        return $this->requests->getMainRequest()?->attributes->get(SiloContextListener::ATTRIBUTE) instanceof SiloContext;
    }
}
