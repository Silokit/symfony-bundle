<?php

declare(strict_types=1);

namespace SiloKit\Symfony\Http;

use SiloKit\Contracts\Error\ProblemDetails;
use SiloKit\Contracts\Error\SiloKitException;
use SiloKit\Contracts\Identifier\Id;
use SiloKit\Contracts\Identifier\IdType;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;

/**
 * Core's errors as `application/problem+json` with their contract code (framework-integration §4).
 * Only SiloKit errors are answered here; the application's own errors keep its own handling. A denial
 * stays a denial and an unknown outcome stays unknown: the code and its status are never changed, and
 * exception messages are never copied into the answer.
 */
final class ProblemDetailsListener
{
    public function __invoke(ExceptionEvent $event): void
    {
        $error = $event->getThrowable();
        if (!$error instanceof SiloKitException) {
            return;
        }
        $attributes = $event->getRequest()->attributes;
        $requestId = $attributes->get(SiloContextListener::REQUEST_ID);
        $correlationId = $attributes->get(SiloContextListener::CORRELATION_ID);
        $problem = ProblemDetails::for($error,
            $requestId instanceof Id ? $requestId : Id::generate(IdType::Request),
            $correlationId instanceof Id ? $correlationId : Id::generate(IdType::Correlation));
        // Core's titles are English until its errors have catalogues (rule localization.errors): say so.
        $event->setResponse(new JsonResponse($problem, $problem['status'], ['Content-Type' => ProblemDetails::CONTENT_TYPE, 'Content-Language' => 'en']));
    }
}
