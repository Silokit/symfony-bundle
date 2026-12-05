<?php

declare(strict_types=1);

namespace SiloKit\Symfony\Localization;

use SiloKit\Contracts\Context\SiloContext;
use SiloKit\Contracts\Error\ContractViolation;
use SiloKit\Localization\Catalogues;
use SiloKit\Localization\IcuTranslator;
use SiloKit\Symfony\Http\SiloContextListener;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Translation\MessageCatalogueInterface;
use Symfony\Component\Translation\TranslatorBagInterface;
use Symfony\Contracts\Translation\LocaleAwareInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Offers SiloKit's catalogues to Symfony's translator (D50 rule 12), so `{{ 'shop.cart'|trans }}` in Twig and
 * `$translator->trans()` keep working. It decorates the framework's `translator`: a key in the default
 * domain whose namespace has a SiloKit catalogue is rendered by module-localization (fallback chain,
 * counted fallbacks, isolated values); everything else goes to the framework's translator unchanged.
 *
 * Parameters may be written Symfony's way (`%name%`, `{name}`) or plainly (`name`); values are strings,
 * integers or ZonedTime, never floats or DateTime. The locale is the one passed, else the request's
 * resolved locale (LocaleListener), else the framework translator's.
 */
final class SiloKitTranslator implements TranslatorInterface, LocaleAwareInterface, TranslatorBagInterface
{
    public function __construct(
        private readonly TranslatorInterface&LocaleAwareInterface&TranslatorBagInterface $inner,
        private readonly IcuTranslator $translator,
        private readonly Catalogues $catalogues,
        private readonly RequestStack $requests,
        private readonly string $default,
    ) {
    }

    /** @param array<array-key, mixed> $parameters */
    public function trans(string $id, array $parameters = [], ?string $domain = null, ?string $locale = null): string
    {
        if (($domain !== null && $domain !== 'messages') || !$this->owns($id)) {
            return $this->inner->trans($id, $parameters, $domain, $locale);
        }
        $params = [];
        foreach ($parameters as $name => $value) {
            $params[trim((string) $name, '%{} ')] = $value;
        }
        $locale = str_replace('_', '-', $locale ?? $this->requestLocale() ?? $this->inner->getLocale());
        $context = $this->requests->getMainRequest()?->attributes->get(SiloContextListener::ATTRIBUTE);

        return $context instanceof SiloContext
            ? $this->translator->text($context, $id, $params, $locale)
            : $this->translator->textWithDefault($this->default, $id, $params, $locale);
    }

    public function setLocale(string $locale): void
    {
        $this->inner->setLocale($locale);
    }

    public function getLocale(): string
    {
        return $this->requestLocale() ?? $this->inner->getLocale();
    }

    public function getCatalogue(?string $locale = null): MessageCatalogueInterface
    {
        return $this->inner->getCatalogue($locale);
    }

    /** @return list<MessageCatalogueInterface> */
    public function getCatalogues(): array
    {
        return $this->inner->getCatalogues();
    }

    private function owns(string $id): bool
    {
        try {
            $this->catalogues->namespaceOf($id);

            return true;
        } catch (ContractViolation) {
            return false;
        }
    }

    private function requestLocale(): ?string
    {
        $resolution = $this->requests->getMainRequest()?->attributes->get(LocaleListener::ATTRIBUTE);

        return \is_array($resolution) && \is_string($resolution['locale'] ?? null) ? $resolution['locale'] : null;
    }
}
