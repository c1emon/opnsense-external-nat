# External NAT for OPNsense

Publish Kubernetes Services through one OPNsense gateway. This plugin receives mappings from [External NAT Controller](https://github.com/c1emon/external-nat-controller), checks them against local policy and manages the corresponding Packet Filter (PF) rules.

**Stable release** · [External NAT Controller 1.1.0](https://github.com/c1emon/external-nat-controller/releases/tag/v1.1.0) · [OPNsense plugin 1.0.2](https://github.com/c1emon/opnsense-external-nat/releases/tag/v1.0.2)

Plugin 1.0.2 adds bounded lock waits for queries and inspections and improves local diagnostics. See the [release notes](docs/release-notes.md#known-limitations) for temporary read failures during firewall reloads and Controller synchronization warnings.

The plugin and controller communicate over [Gateway API v1](docs/api.md) (stable). Both projects have used this protocol since 1.0.0. No plugin reinstall or database migration is needed to adopt the stable specification. The two projects release independently. Check the tested pairing in the release notes before upgrading.

## Why use it?

A gateway administrator can allow a team to expose HTTPS on a specific WAN port without giving the controller access to general firewall settings. The team manages its `NATMapping` in Kubernetes. The administrator controls the interface, allowed destinations, ports, sharing and capacity in OPNsense.

The plugin supports IPv4 and IPv6 DNAT over TCP and UDP, plus direct IPv6 firewall access. Dynamic DNAT entries can follow eligible interface addresses during a controller outage.

## How it works

```mermaid
flowchart TB
    ctl["External NAT Controller"] -->|"Gateway API v1 over HTTPS"| plugin["External NAT plugin"]
    admin["OPNsense administrator"] -->|"Local policy and limits"| plugin
    wan["Interface addresses"] --> plugin
    plugin <-->|"Mappings and recovery state"| db["SQLite"]
    plugin -->|"Load and verify rules"| anchor["Dedicated PF anchor"]
    plugin -->|"Observed entries and limits"| ctl
```

The controller selects the Service VIP and coordinates endpoint reservations. The plugin chooses eligible external addresses, checks the current rules and verifies each change. In the example below, the gateway forwards TCP 8443 to TCP 443 on the Service VIP. The Service's other ports stay private.

```mermaid
flowchart LR
    client["External client"] -->|"TCP 8443"| pf["OPNsense WAN"]
    pf -->|"DNAT"| vip["Service VIP<br/>TCP 443"]
    vip --> backend["Web backend"]
```

## Quick start

> [!IMPORTANT]
> The [isolated acceptance run](docs/m5a.md#102-草稿定向验收) covered plugin 1.0.2 with Controller 1.1.0 on OPNsense 26.7 CE Nano amd64. Other platform versions are untested. The UI flags them for review. Product identity, architecture, build eligibility and actual device capabilities are checked separately.

### 1. Prepare the gateway

> **Upgrading from 1.0.1.** Follow the [upgrade checks](docs/p8c.md#同格式升级). Isolate writers and back up SQLite separately from the gateway configuration. Existing grants and anchor registrations remain in place. Verify each endpoint and test new connections before restoring writes.
>
> **Coming from 1.0.0.** Since 1.0.1, independent plugin anchors can share the native tail. Before upgrading, review pending mappings, dynamic port reservations and VIPs across plugins. Previously blocked mappings may resume on inspection. A redirect from another plugin can match an IPv6 Firewall pass rule. Verify other writers separately, including after withdrawal.

Use an isolated gateway with a route to the Service VIP. Reserve the `external-nat` anchor and the intended WAN port. Check for conflicts with management services, existing NAT rules and other rule writers. Arrange a maintenance window for changes to the main firewall ruleset.

Download [os-external-nat-1.0.2.pkg](https://github.com/c1emon/opnsense-external-nat/releases/download/v1.0.2/os-external-nat-1.0.2.pkg) and [SHA256SUMS](https://github.com/c1emon/opnsense-external-nat/releases/download/v1.0.2/SHA256SUMS). Follow the [first installation procedure](docs/p8c.md#首次安装) to check the package, install it and verify the installed files. The controller's Helm chart deploys the Kubernetes components separately.

### 2. Initialize a new installation

Open **Services → External NAT → Maintenance** with Management View and Management Maintenance privileges.

1. On a new gateway with no previous state, choose **Initialize storage**. Confirm revision 0, empty policy and zero limits. If an existing database is missing or its history is unclear, [investigate recovery](docs/p8c.md#历史恢复) first.
2. Choose **Verify integration**, check that the anchor name is free, then choose **Register anchors**. Verify the integration again.
3. Check that both the translation and filter hooks are **Verified** and the anchor is empty. **Reload firewall** affects the entire firewall. Use it only after reviewing pending changes and confirming a reload is necessary.

### 3. Authorize the mapping

With Management Settings privileges, open **Settings**. For the [controller quick start](https://github.com/c1emon/external-nat-controller#quick-start), configure the following values for your network.

| Setting | Example |
| --- | --- |
| Interface | The logical interface used by the controller, e.g. `wan` |
| External CIDRs | One eligible static WAN IPv4 address with a `/32` prefix |
| Target CIDRs | The web Service VIP with a `/32` prefix |
| Mode and protocol | DNAT, TCP |
| External and destination ports | 8443 to 443 |
| Capacity | One logical mapping and one actual endpoint for this single-entry example |

Enable the rule and select the actual WAN address category. The default is `GlobalUnicast`. Use `Private` for a private IPv4 WAN in an isolated lab. Empty CIDR lists leave addresses unrestricted.

New installations start with no authorization. Set both `maxMappings` and `maxEndpoints` explicitly. Leave sharing disabled for this example. Preview the policy, apply it and read it back.

Create a dedicated API account with **Gateway Read** and **Gateway Write** only. Keep management and emergency permissions with gateway operators. Configure the controller's TLS trust and credentials, verify the connection and create the mapping in Kubernetes.

### 4. Verify access

Check **Status** for device health, protection state and available capacity. In **Mappings**, verify the external address, TCP port 8443, destination VIP and port 443 against the running rules. From outside the gateway, start a new HTTPS connection and check the backend response.

Remove the mapping in Kubernetes and verify that new connections stop reaching the backend. Established sessions follow the firewall's state policy.

## Changing policy and recovering service

Edit application mappings in Kubernetes. The **Mappings** page is read-only. Review affected entries before narrowing local policy in **Settings**. The plugin can withdraw entries independently of the controller.

Use **Emergency Disable** to stop exposure locally. Verify the actual rule state even if the request times out. Clearing the emergency restriction leaves stopped mappings closed until the controller explicitly restores eligible entries.

Back up the plugin's SQLite database separately from `config.xml`. Before upgrading, restoring or permanently retiring a gateway, follow the [lifecycle guide](docs/p8c.md). An existing database can retain active authorizations across a package replacement.

## Development

Plugin sources live in [net/external-nat](net/external-nat). Check out the controller alongside this repository for the shared Gateway API examples. Follow the [local test guide](tests/README.md) to run PHP 8.3 tests in an offline container with temporary SQLite storage. Native PF, HTTPS permissions and startup behavior require a separate isolated OPNsense environment.

## Further reading

The detailed guides are in Chinese. For local links between projects, check out both repositories side by side.

- [Web interface and permissions](docs/p7.md) · [Platform and build eligibility](docs/c7-compatibility.md)
- [Gateway API v1 (Stable)](docs/api.md) · [Policy and recovery design](docs/design.md) · [Requirements](docs/requirements.md)
- [Performance and capacity](docs/p8b-device.md) · [Release guide](docs/release.md) · [Roadmap and validation](ROADMAP.md)
