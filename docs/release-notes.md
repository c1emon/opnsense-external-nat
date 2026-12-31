**Pending M5A and manual approval.** Complete the fields below for the attached package and remove this notice before publication. Earlier candidate results do not cover a rebuilt package.

## Changes in 1.0.1

External NAT can share the native PF anchor tail with independent plugins such as miniupnpd. **Verify integration** shows independent RDR and filter call counts. Directly visible translation conflicts, duplicate references, unexpected child anchors and unowned rules still block unsafe operations. Registration rejects an incomplete root anchor list.

**Review pending mappings before upgrading.** The first inspection can resume entries previously blocked by another anchor. Coordinate ports, rule order and VIPs across plugins. A redirect inside another anchor can reach an IPv6 Firewall target. Withdrawal only verifies removal of External NAT's own rules. Check other forwarding paths before reusing a VIP.

The plugin continues to use system pfctl. Existing registrations and SQLite v11 require no migration. See the [upgrade checks](https://github.com/c1emon/opnsense-external-nat/blob/main/docs/p8c.md).

- [Gateway API v1 (stable)](https://github.com/c1emon/external-nat-controller/blob/f993a8e04e46499668cffcdb8cef836fcb0897e0/docs/gateway-api.md)
- Planned pairing — [Controller 1.1.0](https://github.com/c1emon/external-nat-controller/releases/tag/v1.1.0) at `e136c76`, [deployment method]
- Tested gateway — [OPNsense edition and version, architecture and FreeBSD ABI]
- Joint acceptance — [package SHA-256, evidence link, verified scenarios and limitations]

## Installation and recovery

Verify the package against the trusted `SHA256SUMS` and check the gateway ABI and PHP SQLite3 dependency before installation. A new database starts with no grants, sharing disabled and both limits at zero.

An existing v11 database retains its authorizations across package replacement. Isolate writers and back up SQLite separately from the gateway configuration. If verification fails, keep the gateway isolated and follow the [recovery procedure](https://github.com/c1emon/opnsense-external-nat/blob/main/docs/p8c.md). Do not initialize over missing state or assume a downgrade is safe.
