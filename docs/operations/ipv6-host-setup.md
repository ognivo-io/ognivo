# IPv6 Host Setup & Operations Runbook

Operator runbook for preparing Incus 6.0+ LTS hypervisor hosts and upstream networks for **dual-stack (`IPv4 + IPv6`)** Ognivo instances.

> [!WARNING]
> **IPv6 is not fully tested end-to-end:** Because routable public IPv6 addresses were not available in the test environment, only guest-side static assignment and routing have been verified on live Incus 6.x (`bridged`, Ubuntu 24.04 VM: guest receives the static IPv6 address with `accept-ra: false`, installs `default via <gateway> dev eth0 proto static`, and transitions to `observed` in Ognivo). The following behaviors remain **unverified** on live hardware:
> - **External IPv6 reachability:** End-to-end public IPv6 traffic across upstream routers/ISPs.
> - **`bridged` anti-spoofing:** Exact Incus semantics of `security.mac_filtering`, `security.ipv4_filtering`, and `security.ipv6_filtering` on **unmanaged** bridges with statically assigned addresses, and their effect on tenant Router Advertisements. Ognivo does **not** currently apply these keys automatically.
> - **Live guest `cloud-init` (other OS families):** End-to-end guest boot and IPv6/dual-stack configuration across Debian, RHEL-family, Alpine (`version: 1` `static6`), and FreeBSD (`nuageinit` + `/etc/rc.conf.d/routing`) images.
> - **`macvlan` limits:** Live Incus 6.0 confirmation that `limits.ingress` / `limits.egress` are rejected on `macvlan` NICs for both VMs and containers.
> - **Routed containers:** Whether Incus retains its automatically installed `fe80::1` IPv6 default gateway inside routed containers when `cloud-init.network-config` configures IPv4-only vs. dual-stack.
> - **Routed IPv6 end-to-end:** Live routed IPv6 host packet forwarding, `proxy_ndp`, `ipv6.neighbor_probe` behavior, and external reachability over a real parent interface.

---

## 1. Routed IPv6 Host Sysctls (`routed` Mode)

Because Ognivo communicates with hypervisor hosts over the Incus REST API and **cannot read or modify host kernel `sysctl` parameters**, operators must configure IPv6 forwarding and Neighbor Discovery proxying directly on every compute node hosting `routed` IPv6 pools.

### Required Kernel Parameters

Replace `<parent>` with the exact `parent_interface` configured on the IP pool (for example `eno1` or `bond0`):

```ini
# /etc/sysctl.d/99-ognivo-ipv6.conf
net.ipv6.conf.all.forwarding = 1
net.ipv6.conf.<parent>.forwarding = 1
net.ipv6.conf.all.proxy_ndp = 1
net.ipv6.conf.<parent>.proxy_ndp = 1
```

Apply persistently:

```bash
sudo tee /etc/sysctl.d/99-ognivo-ipv6.conf <<'EOF'
net.ipv6.conf.all.forwarding = 1
net.ipv6.conf.eno1.forwarding = 1
net.ipv6.conf.all.proxy_ndp = 1
net.ipv6.conf.eno1.proxy_ndp = 1
EOF

sudo sysctl --system
```

> [!NOTE]
> If your host uses multiple uplink interfaces for different `routed` IPv6 pools, add `net.ipv6.conf.<iface>.forwarding = 1` and `net.ipv6.conf.<iface>.proxy_ndp = 1` for each parent interface. Note that enabling `net.ipv6.conf.all.forwarding=1` disables SLAAC (`accept_ra`) on host interfaces unless `net.ipv6.conf.<iface>.accept_ra=2` is explicitly set—ensure the host's own uplink IPv6 addressing is static or configured with `accept_ra=2` so host connectivity is not lost on reload.

### Upstream Subnet Routing Requirement

