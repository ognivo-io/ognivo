# Network Modes & Host IPAM Architecture

Ognivo provides ranged **IPv4 and IPv6** subnet management (**IPAM**) with **dual-stack** (`IPv4 + IPv6`) guest provisioning across four operational network modes for pools assigned to hypervisor nodes: **Routed** (`routed`), **Bridged** (`bridged`), **Macvlan** (`macvlan`), and **Manual** (`manual`).

> [!IMPORTANT]
> **Dual-stack IPv6 (not fully tested end-to-end):** Ognivo enforces IPv4 as mandatory and supports IPv6 only in dual-stack (`[4, 6]`) alongside IPv4 (`[6]` IPv6-only is rejected with HTTP `422` `IPV6_ONLY_NOT_SUPPORTED`). IPv6 is **not fully tested end-to-end** on live public IPv6 networks because routable public IPv6 addresses were not available in the test environment: on live Incus 6.x (`bridged`, Ubuntu 24.04 VM), we verified that `cloud-init.network-config` assigns the static IPv6 address (with `accept-ra: false` disabling SLAAC), configures the static IPv6 default route (`default via <gateway> dev eth0 proto static`), and reports `observed` in Ognivo. Live external IPv6 reachability, bridged anti-spoofing on unmanaged bridges, live guest `cloud-init` configs on other OS families (Alpine/FreeBSD/RHEL/Debian), `macvlan` NIC bandwidth limit rejection, routed container IPv6 gateway retention, and end-to-end routed IPv6 host `sysctl`/NDP behavior remain **unverified**. See [IP Version Support](#9-ip-version-support) and the [IPv6 Host Setup & Operations Runbook](../operations/ipv6-host-setup.md).

---

## 1. Routed Network Mode (`routed`)

In `routed` mode, instances communicate using point-to-point Layer 3 routing over a designated parent interface on the hypervisor host (for example `eno1`, `bond0`, or a bridge).

### Routed Instance Specification
- **Parent Interface (`parent_interface`):** Required, with no default value (`eth0` is never used as an automatic default).
- **NIC Device (`eth0`):** Incus `routed` NIC:
  - `type: nic`
  - `nictype: routed`
  - `parent: <parent_interface>`
  - `ipv4.address: <assigned_ipv4>`
  - `ipv6.address: <assigned_ipv6>` (when dual-stack IPv6 is assigned)
  - `hwaddr: <mac_address>` (shared MAC across IPv4 and IPv6 allocations on the instance, always set on the NIC)
- **Cloud-Init Network Config (Virtual Machines & Containers):** For both `virtual-machine` and `container` instances in `routed` mode, `InstanceSpecBuilder` delegates to the Guest OS adapter layer (`GuestOsResolver`) to inject `cloud-init.network-config` configuring the `<assigned_ipv4>/32` address (and `<assigned_ipv6>/128` with `accept-ra: false` when dual-stack), point-to-point routes via the link-local next-hops `169.254.0.1` (IPv4) and `fe80::1` (IPv6, `on-link: true`), and merged DNS `nameservers` (from `pool.dns_servers`, defaulting to `1.1.1.1`/`8.8.8.8` for IPv4 and `2606:4700:4700::1111`/`2001:4860:4860::8888` for IPv6). Routed guests **always** use `169.254.0.1` and `fe80::1` as their default route next-hops—an optional Pool Gateway (`gateway`), if configured on the pool, is **never** injected into the guest OS configuration (*live dual-stack guest configs and routed container IPv6 gateway retention are unverified on live Incus 6.0 LTS hardware*):
  - For **`virtual-machine`** instances, Netplan includes `match: { macaddress: ... }` and `set-name: eth0` to handle predictable interface naming (such as `enp5s0`).
  - For **`container`** instances, Netplan configures directly under `eth0:` (omitting `match` and `set-name`) to avoid `udev` unmanaged link conflicts in unprivileged LXC.
  - Modern Netplan deprecates `scope: link` for point-to-point `/32` routes; instead, routes use either `on-link: true` directly on the default route (as in Ubuntu) or an explicit host route to `169.254.0.1/32` alongside the default route (for `systemd-networkd`), depending on the guest OS strategy below. For example, the default Ubuntu Netplan v2 route block is:
  ```yaml
  routes:
    - to: 0.0.0.0/0
      via: 169.254.0.1
      on-link: true
  ```
- **Pool Rules:** CIDR prefix `/16` to `/32` for IPv4 and `/48` to `/128` for IPv6. A Pool Gateway (`gateway`) is **not required** (optional for all supported CIDR prefixes).
  - When omitted (`null`), no gateway address is reserved in the pool.
  - When configured on an IPv4 pool, `gateway` must be a valid IPv4 address within the pool CIDR (and cannot be the network or broadcast address for `/16`–`/30`, nor fall within `169.254.0.0/16`). When configured on an IPv6 pool, `gateway` must be a valid global/ULA IPv6 address inside the pool CIDR (and cannot be the network address for `/48`–`/126`, nor fall within forbidden ranges such as `fe80::/10`).
  - In `routed` mode, an optional `gateway` serves **solely as an IPAM reservation**—if inside the pool's usable range, it is dynamically excluded from IP allocation so it cannot be assigned to any instance, and is **never** used as the guest default route or injected into guest OS network configuration. It may be set, changed, or cleared at any time, provided the target address is not currently `allocated` or actively `cooling`.

### 1.1 Guest OS Routed Route Strategies
Because Linux and BSD guest distributions ship different network renderers behind `cloud-init`, Ognivo's Guest OS adapters generate four distinct routing configurations in `routed` mode:

1. **Ubuntu Style (`UbuntuOsAdapter`):**
   Uses a single Netplan v2 default route with `on-link: true` so Netplan directly attaches the off-subnet link-local gateway `169.254.0.1` to `eth0`:
   ```yaml
   routes:
     - to: 0.0.0.0/0
       via: 169.254.0.1
       on-link: true
   ```

2. **Debian / Arch / Gentoo / BSD Style (`DebianOsAdapter`, `ArchOsAdapter`, `GentooOsAdapter`, `BsdOsAdapter`):**
   Generates two Netplan v2 routes—an explicit host link route to `169.254.0.1/32` followed by the default route via `169.254.0.1`—which `systemd-networkd` requires to resolve the link-local gateway cleanly without `on-link`:
   ```yaml
   routes:
     - to: 169.254.0.1/32
     - to: 0.0.0.0/0
       via: 169.254.0.1
   ```
   *(Note: `BsdOsAdapter` targets `vtnet0` directly on KVM virtual machines without `match`/`set-name` interface renaming, and `eth0` on containers.)*

   > [!NOTE]
   > BSD routing and guest support (`BsdOsAdapter`) are experimental / roadmap features and are not available for provisioning in `1.0.0-alpha.2`. Only Linux guest workloads are supported in `1.0.0-alpha.2`.

3. **RHEL / SUSE Style (`RhelOsAdapter`, `SuseOsAdapter`):**
   Generates a single Netplan v2 default route without `on-link` for `sysconfig`/`NetworkManager` parser compatibility:
   ```yaml
   routes:
     - to: 0.0.0.0/0
       via: 169.254.0.1
   ```

4. **Alpine Linux Style (`AlpineOsAdapter`):**
   Uses Cloud-Init Network Config **version 1** (`version: 1`) YAML instead of Netplan v2, specifying a static `/32` subnet with `gateway: '169.254.0.1'` so Alpine's `ifupdown-ng` ENI renderer natively sets up the kernel on-link route:
   ```yaml
   version: 1
   config:
     - type: physical
       name: eth0
       mac_address: "02:54:xx:xx:xx:xx" # virtual-machine only
       subnets:
         - type: static
           address: "<assigned_ip>/32"
           gateway: "169.254.0.1"
           dns_nameservers:
             - 1.1.1.1
             - 8.8.8.8
   ```

### Required Hypervisor Host Configuration
Because the Incus REST API cannot modify host kernel `sysctl` parameters, operators must still configure host-side networking—forwarding, Proxy ARP / Proxy NDP, and upstream routing or NAT—on each hypervisor host running `routed` pools, regardless of whether an optional IPAM Pool Gateway is configured. These host-side responsibilities are separate from both the optional IPAM Pool Gateway and the routed guest link-local next-hops (`169.254.0.1` / `fe80::1`):

1. **IPv4 Packet Forwarding:**
   ```bash
   sudo sysctl -w net.ipv4.ip_forward=1
   echo "net.ipv4.ip_forward = 1" | sudo tee -a /etc/sysctl.d/99-ognivo.conf
   ```

2. **IPv4 Proxy ARP:**
   When routing IPs from a subnet reachable over a host uplink interface (for example `eno1`), Proxy ARP allows the host kernel to answer ARP queries on behalf of the guest IP:
   ```bash
   sudo sysctl -w net.ipv4.conf.all.proxy_arp=1
   sudo sysctl -w net.ipv4.conf.eno1.proxy_arp=1
   echo "net.ipv4.conf.all.proxy_arp = 1" | sudo tee -a /etc/sysctl.d/99-ognivo.conf
   echo "net.ipv4.conf.eno1.proxy_arp = 1" | sudo tee -a /etc/sysctl.d/99-ognivo.conf
   ```

3. **IPv6 Forwarding & Proxy NDP (for Dual-Stack Routed Pools):**
   Routed IPv6 pools additionally require `net.ipv6.conf.all.forwarding=1`, `net.ipv6.conf.<parent>.forwarding=1`, `net.ipv6.conf.all.proxy_ndp=1`, and `net.ipv6.conf.<parent>.proxy_ndp=1`, plus upstream prefix routing (*end-to-end routed IPv6 host behavior is unverified on live Incus 6.0 LTS hardware*). See the [IPv6 Host Setup & Operations Runbook](../operations/ipv6-host-setup.md) for full configuration and verification steps.

For the complete IPv4 firewall, NAT (`masquerade`), and Docker `forward` policy workaround with `nftables`, see [Compute Node Setup Guide — Host Network & Kernel Configuration for Routed Networking](../getting-started/compute-node-setup.md#5-host-network--kernel-configuration-for-routed-networking).

---

## 2. Bridged Network Mode (`bridged`)

In `bridged` mode, instances attach at Layer 2 directly to an existing Linux bridge (such as `br0`) or an Incus managed bridge (such as `incusbr0` or `lxdbr0`) on the hypervisor host. Both KVM virtual machines and LXC containers are supported.

### Bridged Instance Specification
- **NIC Device (`eth0`):** Incus `bridged` NIC:
  - `type: nic`
  - `nictype: bridged`
  - `parent: <parent_interface>`
  - `hwaddr: <mac_address>` (shared MAC across IPv4 and IPv6 allocations on the instance, always set on the NIC)
  - **`ipv4.address` and `ipv6.address` are NOT set** on the Incus NIC device (and `security.mac_filtering` / `security.ipv4_filtering` / `security.ipv6_filtering` are not applied automatically; *bridged anti-spoofing semantics on unmanaged bridges are unverified on live Incus 6.0 LTS hardware*).
- **Static IP via Cloud-Init (`cloud-init.network-config`):** For **both containers and virtual machines**, `InstanceSpecBuilder` generates a Netplan v2 configuration matching `hwaddr` (`set-name: eth0`) with the allocated IP(s) and each pool's CIDR prefix, default route `via: <pool.gateway>`, `accept-ra: false` for IPv6 (default static IPAM setting), and merged `nameservers.addresses` from `pool.dns_servers` (*live dual-stack guest configs are unverified on live Incus 6.0 LTS hardware*):
  ```yaml
  network:
    version: 2
    ethernets:
      eth0:
        match:
          macaddress: "02:54:xx:xx:xx:xx"
        set-name: eth0
        addresses:
          - 192.168.50.10/24
        routes:
          - to: default
            via: 192.168.50.1
        nameservers:
          addresses:
            - 1.1.1.1
            - 8.8.8.8
  ```

### Bridged Host Requirements
- **Bridge Parent Interface:** `parent_interface` must be a bridge on the host (Incus `GET /1.0/networks` must report `type: bridge`). Both unmanaged Linux bridges (for example `br0` enslaving a physical NIC) and Incus managed bridges (for example `incusbr0`) are accepted.
- **LAN Linux Bridge (`br0`):** Ensure the bridge enslaves the host uplink interface and has L2 reachability (including IPv6 Neighbor Discovery for dual-stack pools) to the pool's `gateway`.
- **Incus Managed Bridge (`incusbr0`):** Ensure the pool's CIDR and `gateway` match the bridge's subnet and IP, and disable Incus DHCP / SLAAC / RA on the managed range or keep the pool's usable range separate so addresses do not collide.
- **Anti-Spoofing Advisory:** Because Ognivo does not yet configure Incus `security.*_filtering` keys (*unverified on live Incus 6.0 LTS hardware*), tenants on a shared L2 bridge could send rogue Router Advertisements or spoof NDP/ARP packets unless mitigated at the L2/host layer. See [IPv6 Host Setup — Anti-Spoofing & L2 Security](../operations/ipv6-host-setup.md#3-anti-spoofing--l2-security-notes).

### Bridged Pool Rules & Limitations
- **`parent_interface`:** Required, with no default value.
- **`gateway`:** Required.
  - For IPv4 pools, must be a valid IPv4 address inside the pool's CIDR and cannot be the network or broadcast address (or inside `169.254.0.0/16`).
  - For IPv6 pools, must be either a global/ULA IPv6 address inside the pool's CIDR (not the network address) or a link-local address in `fe80::/10`.
  - It is used as the guest default route, is dynamically excluded from IP allocation when inside the usable range (not stored in `excluded_ips`; link-local IPv6 gateways are not excluded), and becomes **immutable** once any allocations exist in the pool.
- **Prefix Length:** Must be between `/16` and `/30` for IPv4 (`/31` and `/32` rejected with HTTP `422`), and between `/48` and `/126` for IPv6 (`/127` and `/128` rejected with HTTP `422`).
- **Cloud-Init for Static IP Injection:** Because Ognivo injects the static IP, prefix, gateway, and DNS via `cloud-init.network-config`, both `virtual-machine` and `container` profiles on `bridged` pools **must** have `has_cloud_init = true` (rejected with HTTP `422` `IMAGE_CLOUD_INIT_REQUIRED` before IP allocation or hypervisor calls on create and reinstall). `InstanceSpecBuilder` always resolves `cloud_init_alias_override` when set (e.g. `ubuntu/24.04/cloud`), and `AbstractIncusLxdDriver` never falls back to the non-cloud base alias on pull failure for `bridged` NICs. See [OS Images — Per-Type Capability Profiles](images.md#22-per-type-capability-profiles-image_type_profiles).

---

## 3. Macvlan Network Mode (`macvlan`)

In `macvlan` mode, instances attach at Layer 2 directly to a physical NIC, bond, or VLAN interface on the hypervisor host using the Linux `macvlan` driver, without requiring a host bridge. Both KVM virtual machines and LXC containers are supported.

### Macvlan Instance Specification
- **NIC Device (`eth0`):** Incus `macvlan` NIC:
  - `type: nic`
  - `nictype: macvlan`
  - `parent: <parent_interface>`
  - `hwaddr: <mac_address>` (shared MAC across IPv4 and IPv6 allocations on the instance, always set on the NIC)
  - **`ipv4.address` and `ipv6.address` are NOT set** on the Incus NIC device.
  - **No Bandwidth Limits:** Incus `macvlan` NICs do not expose `limits.ingress` / `limits.egress`. Provisioning or plan changes with network bandwidth limits on a `macvlan` pool are rejected with HTTP `422` (`NETWORK_LIMIT_NOT_SUPPORTED_MODE`; *unverified on live Incus 6.0 LTS hardware*).
- **Static IP via Cloud-Init (`cloud-init.network-config`):** Identical to `bridged` mode, `InstanceSpecBuilder` injects guest network configuration for **both containers and virtual machines** with `<ip>/<prefix>`, `via: <pool.gateway>`, `accept-ra: false` for IPv6, and merged `nameservers.addresses` (*live dual-stack guest configs are unverified on live Incus 6.0 LTS hardware*).

### Macvlan Host Requirements
- **Parent Interface Types:** `parent_interface` must be a `physical`, `bond`, or `vlan` interface on the host (for example `eno1`, `bond0`, or `bond0.100`). Bridge interfaces are rejected by preflight in `macvlan` mode.
- **Switch Port Security & L2 Isolation:** Upstream switch ports must allow multiple MAC addresses behind the host NIC. Because `macvlan` does not support Incus `security.*` anti-spoofing filters, L2 tenant isolation (port security, VLANs, RA Guard) is the operator's responsibility.

### Macvlan Pool Rules & Limitations
- **Host Cannot Talk to Guests Directly:** By Linux `macvlan` kernel design, the hypervisor host cannot communicate directly with `macvlan` guests over the shared parent interface (and guests cannot reach the host IP on that interface). Guests can still reach the upstream gateway, other LAN hosts, and external networks.
- **Wireless NICs Generally Unsupported:** Wi-Fi interfaces in standard station mode reject arbitrary source MAC addresses and are generally unsuitable as `macvlan` parents; use a wired NIC, bond, or VLAN interface.
- **Cloud-Init for Static IP Injection:** Both containers and VMs rely on `cloud-init.network-config` to receive their static IPv4/IPv6 addresses, prefixes, gateways, and DNS configuration. Both `virtual-machine` and `container` profiles on `macvlan` pools **must** have `has_cloud_init = true` (rejected with HTTP `422` `IMAGE_CLOUD_INIT_REQUIRED` before IP allocation or hypervisor calls on create and reinstall), `InstanceSpecBuilder` always resolves `cloud_init_alias_override` when set, and `AbstractIncusLxdDriver` never falls back to the non-cloud base alias on pull failure for `macvlan` NICs.
- **Pool Rules:** Same Layer-2 validation as `bridged` mode: `parent_interface` is required (no default), `gateway` is required (IPv4 inside CIDR and not network/broadcast or `169.254.0.0/16`; IPv6 global/ULA inside CIDR not network, or link-local `fe80::/10`), and the CIDR prefix must be `/16` to `/30` for IPv4 or `/48` to `/126` for IPv6. As in `bridged` mode, non-link-local gateways inside the usable range are dynamically excluded from IP allocation (not stored in `excluded_ips`), and `gateway` becomes **immutable** once any allocations exist in the pool.

---

## 4. Manual Network Mode (`manual`)

In `manual` mode, guest networking is managed externally by the infrastructure operator (e.g., custom BGP daemon, Open vSwitch, OVN/SDN controller, or pre-configured host/project profiles).

### Manual Behavior & Instance Specification
- **No Parent Interface:** `parent_interface` is not used for `manual` pools; it is stored as an empty string and the API returns `null`.
- **No Injected NIC Device:** `InstanceSpecBuilder` does not inject an `eth0` device; interfaces are attached via profile or out-of-band tooling.
- **No Cloud-Init Netplan Override:** Static route/IP Netplan injection (`cloud-init.network-config`) is omitted.
- **Provisioning Status:** Instances transition to `Running` with `network_status: 'unverified'` unless an observed IP reported by the hypervisor agent matches the allocated IP.
- **UI Indicators:** Pools in `manual` mode display a `Manual` warning badge in **Networking & IPAM**, and VMs on `manual` pools show an **Operator-managed** network badge in the Instances table and overview tab when status is not `observed`.
- **Pool Rules:**
  - IPv4: CIDR `/16` to `/32`. `gateway` is required for `/16` to `/30` subnets and optional for `/31` and `/32`. When configured, `gateway` must be a valid IPv4 address inside the pool CIDR (not the network or broadcast address for `/16`–`/30`, nor inside `169.254.0.0/16`).
  - IPv6: CIDR `/48` to `/128`. `gateway` is optional; when configured, it must be a valid global/ULA IPv6 address inside the pool CIDR (not the network address for `/48`–`/126`) or a link-local address in `fe80::/10`.
  - Non-link-local gateways inside the usable range are dynamically excluded from IP allocation (not stored in `excluded_ips`), and `gateway` may be changed at any time provided the target address is not currently `allocated` or actively `cooling`.

### Instance Network Status (`VirtualMachine.network_status` & `ipv6_network_status`)
Across all network modes, Ognivo tracks per-family IP assignment and hypervisor observation independently via `VirtualMachine.network_status` (IPv4) and `VirtualMachine.ipv6_network_status` (IPv6, `null` for IPv4-only VMs), alongside a derived `network.summary_status` (`mismatch` > `waiting` > `assigned` > `unverified` > `observed`; `unassigned` only when no family has an address):

| Value | Meaning |
| :--- | :--- |
| `assigned` | An IP allocation for that family is assigned to the instance prior to hypervisor network observation (e.g., during provisioning, reinstall, or IP assignment). |
| `waiting` | The instance is running and Ognivo is polling the hypervisor for an observed global address of that family within the configured wait window (`network_wait_started_at` / `ipv6_network_wait_started_at`). |
| `observed` | The hypervisor reported a global address on the instance's primary interface matching the assigned address for that family (extra observed addresses such as SLAAC privacy addresses do not cause a mismatch). |
| `unverified` | No matching IP was observed before the wait window elapsed, or the instance uses a `manual` pool without an observed match. |
| `mismatch` | The hypervisor reported global address(es) for that family on the primary interface, and none matches the instance's assigned address. Both the expected (assigned) and observed addresses are persisted (`metadata.observed_ips`), exposed in the API and WebSocket deltas (`observed_ipv4_address` / `observed_ipv6_address`, `network.primary.observed_address`, `network.addresses[*].observed_address`), and displayed in the UI (`VmTable` and `VmOverviewTab`). |
| `unassigned` | The IP allocation was released or rolled back after confirmed deletion or cleanup (e.g., Incus delete success, verified Incus JSON `404`, `instance-deleted` event, explicit admin deletion confirmation, or confirmed failed-provisioning compensation). |
| `null` | No network observation state is set for that family (for example, IPv6 on an IPv4-only VM, or before IP assignment). |

---

## 5. Pool Validation & Fail-Fast Provisioning

### Mode Comparison
| Mode | `eth0` `nictype` | NIC IP Keys (`ipv4.address` / `ipv6.address`) | `cloud-init.network-config` | Bandwidth Limits | Allowed CIDR (IPv4 / IPv6) | `gateway` | `parent_interface` |
| :--- | :--- | :--- | :--- | :--- | :--- | :--- | :--- |
| `routed` | `routed` | Yes (`ipv4.address` and/or `ipv6.address`) | Containers & VMs (IPv4 `/32` via `169.254.0.1`; IPv6 `/128` via `fe80::1`, `on-link: true`, `accept-ra: false`; *live guest configs & container gateway retention unverified on live Incus 6.0 LTS hardware*) | Supported (`limits.ingress` / `limits.egress`) | IPv4 `/16`–`/32`; IPv6 `/48`–`/128` (*live routed IPv6 unverified on live Incus 6.0 LTS hardware*) | Optional (IPAM reservation only; dynamically excluded if inside usable range) | Required (no default) |
| `bridged` | `bridged` | No *(anti-spoofing keys unverified on live Incus 6.0 LTS hardware)* | Containers & VMs (`/<prefix>`, `via <gateway>`, `accept-ra: false`; *live dual-stack guest configs unverified on live Incus 6.0 LTS hardware*) | Supported (`limits.ingress` / `limits.egress`) | IPv4 `/16`–`/30`; IPv6 `/48`–`/126` (*live L2/filtering unverified on live Incus 6.0 LTS hardware*) | Required (IPv4 inside CIDR not net/bcast; IPv6 global/ULA inside CIDR not net, or `fe80::/10`; immutable with allocations) | Required (`bridge`, no default) |
| `macvlan` | `macvlan` | No | Containers & VMs (`/<prefix>`, `via <gateway>`, `accept-ra: false`; *live dual-stack guest configs unverified on live Incus 6.0 LTS hardware*) | Not applicable (`NETWORK_LIMIT_NOT_SUPPORTED_MODE`; *unverified on live Incus 6.0 LTS hardware*) | IPv4 `/16`–`/30`; IPv6 `/48`–`/126` (*live L2 unverified on live Incus 6.0 LTS hardware*) | Required (same rules as `bridged`; immutable with allocations) | Required (`physical`/`bond`/`vlan`, no default) |
| `manual` | *(omitted)* | No | No | Not applicable (`NETWORK_LIMIT_NOT_SUPPORTED_MODE`) | IPv4 `/16`–`/32`; IPv6 `/48`–`/128` | IPv4 required `/16`–`/30`, optional `/31`–`/32`; IPv6 optional (if set, same rules as `bridged`) | Unused (stored `""`, API `null`) |

### Fail-Fast Behavior (No Silent Interface Substitution)
- **Strict Validation at Pool Creation & Update:** `parent_interface` has no default value and is required for every non-manual pool (`routed`, `bridged`, `macvlan`).
- **Provisioning Verification:** During provisioning, `AbstractIncusLxdDriver::createInstance()` queries the host's networks (`GET /1.0/networks`) and passes them to `InstanceSpecBuilder::build()`.
  - If `parent_interface` is empty on a non-manual pool, `InstanceSpecBuilder` throws a `DomainException`.
  - If `parent_interface` is not present in the host's reported networks, `InstanceSpecBuilder` throws a `DomainException` (`Permanent network configuration error: Configured parent_interface "..." for network mode "..." was not found on the hypervisor host (available: ...).`). Ognivo **never** silently substitutes another interface.
  - `ProvisionVmJob` treats permanent configuration errors as non-retryable, rolls back reserved allocations via `ProvisioningCompensator`, and transitions the instance to `Failed` with the readable failure reason shown in the UI.
- **Updating Existing Pools:**
  - `parent_interface` can be updated even on pools that already have active or cooling allocations; the updated interface applies only to newly created or rebuilt/reinstalled instances, while running instances keep their existing device.
  - `ip_version` is chosen at pool creation (`4` or `6`, defaulting to `4`) and is **immutable forever**, even when the pool has no allocations.
  - `cidr`, `host_id`, and `network_mode` remain immutable while any allocations exist.
  - For `bridged` and `macvlan` pools, `gateway` is **immutable** once any allocations exist in the pool, because existing instances already reference it in their Cloud-init network configuration.
  - For `routed` and `manual` pools, `gateway` may be set, changed, or cleared at any time, except that changing `gateway` (or `excluded_ips`) to an address currently in status `allocated` or actively `cooling` is rejected with HTTP `422`.
- **Dynamic IPAM Exclusions:**
  - Across **all** network modes, any configured Pool Gateway (`gateway`) inside the pool's usable range (excluding link-local IPv6 gateways) is **dynamically excluded** from IP allocation at runtime and is **never** persisted in `excluded_ips`.
  - `excluded_ips` stores only administrator-defined single-address exclusions (same family as the pool; up to `config('network.max_excluded_ips', 1024)` entries).
  - When a `gateway` is set, changed, or cleared (on pools where `gateway` is mutable), effective exclusions update immediately: the new gateway becomes unavailable for allocation, and the previous gateway address returns to circulation unless explicitly listed in `excluded_ips`.
  - IPv4 link-local addresses in `169.254.0.0/16` are rejected for pool CIDRs, `gateway`, and `excluded_ips` (`169.254.0.1` is reserved exclusively as the routed guest IPv4 link-local next-hop). For IPv6 forbidden ranges, see [Section 9](#9-ip-version-support).
- **Host Interface Recommendations:** When discovering host networks (`GET /api/v1/admin/hosts/{host}/resources`), Ognivo recommends `bridged` and `routed` for `bridge` interfaces, and `routed` and `macvlan` for `physical`, `bond`, and `vlan` interfaces.

---

## 6. Allocation Cooldown Period

- **IP Cooling Period:** Released IP allocations enter a `cooling` state (`released_at`) for a pool-configured duration (`cooldown_seconds`) before returning to general circulation. During this quarantine window, the address cannot be immediately reassigned, preventing network disruption and traffic leakage from previous instances. IP release into `cooling` happens **only** after confirmed deletion (Incus delete success, verified Incus JSON `404` from a reachable host, `instance-deleted` lifecycle event, or explicit admin confirmation via `POST /api/v1/admin/vms/{virtualMachine}/confirm-deletion`) — never on timeout, network error, or HTTP 5xx, even when `force: true` is requested.
- **Expiration & Cleanup:** `GET /api/v1/ips` does not delete rows on read and validates query parameters (`user_id`, `host_id`, `pool_id`, `ip_version` in `4`/`6`, `status` in `allocated`/`cooling`, `search`, `per_page`, `page`). Expired `cooling` rows are removed only by the scheduled `ipam:prune-cooling` command (every minute); until pruned, an expired row remains with `status: 'cooling'` and `cooldown_remaining_seconds: 0`, and `allocateIp` already treats it as reusable.
- **Allocation Ordering:** The allocations list is ordered by pool, then numerically by packed address bytes (`VARBINARY(16)`).
- **Allocation Search:** The allocations `search` filter trims whitespace and classifies the query: IPv4 terms (e.g. `10.0.0.1`, `10.0`) match `ip_string` by prefix (`term%`), hex-and-colon terms (e.g. `02:54:ab`, `2001:db8`, `fe80`) search **both** `ip_string` (normalized lower-case prefix, or canonical exact match when a full valid IPv6 address is given) and `mac_address` (case-insensitive prefix), and other text matches user `name`/`email` (as well as VM and pool names) by substring (`%term%`) with SQL `LIKE` wildcards (`%`, `_`, `\`) escaped.

---

## 7. Preflight Pool Verification

Before putting an IP pool into production, administrators can trigger a preflight check (`POST /api/v1/admin/ip-pools/{ipPool}/preflight`), which evaluates:
1. **`Host reachable`:** Authenticated mTLS reachability to the assigned host node (`GET /1.0/networks?recursion=1`).
2. **`Parent interface exists`:** Confirms the pool's `parent_interface` exists on the remote host (passes as not used in `manual` mode; fails if empty or absent on the host).
3. **`Parent interface type matches mode`:**
   - For `bridged`, **fails (blocking)** unless Incus reports type `bridge` (Linux bridge or Incus managed bridge).
   - For `macvlan`, **fails (blocking)** unless Incus reports type `physical`, `bond`, or `vlan`.
   - For `routed`, accepts `physical`, `bond`, `vlan`, or `bridge` (and passes with an advisory hint for other reported types).
   - For `manual`, passes as not applicable.
   - If Incus returns no `type` (or `unknown`), the check passes as unverifiable with a hint instructing the operator to verify the interface matches the chosen mode.
4. **`Pool range consistent`:** Validates that `first_usable` and `last_usable` (and `gateway`, when configured) fall within the CIDR subnet boundaries and `first_usable <= last_usable`.
5. **`Gateway configured`:** Enforces the mode-specific gateway policy for the pool's `ip_version`: required and valid for `bridged` and `macvlan`; required for IPv4 `/16`–`/30` and optional for IPv4 `/31`–`/32` and all IPv6 subnets in `manual` mode; optional for `routed` pools (preflight succeeds without a gateway in `routed` mode).
6. **`Host sysctl & proxy ARP` (IPv4 `routed`):** Advisory check reminding the operator that host kernel parameters (`net.ipv4.ip_forward=1`, `proxy_arp`) cannot be verified remotely via the Incus API.
7. **IPv6 Advisory Checks (`advisory: true`):** Each check item includes an `advisory` boolean. Advisory checks (`advisory: true`) emit warning hints (`ok: false, advisory: true`) and **never** cause overall preflight `ok` to become `false`:
   - **`Host IPv6 sysctls & proxy NDP` (`routed` IPv6 pools):** Lists the four required kernel sysctls (`net.ipv6.conf.all.forwarding=1`, `net.ipv6.conf.<parent>.forwarding=1`, `net.ipv6.conf.all.proxy_ndp=1`, `net.ipv6.conf.<parent>.proxy_ndp=1`) and explicitly states that **Ognivo cannot read host sysctls via the Incus API** and cannot verify host IPv6 readiness.
   - **`Upstream IPv6 & Neighbor Discovery` (`bridged` IPv6 pools):** Reminds the operator to verify upstream L2 IPv6 and Neighbor Discovery, and notes that bridged anti-spoofing (`security.ipv6_filtering` / `security.mac_filtering`) is **unverified on live Incus 6.0 LTS hardware** and is not applied to bridged NICs.
   - **`Upstream IPv6 & Neighbor Discovery` (`macvlan` IPv6 pools):** Reminds the operator to verify upstream L2 IPv6 and Neighbor Discovery, and notes that `macvlan` does not support Incus `security.*` filtering so L2 tenant isolation (port security / VLAN design) is the operator's responsibility.

> [!NOTE]
> Preflight checks do not inspect host kernel `sysctl` settings (`net.ipv4.ip_forward`, `proxy_arp`, `net.ipv6.conf.*.forwarding`, or `proxy_ndp`) because those are not exposed by the Incus REST API. For `routed` pools, verify host kernel parameters directly using [Section 1](#1-routed-network-mode-routed) and the [IPv6 Host Setup & Operations Runbook](../operations/ipv6-host-setup.md).

---

## 8. Pool Address & Free-IP Inspector

Administrators can inspect address allocations via `GET /api/v1/admin/ip-pools/{ipPool}/addresses` and the **PoolDetailModal** in the Admin UI (**Networking & IPAM** — accessible via the Eye button, clickable pool name, or `Free: N` / capacity badge on any pool card).

![IPAM Pool Address Inspector](../assets/ipam-pool-inspector.webp)

### Query Parameters & Filtering
- **`state`:** Filters addresses by effective state:
  - `all` *(default)* — for IPv4 pools, the entire usable range in numeric order; for IPv6 pools, **non-free entries only** (`allocated`, `cooling`, `excluded`)
  - `free` — available addresses ready for assignment (IPv4 only; for IPv6 pools returns HTTP `422` `FREE_LISTING_NOT_SUPPORTED_FOR_IPV6`)
  - `allocated` — currently assigned to an instance
  - `cooling` — quarantined in cooldown after release
  - `excluded` — excluded from allocation (including any dynamically excluded pool gateway)
- **`search`:** Optional IPv4 prefix filter (max 32 characters, e.g. `10.0.1.`) for IPv4 pools, or an exact IPv6 address lookup on IPv6 pools (returns that single address with effective state `free`, `allocated`, `cooling`, `excluded`, or `out_of_range`).
- **`page` & `per_page`:** 1-based page number and page size (`1`–`100`, default `50`), returning canonical `meta` pagination alongside `pool` and `data`.

### State & Performance Semantics
- **Gateway Tagging (`is_gateway`):** Addresses matching `pool.gateway` include `is_gateway: true` so operators can distinguish the dynamically excluded gateway from administrator-defined `excluded_ips` entries (the gateway itself is not stored in `excluded_ips`).
- **Expired Cooling Rows Match `utilization.free`:** Cooling allocations whose cooldown has elapsed (`cooldown_remaining_seconds === 0`, awaiting scheduled `ipam:prune-cooling` cleanup) are treated and counted as `free`, keeping the inspector aligned with `utilization.free`.
- **Bounded Enumeration (`O(page)` / `O(occupied + excluded)`):** When paginating unsearched IPv4 `all` or `free` views, the service skips over gaps between occupied/excluded addresses in `O(page)`. IPv6 ranges are never enumerated (`FREE_LISTING_NOT_SUPPORTED_FOR_IPV6` on `state=free`; non-free listing and exact lookup only).

---

## 9. IP Version Support

Ognivo supports **IPv4** and **dual-stack (`IPv4 + IPv6`)** IPAM and instance provisioning.

> [!WARNING]
> **Unverified live hypervisor/guest behavior (Invariant I12):** While IPAM, validation, API contracts, and generated `cloud-init` specs are unit- and integration-tested, live Incus 6.0 LTS hardware verification has not been completed yet:
> - **`bridged` anti-spoofing:** Bridged `security.mac_filtering`, `security.ipv4_filtering`, and `security.ipv6_filtering` semantics on unmanaged bridges.
> - **Live guest `cloud-init`:** Live guest `cloud-init` configs on Ubuntu, Debian, RHEL-family, Alpine (`version: 1` `static6`), and FreeBSD (`nuageinit` + `/etc/rc.conf.d/routing`).
> - **`macvlan` limits:** Live Incus 6.0 rejection of `limits.ingress` / `limits.egress` on `macvlan` NICs for VMs and containers.
> - **Routed containers:** Routed container IPv6 default gateway (`fe80::1`) retention across guest images.
> - **Routed IPv6 end-to-end:** End-to-end routed IPv6 host sysctl forwarding, `proxy_ndp`, `ipv6.neighbor_probe`, and external reachability.
>
> See the [IPv6 Host Setup & Operations Runbook](../operations/ipv6-host-setup.md) before enabling IPv6 pools in production.

### Dual-Stack Model & Request Contract
- **Dual-Stack Only (IPv4 Mandatory):** `POST /api/v1/vms` accepts an optional `ip_families` array:
  - Omitted or `[4]` → provisions an IPv4-only instance (unchanged legacy behavior).
  - `[4, 6]` → provisions a dual-stack instance on a single `eth0` NIC carrying one shared MAC address across both allocations.
  - `[6]` → rejected with HTTP `422` (`IPV6_ONLY_NOT_SUPPORTED`).
- **No Feature Flag:** There is no global IPv6 toggle; dual-stack provisioning appears automatically on a compute node once the node has at least one active IPv6 pool with free capacity (`ip_families_available` includes `6`) paired with a compatible active IPv4 pool. In the **Deploy Instance** modal (`CreateVmModal`), the collapsible **Network** section is rendered only when the selected node (or at least one active node in auto-placement) reports `ip_families_available` including `6`.
- **Compatible Pool Pairing:** For dual-stack provisioning, Ognivo selects the first compatible `(IPv4 pool, IPv6 pool)` pair on the host sharing the same `network_mode` and `parent_interface` (or both `manual`), skipping `manual` and `macvlan` pairs when plan bandwidth limits are set. If no compatible pair has free addresses, provisioning fails atomically with HTTP `422` (`IPV6_POOL_UNAVAILABLE`) without silently downgrading to IPv4-only.

### Pool Immutability & IPv6 Address Policy
- **`ip_version` Immutable Forever:** `POST /api/v1/admin/ip-pools` accepts `ip_version` (`4` or `6`, defaulting to `4`). Once created, `ip_version` can **never** be changed, even when the pool has zero allocations.
- **Prefix Limits:**
  - `routed` and `manual`: `/48` to `/128`.
  - `bridged` and `macvlan`: `/48` to `/126` (`/127` and `/128` are rejected with HTTP `422`).
- **Allowed & Forbidden Ranges:**
  - **Allowed:** Global Unicast (`2000::/3`), Unique Local Addresses (ULA, `fc00::/7`), and documentation prefixes. Host bits may be set on input and are normalized to the canonical network address on save.
  - **Forbidden** (rejected for pool CIDR, `first_usable`, `last_usable`, `excluded_ips`, and allocations): unspecified (`::/128`), loopback (`::1/128`), multicast (`ff00::/8`), link-local (`fe80::/10`), and IPv4-mapped (`::ffff:0:0/96`).
- **Default Usable Range Rules (No Broadcast Concept):**
  - `/48`–`/64` (RFC 2526): `network + 1 .. last - 128` (reserves the top 128 subnet-router/anycast IDs).
  - `/65`–`/126`: `network + 1 .. last`.
  - `/127` (RFC 6164): both addresses usable (`network .. last`).
  - `/128`: single address usable (`network .. network`).
- **Exclusions & DNS:**
  - `excluded_ips` accepts single addresses matching the pool's family (up to `config('network.max_excluded_ips', 1024)` entries, configurable via `NETWORK_MAX_EXCLUDED_IPS`).
  - Default DNS servers when a pool omits `dns_servers`: `1.1.1.1`, `8.8.8.8` (IPv4) and `2606:4700:4700::1111`, `2001:4860:4860::8888` (IPv6). Dual-stack instances receive the de-duplicated ordered union (IPv4 DNS first, then IPv6 DNS). `dns_servers` on a pool may mix IPv4 and IPv6 resolvers.

### Gateway Rules by Mode (IPv6)
| Mode | IPv6 `gateway` Requirement | Allowed Values & IPAM Behavior |
| :--- | :--- | :--- |
| `routed` | Optional | Must be a valid global/ULA IPv6 address inside the pool CIDR (not the network address for `/48`–`/126`). Acts solely as an IPAM reservation (dynamically excluded if inside usable range); routed guests always use `fe80::1` with `on-link: true`. |
| `bridged` | **Required** | Global/ULA IPv6 address inside the pool CIDR (not the network address), **or** a link-local address in `fe80::/10`. Link-local gateways are not subject to IPAM exclusion. Immutable once allocations exist. |
| `macvlan` | **Required** | Same as `bridged`. Immutable once allocations exist. |
| `manual` | Optional | If supplied, same address rules as `bridged` (global/ULA inside CIDR or `fe80::/10`). |

### Quotas, Utilization, Inspector & Static `accept-ra`
- **Quota (`max_ips`):** Per-user `max_ips` counts **allocated IP addresses**, not VMs. A dual-stack VM consumes **2** quota units (1 IPv4 + 1 IPv6).
- **Capped Utilization Metrics:** Because IPv6 subnets such as `/64` (`2^64` addresses) exceed 64-bit signed integers and JavaScript's `Number.MAX_SAFE_INTEGER` (`9007199254740991`), pool utilization reports `total` and `free` capped at `9007199254740991` with `capped: true` when real capacity exceeds that ceiling, and computes an exact boolean `has_free` for provisioning and UI availability checks.
- **IPv6 Pool Inspector:** On IPv6 pools, `GET /api/v1/admin/ip-pools/{ipPool}/addresses`:
  - Rejects `state=free` with HTTP `422` (`FREE_LISTING_NOT_SUPPORTED_FOR_IPV6`).
  - Returns **non-free entries only** (`allocated`, `cooling`, `excluded`) for `state=all`.
  - Supports exact single-address lookup when `search` is a complete valid IPv6 address (returning its state: `free`, `allocated`, `cooling`, `excluded`, or `out_of_range`).
- **Static IPAM `accept-ra` Default:** Guest network configurations set `accept-ra: false` by default (`config('network.ipv6_accept_ra', false)`, configurable via `NETWORK_IPV6_ACCEPT_RA`) so guests rely strictly on static IPAM addressing rather than Router Advertisements.

### Out of Scope
The following are **not** supported in Ognivo's IPv6 implementation:
- IPv6-only VMs (`ip_families: [6]`)
- SLAAC-, DHCPv6-, or Router Advertisement-managed IPAM
- Prefix Delegation (PD) or per-VM `/64` routed subnets
- Multiple addresses per IP family on a single VM
- IPv6 address ranges in `excluded_ips`
- Per-tenant IPv6 subnets, reverse DNS (PTR) management, firewall/ACL rule management, or a host agent for remote `sysctl` verification

For hypervisor kernel settings, upstream routing, L2 anti-spoofing notes, and troubleshooting commands, see the [IPv6 Host Setup & Operations Runbook](../operations/ipv6-host-setup.md).
