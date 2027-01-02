**Pending M5A review and manual approval.** Review the Controller warnings and the deferred inspection below before publication. These results apply only to the tested draft.

## Changes in 1.0.2

CLI `status` and `mappings`, management status, mapping lists and details, and Gateway v1 `capabilities`, `status`, `interfaces`, `check` and `observe` now wait briefly for a busy lock. The filter and state locks share a 500 ms acquisition budget. SQLite and PF work take additional time. The plugin releases any acquired lock before waiting and never replays the operation. Gateway `apply`, `resume` and emergency disable retain their immediate lock attempts.

Local diagnostics distinguish lock contention, SQLite busy responses, unavailable storage and invalid state. CLI queries log a sanitized operation and category for unclassified failures. A failed query cannot confirm gateway health. Check the exit code and protection status before making changes.

The plugin rejects malformed rollback markers before recovery. When only the rollback field is invalid, inspection and manual retry can still remove rules for verified pending withdrawals. The affected records and marker remain pending until protection can be verified. Never clear the lock file manually.

Gateway API v1, SQLite v11, local authorization limits and independent PF anchor support are unchanged. Upgrading from 1.0.1 requires no schema migration or anchor re-registration. See the [upgrade checks](https://github.com/c1emon/opnsense-external-nat/blob/main/docs/p8c.md).

- [Gateway API v1 (stable)](https://github.com/c1emon/external-nat-controller/blob/f993a8e04e46499668cffcdb8cef836fcb0897e0/docs/gateway-api.md)
- Tested pairing — [Controller 1.1.0](https://github.com/c1emon/external-nat-controller/releases/tag/v1.1.0) at `e136c76`, Linux amd64 binary in VM mode, Kubernetes 1.37.0 envtest and Incus LB 0.4.0 with an in-memory store.
- Tested gateway — OPNsense 26.7 CE Nano, FreeBSD:15:amd64, PHP and php85-sqlite3 8.5.8.
- Draft package — `os-external-nat-1.0.2.pkg`, SHA-256 `0c06638d5371bb69048326506414cb85559af1cbaf010cf6e7cfe85da1e83ae9`.

[Isolated acceptance](https://github.com/c1emon/opnsense-external-nat/blob/main/docs/m5a.md#102-草稿定向验收) covered an upgrade with four live dual-stack TCP and UDP mappings, contention, firewall reloads, independent miniupnpd leases and withdrawal recovery. During the concurrent run, Controller state checks repeatedly warned. Two Controller probes reported EvidenceIncomplete and one reported RevisionMismatch. All 165 independent checks of each sampled read operation succeeded. Four Claims reached Released / ReleaseComplete and all LB protection marks cleared on the second run. A deferred inspection interrupted address sampling. Mappings temporarily reported Stabilizing while existing endpoints still matched and new connections succeeded. Check individual endpoints and fresh traffic before declaring recovery. Production patch levels, real OVN and uninterrupted forwarding were outside this test.

## Installation and recovery

Verify the package against the trusted `SHA256SUMS` and check the gateway ABI and PHP SQLite3 dependency before installation. A new database starts with no grants, sharing disabled and both limits at zero.

An existing v11 database retains its authorizations across package replacement. Isolate writers and back up SQLite separately from the gateway configuration. If verification fails, keep the gateway isolated and follow the [recovery procedure](https://github.com/c1emon/opnsense-external-nat/blob/main/docs/p8c.md). Do not initialize over missing state or assume a downgrade is safe.
