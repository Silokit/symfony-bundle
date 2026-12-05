<?php

declare(strict_types=1);

namespace SiloKit\Symfony\Localization;

use SiloKit\Contracts\Configuration\Settings;
use SiloKit\Contracts\Localization\Formatter;
use SiloKit\Contracts\Localization\Locales;
use SiloKit\Core\Boot\Application;
use SiloKit\Localization\Catalogues;
use SiloKit\Localization\IcuTranslator;
use SiloKit\Localization\LocalizationModule;

/**
 * Container factories connecting module-localization to module-configuration's settings. Services gives a
 * module no way to reach another module's extension, so until Core does, this integration connects them
 * (as module-localization's README describes).
 */
final class LocalizationServices
{
    public static function module(Application $app, string $siloId): LocalizationModule
    {
        $ext = $app->facade($siloId)->extension('localization');

        return $ext instanceof LocalizationModule ? $ext : throw new \LogicException('The localization extension is not module-localization.');
    }

    public static function settings(Application $app, string $siloId): Settings
    {
        $ext = $app->facade($siloId)->extension('configuration');
        $settings = property_exists($ext, 'settings') ? $ext->settings : null;

        return $settings instanceof Settings ? $settings : throw new \LogicException('module-configuration is needed for the locale settings.');
    }

    public static function locales(LocalizationModule $module, Settings $settings): Locales
    {
        return $module->locales($settings);
    }

    public static function formatter(LocalizationModule $module): Formatter
    {
        return $module->formatter;
    }

    public static function catalogues(LocalizationModule $module): Catalogues
    {
        return $module->catalogues;
    }

    public static function translator(LocalizationModule $module, Locales $locales): IcuTranslator
    {
        $translator = $module->translator($locales);

        return $translator instanceof IcuTranslator ? $translator : throw new \LogicException('module-localization returned another translator.');
    }
}
