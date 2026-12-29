# silokit/symfony-bundle

Connects a Symfony application to SiloKit Core, following the approved service contract
[`contracts/docs/framework-integration.md`](https://github.com/Silokit/contracts/blob/main/docs/framework-integration.md)
(adoption track T1.1, [D38](https://github.com/Silokit/docs/blob/main/decisions.md#d38); approved D42).
An **adapter only**: no Policy, Audit, Ledger or Silo logic of its own, no SiloKit tables, no database
connections. Core never depends on it.

**Status:** 0.1.0-dev, conforming to [Silokit/contracts](https://github.com/Silokit/contracts) **0.2.0**
(pinned in `contracts.lock.json`). Not released. Unit-tested against Core's interfaces with doubles;
the conformance points in §7 of the contract have **not** yet been shown against a real Core and
PostgreSQL (see below).

## What it does

| Contract section | Here |
| --- | --- |
| §1 Authentication hand-off | `Auth\SignInBridge::signIn($userId, $displayName)`: auth_ref `app:<application_id>` + your stable user id (never an email or phone), PERSON found by exact match or created with the onboarding PERSONAs, every call as the integration's service principal, idempotency keys derived from the auth_ref. `signIn(..., siloId: 'SILO-ZW')` signs in to the Silo the application chooses (for example the user's country): one PERSON, PERSONAs and onboarding per Silo; `SignedIn::$siloId` says which |
| Phone sign-in ([D52](https://github.com/Silokit/docs/blob/main/decisions.md#d52); optional) | `Auth\PhoneSignIn` over module-auth: `sendCode($phone, $audience, $channel, $siloId)`, `verify($challengeId, $code)`, `signIn($grant, …, $deviceId)`, which starts the session and onboards PERSONAs (`SignInBridge::signInPerson`), then `refresh()`, `signOut()` and `answer()` ("was it you?"). Every call is made as the Silo's integration principal. `Http\PhoneSessionStore` keeps the tokens in the server-side session, migrating its id on sign-in and sign-out. `Http\AccessTokenPrincipal` is a ready `RequestPrincipal`: a `Bearer` token or the stored one, plus the PERSONA (`X-Persona-Id` or the stored one). module-auth verifies the token, and a held, expired or forged token makes the request anonymous |
| Passkeys ([D65](https://github.com/Silokit/docs/blob/main/decisions.md#d65); with phone sign-in) | `Auth\PasskeySignIn` over module-auth's passkeys (needs `auth.passkeys` there): `registrationOptions($sessionId)` and `register(…, $enrollment or $passkeyGrant)`; `signInOptions($codeGrant, $audience, $channel)` and `prove($challengeId, $credential)`, then `PhoneSignIn::signIn(…, passkeyGrant: $proof['grant'])` where the pair needs `phishing_resistant`; `stepUpOptions()`, `revokeOwn()`, `passkeys()`; `issueEnrollment()` and `revoke()` as an operator. The browser side is `public/passkeys.js` (`/bundles/silokit/passkeys.js` after `assets:install`): `createPasskey(options.public_key)` and `usePasskey(options.public_key)` return the credential JSON to post back |
| Agents acting for a person ([D73](https://github.com/Silokit/docs/blob/main/decisions.md#d73); with phone sign-in) | `silokit.agents` (`issuer`, optional `resource`, `paths`; the two URLs may be `%env()%` values, https or loopback http) over module-auth 0.6 with `auth.agents`. You route the invokable `Agents\RegistrationController` (POST `/oauth/register`, RFC 7591), `Agents\TokenController` (POST `/oauth/token`: the code exchange with PKCE, and refresh) and `Agents\MetadataController::server` and `::resource` (`/.well-known/oauth-authorization-server`, `/.well-known/oauth-protected-resource`), with no session or CSRF check. The consent page at `paths.authorization` is yours: sign the person in as usual, then `Agents\AgentAuthorization::consentRequest($request->query->all())` gives the agent, whether it is checked, each scope's sentence and the most days; show them, then redirect to `grant($context, $consent, $days)` or `deny($consent)`. An `AgentRequestRefused` without a redirect URL is shown on your page, never redirected. Alias `Http\RequestPrincipal` to `Http\AgentAccessPrincipal`: agent tokens get a context carrying the live delegation (`initiated_via: agent`, assurance `delegated`), and every other request goes to `AccessTokenPrincipal`. The persona is `X-Persona-Id`, else the person's only active one. Policy: the integration needs REGISTER and READ on `auth_agent_client`, and EXCHANGE, REFRESH and VERIFY on `auth_delegation`; the person's role needs DELEGATE and REVOKE_OWN |
| MCP endpoint ([D73](https://github.com/Silokit/docs/blob/main/decisions.md#d73) MC2; with agents) | `silokit.agents.mcp` (needs `silokit/mcp` and `silokit.agents.resource`, the endpoint's URL): route the invokable `Mcp\McpController` at that path (POST; GET and DELETE get 405), with no session or CSRF check. Your tools are services implementing `SiloKit\Mcp\McpTool` (autoconfigured): each calls your own services with the agent's context, and Policy decides there. `origins` lists the browser Origins allowed |
| WhatsApp in ([D60](https://github.com/Silokit/docs/blob/main/decisions.md#d60); optional) | `Channels\WebhookController`: an invokable controller for `/webhooks/channels/{connectionId}` (GET for Meta's handshake, POST for messages); you add the route. It passes the exact body, the provider's field names and lowercase headers to module-channels as the integration principal of the Silo that owns the connection (`channels.connections`, else `channels.silo`), and answers what module-channels answers. `Channels\InboundWorker::handOnDue()` hands stored messages to your `SiloKit\Contracts\Channels\InboundHandler` (one sender at a time; throwing retries), and `purgeClosed()`. In the handler, `PhoneSignIn::signInByAssertion($handoff->assertion, $audience, $deviceId, $siloId)` signs the sender in. Replies go through module-communications' channel `whatsapp` |
| §8 Application tables ([D53](https://github.com/Silokit/docs/blob/main/decisions.md#d53)) | `SiloKit\Contracts\Database\SiloWork`: Core's Silo unit of work. `run($context, fn (WorkTransaction $tx) => …)` sets the Silo, reads Policy and commits the application's rows with its audit records and outbox events. `runIdempotent($context, 'app:<id>:<name>', $key, $request, fn (WorkTransaction $tx) => [...])` does the same with the Silo's idempotency record in that transaction ([D55](https://github.com/Silokit/docs/blob/main/decisions.md#d55)): a duplicate key replays the stored result, a changed request is `IDEMPOTENCY_CONFLICT`, a failed attempt leaves no record. Migrations: `Operations::migrateApplication()` with `application.id` and `application.migrations` in `silokit.yaml` |
| §2 Silo context per request | `Http\SiloContextListener` (after the firewall): your `Http\RequestPrincipal` says who is acting; `X-Silo-Id`, else your optional `Http\RequestSilo` (for example the Silo the user signed in to), else the configured Silo, goes to Core's resolver as a request; the context lives in the request only. `Http\CurrentContext::get()` for business code |
| §3 Authorization | `Security\SiloKitVoter`: `is_granted('silokit:CONFIRM:order', $orderId)` or a `PolicySubject` with attributes and `sensitive`. Calls Core's Authorization and nothing else; no context means denied |
| §4 Headers and errors | `X-Request-Id` / `X-Correlation-Id` kept when well formed; Core's errors become `application/problem+json` with their contract code (`Http\ProblemDetailsListener`); your own errors keep your handling |
| Translations ([D50](https://github.com/Silokit/docs/blob/main/decisions.md#d50) rule 12; optional) | `Localization\LocaleListener` resolves each request's locale after its Silo context. The order is the explicit choice (`?lang=`, then the `locale` cookie), then your `Localization\PreferredLocale`, then `Accept-Language`, then the default. The Silo's settings apply when there is a context, the application layer's otherwise. The locale is set on the request. `ContentLanguageListener` adds `Content-Language` and `Vary: Accept-Language`. `SiloKitTranslator` decorates the framework's `translator`, so `{{ 'shop.cart'\|trans }}` reads SiloKit catalogues (other keys and domains are unchanged). `Locales`, `Translator` and `Formatter` are services. `SignInBridge::setPreferredLocale()` saves a person's choice, and `SignedIn::$preferredLocale` brings it back at sign-in. Problem responses say `Content-Language: en`, since Core's titles are English for now |
| §5 Events | `Messenger\MessengerBrokerPublisher` (contracts `BrokerPublisher`) for Core's outbox relay; `Messenger\SiloKitEventHandler` hands bus messages to Core's consumers, which deduplicate by `event_id` |

```yaml
# config/packages/silokit.yaml
silokit:
    application_id: shop
    integration_principal: spn_01J...        # the service principal directory calls run as
    silo_id: SILO-MY-SHOP
    integration_principals: { SILO-MY-SHOP-ZW: spn_01J... }   # optional: other Silos users sign in to, each with its own
    onboarding: [{ role: buyer }]
    runtime_file: '%kernel.project_dir%/config/silokit/runtime.php'   # returns Core's runtime array; reads env/vault
    localization:                            # optional: needs silokit/module-localization and module-configuration
        enabled: true
        default_locale: en-ZA                # the application layer; a Silo may override both settings
        supported_locales: [en-ZA, zu-ZA]
    phone_sign_in:                           # optional: needs silokit/module-auth and module-communications in Core
        enabled: true
        audience: client                     # the audience AccessTokenPrincipal accepts
    channels:                                # optional: needs silokit/module-channels and module-communications in Core
        enabled: true
        silo: SILO-MY-SHOP                   # the Silo that owns the WhatsApp connections (made at runtime)
        connections: { chn_01J...: SILO-OTHER }      # optional: a connection another Silo owns
```

```yaml
# config/routes/silokit.yaml (with channels): no session, CSRF or same-origin check on this path; the provider's signature is the proof
silokit_channels_webhook:
    path: /webhooks/channels/{connectionId}
    controller: SiloKit\Symfony\Channels\WebhookController
    methods: [GET, POST]
```

With channels, alias `SiloKit\Contracts\Channels\InboundHandler` to your handler and call `InboundWorker::handOnDue()`
from a scheduler or a console loop. In the Silo that owns a connection, Policy must allow the integration principal
`RECEIVE_WEBHOOK`, `HAND_ON` and `PURGE` (module-channels); to sign senders in, module-auth's
`assertion_principals.whatsapp` must be the integration principal of the Silo they sign in to.

With phone sign-in, alias `SiloKit\Symfony\Http\RequestPrincipal` to `SiloKit\Symfony\Http\AccessTokenPrincipal`
(or wrap it). Each Silo's Policy must allow the integration principal module-auth's actions, and module-communications `SEND`
on `message`, plus `READ`/`CREATE` on `persona` for onboarding.

With localization enabled, Core's runtime configuration must install `localization` and `configuration`. It
must also give configuration `LocalizationModule::settingDefinitions('en-ZA', ['en-ZA', 'zu-ZA'])`, with the
same values as above, among its definitions.

Keep event order: route `SiloKitEventMessage` to one transport consumed by one worker.

## Not done yet

- **First run in a Symfony kernel against a real Core** (11 Dec 2026): Rankini's kernel with this bundle, Core
  and module-configuration on PostgreSQL 16 (Rankini `tests/Integration/SiloKitTest`). Core boots lazily,
  resolves service-principal contexts per Silo, and enforces Policy and Silo isolation. Sign-in
  (`SignInBridge` against `PgPersonDirectory`) and the request listener with a signed-in user have not run
  there yet; they come with Rankini's sign-in.
- Configuration values such as `integration_principal` are checked when the container is built, so they
  cannot be `%env()%` placeholders yet.
- Translations have been tested only with doubles and a booted `module-localization`. They have not run
  inside a Symfony kernel, and not against a real Core with module-configuration on PostgreSQL. Core's error
  titles are not localized yet (rule localization.errors).

- §7 conformance against a real Core: one PERSON per auth_ref under concurrent first sign-ins, no
  request reaching business code without a context, an audited denial through the voter, error
  mapping, at-least-once delivery without a second effect. They need Core on PostgreSQL.
- A Messenger handler registered automatically for Core's consumers (wire `SiloKitEventHandler` with
  Core's dispatcher yourself for now).
- Core's `PgPersonDirectory`, which this bundle calls, is itself written but not yet run against PostgreSQL.

## Develop

```bash
composer install
composer test
```

Until `module-core-contracts` and `module-core` are published with the adoption-track interfaces,
install against local checkouts with a `composer.local.json` (git-ignored) that points path
repositories at them: `COMPOSER=composer.local.json composer install`.
