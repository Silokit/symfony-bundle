<?php

declare(strict_types=1);

namespace SiloKit\Symfony\Localization;

use Symfony\Component\HttpFoundation\Request;

/**
 * Implemented by the application when it wants a person's stored language to count (rule
 * localization.resolve, step 2): the PERSON's `preferred_locale`, which `SignedIn::$preferredLocale` carries
 * from sign-in and `SignInBridge::setPreferredLocale()` saves. Return null for an anonymous request or a
 * person without one. Optional: without it, resolution skips step 2.
 */
interface PreferredLocale
{
    public function preferredLocale(Request $request): ?string;
}