For `routed` IPv6 instances to be reachable externally:
- **Routed prefix (recommended):** Your upstream provider or router must route the pool's IPv6 prefix (for example `2001:db8:100::/64`) to the hypervisor host's link-local or global uplink address as next-hop.
- **On-link prefix:** When the IPv6 prefix is on-link with `<parent>`, `proxy_ndp=1` allows the host kernel to answer Neighbor Solicitations on behalf of guest `/128` routes added by Incus (*unverified on live Incus 6.0 LTS hardware*).
- **Host Firewall (`ip6tables` / `nftables`):** Ensure the `FORWARD` chain permits traffic between `<parent>` and Incus virtual interfaces (`veth*` / `tap*`) and does **not** drop ICMPv6 Neighbor Discovery (types `135` Neighbor Solicitation and `136` Neighbor Advertisement).

---

## 2. Upstream Requirements per Network Mode

| Mode | Host & Upstream Requirements | Notes |
| :--- | :--- | :--- |
| **`routed`** | Enable `net.ipv6.conf.all.forwarding=1`, `net.ipv6.conf.<parent>.forwarding=1`, `net.ipv6.conf.all.proxy_ndp=1`, and `net.ipv6.conf.<parent>.proxy_ndp=1`. Ensure the upstream router routes the pool prefix to the host (or Neighbor Discovery reaches the host on-link) and host `FORWARD` firewall rules allow IPv6 + ICMPv6. | Guests receive `/128` and use `fe80::1` (`on-link: true`) as default gateway; optional pool `gateway` is IPAM-only. *Live guest `cloud-init`, routed container gateway retention, and routed IPv6 end-to-end are unverified on live Incus 6.0 LTS hardware.* |
| **`bridged`** | `parent_interface` must be a Linux bridge (`br0`) or Incus managed bridge (`incusbr0`). The bridged Layer 2 domain must carry IPv6 and Neighbor Discovery (ICMPv6 types 135/136) to the configured pool `gateway` (global/ULA inside CIDR or `fe80::/10`). | On Incus managed bridges, avoid overlapping SLAAC/DHCPv6 ranges with Ognivo static IPAM. Guest `cloud-init` sets `accept-ra: false` by default (`NETWORK_IPV6_ACCEPT_RA=false`). *Live guest configs & bridged anti-spoofing are unverified on live Incus 6.0 LTS hardware.* |
| **`macvlan`** | `parent_interface` must be a `physical`, `bond`, or `vlan` interface. Upstream switch ports must allow multiple source MAC addresses behind the host NIC, and the L2 segment must carry IPv6 and Neighbor Discovery to the pool `gateway`. | By Linux `macvlan` kernel design, the hypervisor host cannot communicate directly with `macvlan` guests over the shared parent interface. Bandwidth limits are not applicable (`NETWORK_LIMIT_NOT_SUPPORTED_MODE`; *unverified on live Incus 6.0 LTS hardware*). *Live guest configs are unverified on live Incus 6.0 LTS hardware.* |
| **`manual`** | Operator provisions NICs, upstream routing (e.g., BGP, OVN, or custom profiles), and guest IPv6 configuration out-of-band. | Ognivo tracks IPAM allocations only and omits `eth0` NIC injection and `cloud-init.network-config`. |

---

## 3. Anti-Spoofing & L2 Security Notes

> [!CAUTION]
> **Rogue RA and NDP/IP spoofing risk on shared L2 segments (`bridged` and `macvlan`):** Without Layer 2 source filtering or switch-level isolation, a tenant on a shared broadcast domain can send forged Router Advertisements (RA), spoof Neighbor Discovery Protocol (NDP) Neighbor Advertisements, or impersonate another tenant's IPv6 or MAC address.

