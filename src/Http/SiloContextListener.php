<?php

declare(strict_types=1);

namespace SiloKit\Symfony\Http;

use SiloKit\Contracts\Context\AuthenticatedRequest;
use SiloKit\Contracts\Context\SiloResolver;
use SiloKit\Contracts\Identifier\Id;
use SiloKit\Contracts\Identifier\IdType;
use Symfony\Component\HttpKernel\Event\RequestEvent;

/**
 * Silo context per request (framework-integration §2). After the application's firewall, the
 * authenticated principal and the requested Silo (the header, else the application's RequestSilo, else the
 * configured default) go to Core's
 * resolver as a request, never as proof. The resulting SiloContext lives in this request's attributes
 * only: never in the session, never shared. A resolution failure ends the request with Core's error;
 * it is never retried under another Silo.
 */
final class SiloContextListener
{
    public const ATTRIBUTE = '_silokit_context';
    public const REQUEST_ID = '_silokit_request_id';
    public const CORRELATION_ID = '_silokit_correlation_id';

    public function __construct(
        private readonly SiloResolver $resolver,
        private readonly RequestPrincipal $principals,
        private readonly ?string $defaultSiloId,
        private readonly string $siloHeader = 'X-Silo-Id',
        private readonly ?RequestSilo $silos = null,
    ) {
    }

    public function __invoke(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return; // sub-requests share the main request's context through its attributes
        }
        $request = $event->getRequest();
        $request->attributes->remove(self::ATTRIBUTE); // never trust a value set before resolution
        $requestId = self::id(IdType::Request, $request->headers->get('X-Request-Id'));
        $correlationId = self::id(IdType::Correlation, $request->headers->get('X-Correlation-Id'));
        $request->attributes->set(self::REQUEST_ID, $requestId);
        $request->attributes->set(self::CORRELATION_ID, $correlationId);

        $who = $this->principals->principal($request);
        if ($who === null) {
            return;
        }
        $silo = $request->headers->get($this->siloHeader) ?? $this->silos?->siloId($request) ?? $this->defaultSiloId;
        $context = $this->resolver->resolve(new AuthenticatedRequest($who[0], $requestId, $correlationId, $who[1], $silo, null, $who[2] ?? null)); // D73: an agent's delegation
        $request->attributes->set(self::ATTRIBUTE, $context);
    }

    /** A well-formed id from the client is kept for tracing; anything else gets a fresh one. */
    private static function id(IdType $type, ?string $given): Id
    {
        if ($given !== null && preg_match('/^' . preg_quote($type->prefix(), '/') . '[0-9A-HJKMNP-TV-Z]{26}$/D', $given) === 1) {
            return Id::of($type, $given);
        }

        return Id::generate($type);
    }
}
