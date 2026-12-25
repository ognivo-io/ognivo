
# Ognivo Roadmap

Ognivo is evolving into a complete, extensible control plane for VPS hosting and infrastructure management built on Incus.

This roadmap outlines the project's current development priorities and planned improvements across storage, compute, automation, and networking.

Development priorities may change based on technical requirements, community feedback, and project direction. No delivery dates are guaranteed.

## Current Priorities

### Installation & Onboarding

- **One-Command Installer (`install.sh`):** Provide a `curl`-installable deployment script with prerequisite validation, secure secret generation, `.env.production` scaffolding, TLS/domain configuration, initial administrator account creation, and guided Docker Compose startup.
- **First-Run Setup Wizard:** Introduce a browser-based initial setup wizard on fresh installations to configure core panel settings (SMTP, security defaults), onboard and verify the first Incus compute node, and guide initial image catalog and IP pool setup.

### Storage & Backups

- **Expanded Backup Targets:** Extend the existing `BackupTargetInterface` with additional backup destinations and storage backends, enabling remote and off-site backups, configurable retention policies, and more flexible backup strategies.

### Compute & GPU Management

- **GPU Management:** Introduce GPU resource management through Incus, including:
    - GPU device discovery and availability tracking.
    - GPU allocation and assignment to virtual machines.
    - GPU passthrough support.
    - Resource visibility and management for administrators.
    - Tenant-aware GPU allocation and resource limits.

## Future Networking Enhancements

### IPv6 Support

Expand IPv6 capabilities to support more flexible and modern network configurations.

- **IPv6-Only Networking:** Support provisioning and operating instances with IPv6-only network configurations, without requiring IPv4 connectivity.
- **SLAAC and DHCPv6:** Add automatic IPv6 address configuration and assignment through Stateless Address Autoconfiguration (SLAAC) and DHCPv6.
- **IPv6 Prefix Delegation:** Support delegated IPv6 prefixes, including per-VM routed subnets (such as `/64`), for customers requiring independently routable IPv6 networks.

## Planned Improvements

### API & Integrations

- **Public API Access:** Expand API authentication and access management with user-managed personal API tokens, granular permissions, per-token rate limiting, and token revocation.
- **Additional Infrastructure Integrations:** Continue expanding the extension ecosystem and provider integrations for DNS, billing, notifications, storage, and infrastructure automation.

### Resource Management

- **Shared-Backing Capacity Deduplication:** Optional capacity grouping for multiple Incus storage pools backed by the same physical filesystem, zpool, or volume group to prevent double-counted free space.
- **Storage Classes & Advanced Scheduling:** Optional storage pool tiers (`storage_class`) mapped to VPS plans, along with richer cross-node placement and scheduling policies.
- **Cluster-Wide Operational Visibility:** Aggregated node health summaries and proactive operational alerting for administrators.

## Under Consideration

The following items are not currently scheduled, but are desirable candidates for future exploration:

- **Instance QoS & I/O Telemetry:** Agentless, Incus-native disk IOPS/bandwidth limits and workload prioritization where supported by the instance type and storage backend, along with corresponding I/O telemetry visibility.
- **System Notifications:** Built-in system and operational notifications for administrators and tenants (such as host/drift alerts, quota warnings, maintenance notices, and workload events), with optional multi-channel delivery through `NotificationChannelInterface`.
- **Incus 7.0 LTS Capabilities:** Progressive, per-node adoption of Incus 7.0 LTS features while keeping Incus 6.0 LTS as the baseline supported version—gated through server version and authenticated API-extension detection.
- **Custom Volume Snapshots & Migration:** Add snapshot, clone, and cross-pool/cross-node migration workflows for attachable custom storage volumes (complementing existing [storage pools, custom volumes](docs/features/storage.md), and [instance snapshot safeguards](docs/features/snapshots.md)).

## Roadmap Policy

- This document describes planned development, not guaranteed delivery commitments.
- Features may be reprioritized, redesigned, or removed as the project evolves.
- Completed features will be documented in [CHANGELOG.md](CHANGELOG.md).
- Current implementation details and installation instructions are maintained in [README.md](README.md).

