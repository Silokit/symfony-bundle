<?php

declare(strict_types=1);

namespace SiloKit\Symfony\Localization;

use Symfony\Component\HttpKernel\Event\ResponseEvent;

/**
 * Tells clients and caches which language a response is in (rule localization.errors: `Content-Language`):
 * the request's resolved locale, unless the response already says (a problem response states the language
 * its title and detail are really in). `Vary: Accept-Language`, since the header can change the answer.
 */
final class ContentLanguageListener
{
    public function __invoke(ResponseEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }
        $resolution = $event->getRequest()->attributes->get(LocaleListener::ATTRIBUTE);
        if (!\is_array($resolution)) { // only LocaleListener sets it
            return;
        }
        $response = $event->getResponse();
        if (!$response->headers->has('Content-Language')) {
            $response->headers->set('Content-Language', $resolution['locale']);
        }
        $response->setVary('Accept-Language', false);
    }
}
