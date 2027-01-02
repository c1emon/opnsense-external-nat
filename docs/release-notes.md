This stability update improves queries and inspections during lock contention and gives operators more specific local diagnostics. The targeted upgrade, inspection, restart and withdrawal checks passed with the limitations below.

## Changes in 1.0.2

CLI `status` and `mappings`, management status, mapping lists and details, and Gateway v1 `capabilities`, `status`, `interfaces`, `check` and `observe` now wait briefly for a busy lock. The filter and state locks share a 500 ms acquisition budget. SQLite and PF work take additional time. The plugin releases any acquired lock before waiting and never replays the operation. Gateway `apply`, `resume` and emergency disable retain their immediate lock attempts.

Scheduled and event-driven inspections now share a separate 500 ms lock acquisition budget per worker round across storage recovery, address discovery, inspection and recalculation. The worker releases both operation locks before sleeping. After a final failure, the log identifies each failed round, stage, reason and number of lock sleeps. Sustained contention can still interrupt Dynamic address sampling.

Local diagnostics distinguish lock contention, SQLite busy responses, unavailable storage and invalid state. CLI queries log a sanitized operation and category for unclassified failures. A failed query cannot confirm gateway health. Check the exit code and protection status before making changes.

The plugin rejects malformed rollback markers before recovery. When only the rollback field is invalid, inspection and manual retry can still remove rules for verified pending withdrawals. The affected records and marker remain pending until protection can be verified. Never clear the lock file manually.

Gateway API v1, SQLite v11, local authorization limits and independent PF anchor support are unchanged. Upgrading from 1.0.1 requires no schema migration or anchor re-registration. See the [upgrade checks](https://github.com/c1emon/opnsense-external-nat/blob/main/docs/p8c.md#同格式升级).

## Tested configuration

- [Gateway API v1 (stable)](https://github.com/c1emon/external-nat-controller/blob/f993a8e04e46499668cffcdb8cef836fcb0897e0/docs/gateway-api.md)
- Tested pairing — [Controller 1.1.0](https://github.com/c1emon/external-nat-controller/releases/tag/v1.1.0), Linux amd64 binary in VM mode, Kubernetes 1.37.0 envtest and Incus LB 0.4.0 with an in-memory store.
- Tested gateway — OPNsense 26.7 CE Nano, FreeBSD:15:amd64, PHP and php85-sqlite3 8.5.8.
- Release commit — `bb84610b3259721d46b71f684c665cd2f1e9ef32`.
- Package — `os-external-nat-1.0.2.pkg`, SHA-256 `314acd0dab29efaa049dbcb8abaa3c973100e2d0e7241df755869dea7d5f2cd2`.

During 30 minutes with eight firewall reloads, the gateway kept revision 18 and all 198 sampled new flows succeeded. The largest observed gap between inspection timestamps was 64 seconds. Four Claims remained protected throughout the sampled window. All four subsequently received Released / ReleaseComplete on withdrawal.

## Known limitations

- **Firewall reloads.** Three of 328 independent Gateway `observe` requests returned HTTP 503 during reloads. The Controller separately reported three probe failures. If the lock budget expires, the Gateway returns `EvidenceIncomplete`. Allow the reload to finish and read the current state again. A 503 alone cannot tell you whether an operation took effect.
- **Controller 1.1.0.** The Controller logged 558 state synchronization warnings with a three-second check interval. A separate simulation reproduced this warning when cached and live mapping versions differed. The exact cause of each warning in the gateway test remains unknown. Repeated backoff can delay changes and withdrawals. The Controller can clear its `gateway_ready` metric on a failed reconciliation. Check individual mappings and actual traffic before estimating downtime.

- **Restart recovery.** The gateway reported Ready before the four endpoints recovered. Verify individual endpoints and new flows. The [isolated tests](https://github.com/c1emon/opnsense-external-nat/blob/main/docs/m5a.md#102-草稿定向验收) do not establish uninterrupted forwarding, real OVN behavior or coverage of production patch versions.

## Installation and recovery

Verify the package against the trusted `SHA256SUMS` and check the gateway ABI and PHP SQLite3 dependency before installation. A new database starts with no grants, sharing disabled and both limits at zero.

An existing v11 database retains its authorizations across package replacement. Isolate writers and back up SQLite separately from the gateway configuration. If verification fails, keep the gateway isolated and follow the [recovery procedure](https://github.com/c1emon/opnsense-external-nat/blob/main/docs/p8c.md#历史恢复). Do not initialize over missing state or assume a downgrade is safe.
