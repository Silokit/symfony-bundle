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
| §1 Authentication hand-off | `Auth\SignInBridge::signIn($userId, $displayName)`: auth_ref `app:<application_id>` + your stable user id (never an email or phone), PERSON found by exact match or created with the onboarding PERSONAs, every call as the integration's service principal, idempotency keys derived from the auth_ref |
| §2 Silo context per request | `Http\SiloContextListener` (after the firewall): your `Http\RequestPrincipal` says who is acting; `X-Silo-Id` (or the configured Silo) goes to Core's resolver as a request; the context lives in the request only. `Http\CurrentContext::get()` for business code |
| §3 Authorization | `Security\SiloKitVoter`: `is_granted('silokit:CONFIRM:order', $orderId)` or a `PolicySubject` with attributes and `sensitive`. Calls Core's Authorization and nothing else; no context means denied |
| §4 Headers and errors | `X-Request-Id` / `X-Correlation-Id` kept when well formed; Core's errors become `application/problem+json` with their contract code (`Http\ProblemDetailsListener`); your own errors keep your handling |
| §5 Events | `Messenger\MessengerBrokerPublisher` (contracts `BrokerPublisher`) for Core's outbox relay; `Messenger\SiloKitEventHandler` hands bus messages to Core's consumers, which deduplicate by `event_id` |

```yaml
# config/packages/silokit.yaml
silokit:
    application_id: shop
    integration_principal: spn_01J...        # the service principal directory calls run as
    silo_id: SILO-MY-SHOP
    onboarding: [{ role: buyer }]
    runtime_file: '%kernel.project_dir%/config/silokit/runtime.php'   # returns Core's runtime array; reads env/vault
```

Keep event order: route `SiloKitEventMessage` to one transport consumed by one worker.

## Not done yet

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