- **`bridged` mode:** Incus provides `security.mac_filtering`, `security.ipv4_filtering`, and `security.ipv6_filtering` on `bridged` NICs, **but their exact behavior on unmanaged Linux bridges with statically configured NIC addresses is unverified on live Incus 6.0 LTS hardware**. Until live hardware testing confirms safe behavior, Ognivo does **not** set `security.*_filtering` keys or `ipv4.address` / `ipv6.address` on `bridged` NICs. Operators running untrusted multi-tenant workloads on `bridged` pools should enforce host-level bridge filtering (`ebtables` / `nftables` `bridge` family) or isolate tenants on dedicated VLANs.
- **`macvlan` mode:** Incus does **not** support `security.*` filtering on `macvlan` NICs. Layer 2 tenant isolation—such as upstream switch port security, private VLANs (PVLAN), per-tenant VLANs, and **RA Guard** on upstream switches—is strictly the operator's responsibility.
- **`routed` mode:** Point-to-point Layer 3 routing with host-side `/128` routes isolates guests from sharing an L2 broadcast domain with other tenants' uplinks.

---

## 4. Verification & Troubleshooting Commands

Run these commands directly on the Incus compute node (substituting `<parent>` and `<instance>`).

### Verify Kernel Sysctls (`routed`)
```bash
sysctl \
  net.ipv6.conf.all.forwarding \
  net.ipv6.conf.<parent>.forwarding \
  net.ipv6.conf.all.proxy_ndp \
  net.ipv6.conf.<parent>.proxy_ndp
```
All four values must return `1`.

### Inspect Host IPv6 Routes & Neighbor Proxy Entries
```bash
# Verify upstream default route and per-instance /128 routed entries
ip -6 route show

# Verify IPv6 neighbors and kernel proxy_ndp entries
ip -6 neigh show
ip -6 neigh show proxy
```

### Inspect Incus Instance Config & Guest State
```bash
# List instances and observed IPv6 addresses
incus list

# Inspect generated NIC device and cloud-init.network-config
incus config show <instance>

# Inspect live addresses and routes inside a running guest (requires agent/exec)
incus exec <instance> -- ip -6 addr show
incus exec <instance> -- ip -6 route show
```

### Common Failure Causes

| Symptom | Likely Cause | What to Check |
| :--- | :--- | :--- |
| Guest has IPv6 address, but external traffic times out (`routed`) | Missing `proxy_ndp` or `forwarding` sysctl, or upstream router is not routing the prefix to the host | Check all four `sysctl` keys on `<parent>` and `all`; verify upstream static/BGP route to the node and `ip -6 neigh show proxy`. |
| Guest reaches host or neighbor, but external packets are dropped | Host firewall (`nftables` / `ip6tables` / `ufw`) blocking `FORWARD` or ICMPv6 ND | Permit `FORWARD` traffic for `<parent>` and Incus interfaces, and allow ICMPv6 Neighbor Solicitation/Advertisement (`135`/`136`). |
| Instance stays in `waiting` / `unverified` for `ipv6_network_status` | Guest `cloud-init` failed, image lacks `cloud-init`, or guest interface did not bring up the static `/128` or `/<prefix>` address | Inspect `incus config show <instance>`, check guest `/var/log/cloud-init*.log`, and verify `ip -6 addr show` inside the guest (*note: live guest `cloud-init` verification across OS images is unverified on live Incus 6.0 LTS hardware*). |
| `bridged` / `macvlan` guest receives an unexpected SLAAC address or wrong gateway | Upstream router or Incus managed bridge is sending Router Advertisements while guest `accept-ra` is enabled, or `accept-ra: false` is ignored by the guest renderer | Check `NETWORK_IPV6_ACCEPT_RA` (`config('network.ipv6_accept_ra', false)`), disable conflicting Incus/upstream RAs, and test `incus exec <instance> -- ip -6 route`. |
| `macvlan` guest cannot ping the hypervisor host's own IPv6 address | Expected Linux `macvlan` kernel limitation | Host-to-guest communication over the same `macvlan` parent is blocked by design; test reachability from an external host or upstream gateway instead. |

---

## Related Documentation

- [Network Modes & Host IPAM Architecture](../features/networking.md)
- [Compute Node Setup Guide](../getting-started/compute-node-setup.md)
- [Manual Incus Network Tests](../testing/manual-incus-network-tests.md)
