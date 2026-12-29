# Changelog

## Unreleased (0.1.0-dev)

- **`McpServer` is no longer lazy.** It is final, so Symfony cannot proxy it and the container failed to compile
  (`lint:container`) with `silokit.agents.mcp` on; only `Mcp\McpController`, routed at the endpoint, builds it.

- **The agents' issuer and resource can come from the environment (D73, settled while building).** `silokit.agents.issuer`
  and `resource` accept `%env()%`, so each deployment sets its own origin; `Agents\AgentOrigins` checks those values when
  a service first uses them (literal values still fail the build). Both are https, or http on a loopback host
  (localhost, 127.0.0.1, [::1]) for development, which no outside agent can reach. The MCP server's RFC 9728 metadata
  URL is made from the issuer at runtime. 56/56 (the 7 localization tests need intl).

- **The MCP endpoint (D73 MC2).** `silokit.agents.mcp`: silokit/mcp's `McpServer` (lazy, with module-auth's declared
  scopes, Core's audit writer and the RFC 9728 metadata URL) behind the invokable `Mcp\McpController`; services
  implementing `SiloKit\Mcp\McpTool` are its tools. `silokit/mcp` is suggested, and required for development. 52/52.

- **Agents acting for a person (D73 AG1–AG3, AG6).** `silokit.agents` (needs `phone_sign_in`, an https `issuer`):
  module-auth's `AgentDelegations` (lazy), `Agents\AgentAuthorization` (registration, the consent request checked
  before anything is shown, the person's yes as the person, the token endpoint's OAuth answers, RFC 8414 and RFC 9728
  metadata), invokable `RegistrationController`, `TokenController` and `MetadataController`, and
  `Http\AgentAccessPrincipal`, which turns an agent token into a context carrying its live delegation and hands every
  other request to `AccessTokenPrincipal`. `RequestPrincipal` may return the delegation third; `SiloContextListener`
  passes it to Core. Needs module-core-contracts `f3a8f9c` and module-auth `88c966c`. 50/50 (the 7 localization tests
  need intl, as before).

- **Field disclosure by viewer (D71).** `SiloKit\Contracts\Policy\Disclosure` is a lazy service from Core's kernel
  (module-core 70d2f36): reads through Policy's field rules, with an audit record for a read with a viewer.

- **PERSON erasure (D68).**
  - `Identity\PersonErasureWorker::apply()` registers the application's erasers with Core's `PersonErasures`, then
    applies every unapplied tombstone and the final Hub step, as the integration principal of `silo_id`.
  - The application's erasers are its services implementing `PersonEraser`, which `TagPersonErasersPass` tags
    `silokit.person_eraser`.
  - Building the worker boots nothing.
  - Where symfony/console is installed, `silokit:erasure:apply` runs it once. It exits non-zero when an eraser failed.
  - Test doubles: `InMemoryPersonDirectory` gains erasure and legal holds, and `FakeChannels` gains `fetchMedia` (D67).
  - 41/41 apart from the 7 localization tests, which need ICU 71.

- **Phone match (D66).** `PhoneSignIn::matchPhone($e164, $candidatePersonIds, $purpose, ?$askerPersonId, ?$siloId)`:
  which of the caller's candidate PERSONs holds the phone, or null, as the Silo's integration principal. Needs
  module-auth `3b430a3` and module-core-contracts `e9ea69d`.

- **Passkeys (D65).** `Auth\PasskeySignIn` (wired with `phone_sign_in`; its `Passkeys` service is lazy): registration,
  sign-in and step-up ceremonies as the Silo's integration principal; enrollment and revocation as the operator.
  `PhoneSignIn::signIn()` takes `$passkeyGrant` for sessions that need `phishing_resistant`. `public/passkeys.js`
  (no dependencies) bridges the options and `navigator.credentials`. Needs module-auth `d7e6a74` and
  module-core-contracts `45b77a3`.

- **Assistant-initiated actions (D64).** `CurrentContext::forAssistant()`: the current request's context marked
  `initiated_via: assistant`, for the code path that runs an action the signed-in person confirmed after the
  application's AI assistant proposed it. Policy rules can test `security.initiated_via`; audit records it. Needs
  module-core-contracts `dc7cf32` and module-core `6cea66c`.

- **WhatsApp in (D60 W10 step 6).** `silokit.channels` (optional; `silo`: the Silo that owns the connections, which are
  made at runtime; `connections`: connection id ⇒ another owning Silo, checked at boot). `Channels\WebhookController` (invokable, public; the application routes `/webhooks/channels/{connectionId}`)
  hands the provider's request to module-channels' `receive()` as the owning Silo's integration principal, keeping
  the raw body, dotted query names and the form's own names; an unknown connection is 404. `Channels\InboundWorker`
  runs `handOnDue()` and `purgeClosed()` in every owning Silo with the application's `InboundHandler`.
  `PhoneSignIn::signInByAssertion()` starts a session from a D52 A7 channel assertion. Tested with doubles
  (`ChannelsTest`, 7 tests), and run in Rankini's kernel against module-channels, communications and module-auth on
  PostgreSQL (Rankini `47c276f`, `WhatsAppBotTest`, 16 Dec 2026).

