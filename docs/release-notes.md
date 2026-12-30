**Pending M5A and manual approval.** Complete the fields below for the attached package and remove this notice before publication. Earlier candidate results do not cover a rebuilt package.

- Gateway API v1 (stable) — [shared contract commit]
- Paired External NAT Controller and deployment method — [version, revision and deployment]
- Tested gateway — [OPNsense edition and version, architecture and FreeBSD ABI]
- Joint acceptance — [package SHA-256, evidence link, verified scenarios and limitations]

## Installation and recovery

Verify the package against the trusted `SHA256SUMS` and check the gateway ABI and PHP SQLite3 dependency before installation. A new database starts with no grants, sharing disabled and both limits at zero.

An existing v11 database retains its authorizations across package replacement. Isolate writers and back up SQLite separately from the gateway configuration. If verification fails, keep the gateway isolated and follow the [recovery procedure](https://github.com/c1emon/opnsense-external-nat/blob/main/docs/p8c.md). Do not initialize over missing state or assume a downgrade is safe.
