# Instructions for agents

- The service contract is `Silokit/contracts` `docs/framework-integration.md`. If this code and the
  contract differ, the code is wrong.
- An adapter only. Never read or write SiloKit tables, open database connections, cache membership,
  Policy decisions or Silo resolution, or hold secrets in configuration. Use Core's public interfaces
  (`silokit/module-core-contracts`) and Core's booted `Application`, nothing internal.
- A framework role, guard or voter never replaces a Policy decision; the voter calls Core and nothing
  else. Never turn a denial into a success or an unknown outcome into a failure.
- Directory calls run as the integration's service principal, never as the user.
- Run `composer test`.
