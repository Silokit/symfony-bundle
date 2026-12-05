# Changelog

## Unreleased (0.1.0-dev)

- **Translations (D50 rule 12).** Optional `silokit.localization`:
  - `Localization\LocaleListener` (rule localization.resolve, once per request after the Silo context);
  - `ContentLanguageListener`;
  - `SiloKitTranslator`, which decorates the framework's `translator` so that Twig `trans` reads SiloKit
    catalogues;
  - `PreferredLocale`, for the application to implement;
  - `LocalizationServices`, which connects module-localization to module-configuration's settings;
  - `Locales`, `Translator` and `Formatter` as services.

  `SignInBridge::setPreferredLocale()` and `SignedIn::$preferredLocale` (identity 1.0.0-rc.3). Problem
  responses carry `Content-Language: en`. Contracts pinned at `860f52d`. The test double
  `InMemoryPersonDirectory` gains `setPreferredLocale`. 24 unit tests pass. A mutation pass (25 mutants)
  found two redundant checks, now removed. Not yet run inside a Symfony kernel or against a real Core.

- First version (adoption track T1.1, D38; contract approved D42): `SiloKitBundle` configuration and
  wiring over Core's booted Application; `Auth\SignInBridge`; `Http\SiloContextListener`,
  `CurrentContext`, `RequestPrincipal`, `ProblemDetailsListener`; `Security\SiloKitVoter`,
  `PolicySubject`; `Messenger\MessengerBrokerPublisher`, `SiloKitEventHandler`, `SiloKitEventMessage`.
  Unit-tested with doubles; §7 conformance against a real Core not yet run.