- **An application's own codes (D52).** `PhoneSignIn::sendCodeTo($personId, $purpose, $binding)` sends a code for
  one of the application's purposes (`<application>:<name>`) to a PERSON's phone by SMS; `consumeGrant($grant,
  $purpose, $binding)` spends the grant from `verify()` once, for that binding only. The integration principal
  needs Policy ISSUE_CHALLENGE on `auth_challenge` and CONSUME_GRANT on `auth_grant` (condition on `purpose`).
  First user: Rankini's handshake codes (`rankini:handshake`).

- **Recovery email read, replace, remove (D54).** `PhoneSignIn::recoveryEmail($personId)` (masked, or null),
  `sendPhoneCode($action, $sessionId)` (a `step_up` code to the session's phone, bound to the action),
  `removeRecoveryEmail($grant, $sessionId)`, and `setRecoveryEmail(…, $stepUpGrant)` for replacing one. Needs
  module-core-contracts `9ec0410` and module-auth `61b369d`. The application's Policy allows its integration
  principal `READ` and `REMOVE_RECOVERY_EMAIL` on `auth_recovery_email`.

- **Recovery email through phone sign-in.** `PhoneSignIn::sendRecoveryEmailCode($email, $sessionId)` sends a
  code by email (purpose `recovery`, action `auth.recovery_email.set`, bound to the session), and
  `setRecoveryEmail($grant, $sessionId)` makes the verified email the person's recovery email (module-auth
  `setRecoveryEmail`). The application gets only the masked email back. Its Policy must allow the
  integration principal `SET_RECOVERY_EMAIL` on `auth_recovery_email`. Rankini (L2) uses it.

- **Phone sign-in carries the PERSON's language.** `SignInBridge::signInPerson` reads the PERSON
  (`PersonDirectory::get`), so `SignedIn::$preferredLocale` holds a language saved earlier, and a PERSON
  that is not active cannot sign in, as with `signIn`. Needs module-core-contracts and module-core with `get()`.

- **Application tables (D53).** `SiloKit\Contracts\Database\SiloWork` is a service: Core's Silo unit of work
  (`Application::work()`), lazy like the others. The application's own SQL runs inside it with a resolved
  context (framework-integration §8). Needs module-core `90ddb1e`.

- **Fixed: Silo ids in `integration_principals` lost their dashes.** Symfony's configuration turned
  `SILO-RANKINI-ZW` into `SILO_RANKINI_ZW`, so building `SignInBridge` failed with an invalid Silo id. Found
  by Rankini's L2, the first application to build it with another Silo configured.

- **Phone sign-in through module-auth (D52).** The bundle can now sign people in by phone.
  - `Auth\PhoneSignIn` sends and checks codes, starts, refreshes and ends sessions, and answers "was it you?".
    It calls as the Silo's integration principal, then onboards PERSONAs.
  - `Auth\PhoneSession` holds the result.
  - `Http\PhoneSessionStore` keeps the tokens in the server-side session.
  - `Http\AccessTokenPrincipal` is a ready `RequestPrincipal`: a Bearer token or the stored one, plus a PERSONA.
  - `SignInBridge` adds `signInPerson($personId, …)` for a PERSON SiloKit signed in, and `integrationRequest($siloId)`.
  - Configured by `silokit.phone_sign_in` (off by default). `PhoneAuthentication` is lazy, like Core's other services.
  - Additive. Tested with doubles; Rankini's L2 runs it against a real Core and module-auth.
  - The 7 localization tests need exactly ICU 71 (CLDR 41), so they are not run here.

- **The application chooses the Silo** (Rankini's gap B1, within framework-integration §2.1, D42).
  `SignInBridge::signIn()` takes an optional Silo: the PERSON is one per auth_ref, and PERSONAs and onboarding
  belong to the Silo signed in to (`SignedIn::$siloId`). New optional `Http\RequestSilo`: the application's
  choice of Silo per request, after a client's `X-Silo-Id` and before the configured default. Additive.
  `integration_principals` (Silo ⇒ service principal): Core scopes a service principal to one Silo, so each
  Silo users sign in to needs its own integration principal.
- **Core boots on first use.** The resolver, authorizer and PERSON directory are lazy services, so a request
  that never needs SiloKit (an anonymous page) never boots Core or opens a connection.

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
