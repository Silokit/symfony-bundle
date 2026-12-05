<?php

declare(strict_types=1);

namespace SiloKit\Symfony\Localization;

use SiloKit\Contracts\Context\SiloContext;
use SiloKit\Contracts\Localization\LocaleRules;
use SiloKit\Contracts\Localization\Locales;
use SiloKit\Symfony\Http\SiloContextListener;
use Symfony\Component\HttpKernel\Event\RequestEvent;

/**
 * Resolves a request's locale once (D50 L3; rule localization.resolve), after its Silo context:
 *   1. an explicit choice: the query parameter (default `lang`), else the cookie (default `locale`);
 *   2. the PERSON's preference, from the application's PreferredLocale;
 *   3. `Accept-Language`;
 *   4. the default.
 * With a Silo context, the Silo's supported locales and default apply (module-configuration settings, which
 * a Silo may override). Without one (a public page, the sign-in screen), the application layer's, as
 * configured here. A candidate that is malformed or not offered is skipped; nothing comes from country, IP
 * or currency. The result belongs to this request only: it is set on the request (`getLocale()`, as the
 * canonical tag) and in the attribute ATTRIBUTE, and grants nothing.
 */
final class LocaleListener
{
    public const ATTRIBUTE = '_silokit_locale';

    /** @param list<string> $supported the application layer's supported locales */
    public function __construct(
        private readonly Locales $locales,
        private readonly ?PreferredLocale $preferences,
        private readonly string $default,
        private readonly array $supported,
        private readonly string $queryParameter = 'lang',
        private readonly string $cookie = 'locale',
    ) {
        LocaleRules::checkSupported($default, $supported); // a bad configuration fails at boot
    }

    public function __invoke(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return; // sub-requests share the main request's locale through its attributes
        }
        $request = $event->getRequest();
        $query = $request->query->all()[$this->queryParameter] ?? null;
        $cookie = $request->cookies->all()[$this->cookie] ?? null;
        $explicit = \is_string($query) ? $query : (\is_string($cookie) ? $cookie : null);
        $preference = $this->preferences?->preferredLocale($request);
        $accept = $request->headers->get('Accept-Language');
        $context = $request->attributes->get(SiloContextListener::ATTRIBUTE);

        $resolution = $context instanceof SiloContext
            ? $this->locales->resolve($context, $explicit, $preference, $accept)
            : LocaleRules::resolve($explicit, $preference, $accept, $this->default, $this->supported);
        $request->attributes->set(self::ATTRIBUTE, $resolution); // replaces any value set before resolution
        $request->setLocale($resolution['locale']);
    }
}
