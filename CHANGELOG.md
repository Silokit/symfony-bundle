# Changelog

## Unreleased (0.1.0-dev)

- First version (adoption track T1.1, D38; contract approved D42): `SiloKitBundle` configuration and
  wiring over Core's booted Application; `Auth\SignInBridge`; `Http\SiloContextListener`,
  `CurrentContext`, `RequestPrincipal`, `ProblemDetailsListener`; `Security\SiloKitVoter`,
  `PolicySubject`; `Messenger\MessengerBrokerPublisher`, `SiloKitEventHandler`, `SiloKitEventMessage`.
  Unit-tested with doubles; §7 conformance against a real Core not yet run.
