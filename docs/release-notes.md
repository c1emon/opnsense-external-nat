**Pending second M5A run and manual approval.** The [first draft results](https://github.com/c1emon/opnsense-external-nat/blob/main/docs/m5a.md#102-草稿定向验收) apply only to `5249a0e`. Verify this package and review Controller warnings before publication.

## Changes in 1.0.2

CLI `status` and `mappings`, management status, mapping lists and details, and Gateway v1 `capabilities`, `status`, `interfaces`, `check` and `observe` now wait briefly for a busy lock. The filter and state locks share a 500 ms acquisition budget. SQLite and PF work take additional time. The plugin releases any acquired lock before waiting and never replays the operation. Gateway `apply`, `resume` and emergency disable retain their immediate lock attempts.

Scheduled and event-driven inspections now share a separate 500 ms lock acquisition budget per worker round across storage recovery, address discovery, inspection and recalculation. The worker releases both operation locks before sleeping. After a final failure, the log identifies each failed round, stage, reason and number of lock sleeps. Sustained contention can still interrupt Dynamic address sampling.

Local diagnostics distinguish lock contention, SQLite busy responses, unavailable storage and invalid state. CLI queries log a sanitized operation and category for unclassified failures. A failed query cannot confirm gateway health. Check the exit code and protection status before making changes.

The plugin rejects malformed rollback markers before recovery. When only the rollback field is invalid, inspection and manual retry can still remove rules for verified pending withdrawals. The affected records and marker remain pending until protection can be verified. Never clear the lock file manually.

Gateway API v1, SQLite v11, local authorization limits and independent PF anchor support are unchanged. Upgrading from 1.0.1 requires no schema migration or anchor re-registration. See the [upgrade checks](https://github.com/c1emon/opnsense-external-nat/blob/main/docs/p8c.md).

- [Gateway API v1 (stable)](https://github.com/c1emon/external-nat-controller/blob/f993a8e04e46499668cffcdb8cef836fcb0897e0/docs/gateway-api.md)
- Planned pairing — [Controller 1.1.0](https://github.com/c1emon/external-nat-controller/releases/tag/v1.1.0) and Incus LB 0.4.0 in an isolated test environment.
- Package — `os-external-nat-1.0.2.pkg` with its own attached `SHA256SUMS`.

## Installation and recovery

Verify the package against the trusted `SHA256SUMS` and check the gateway ABI and PHP SQLite3 dependency before installation. A new database starts with no grants, sharing disabled and both limits at zero.

An existing v11 database retains its authorizations across package replacement. Isolate writers and back up SQLite separately from the gateway configuration. If verification fails, keep the gateway isolated and follow the [recovery procedure](https://github.com/c1emon/opnsense-external-nat/blob/main/docs/p8c.md). Do not initialize over missing state or assume a downgrade is safe.
