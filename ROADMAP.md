
# Ognivo Roadmap

Ognivo is evolving into a complete, extensible control plane for VPS hosting and infrastructure management built on Incus.

This roadmap outlines the project's current development priorities and planned improvements across storage, compute, automation, and networking.

Development priorities may change based on technical requirements, community feedback, and project direction. No delivery dates are guaranteed.

## Current Priorities

### Storage & Backups

- **Storage Pool Selection:** Allow administrators to select and configure the Incus storage pool used for VM and container provisioning, with support for node-specific storage configuration, storage driver metadata awareness (enabling storage-aware QoS checks), and capacity awareness.
- **User-Attachable Storage Volumes:** Allow tenants to create, resize, attach, detach, and manage persistent Incus custom storage volumes (`block` for KVM VMs and `filesystem` for containers and VMs) within their isolated projects, integrated with node storage pools, quotas, and existing `storage.volume_*` domain events.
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

- Improve resource capacity tracking and visibility across compute nodes.
- Enhance resource allocation and scheduling.
- Improve operational visibility and monitoring for administrators.

## Under Consideration

The following items are not currently scheduled, but are desirable candidates for future exploration:

- **Instance QoS & I/O Telemetry:** Agentless, Incus-native disk IOPS/bandwidth limits and workload prioritization where supported by the instance type and storage backend, along with corresponding I/O telemetry visibility.
- **System Notifications:** Built-in system and operational notifications for administrators and tenants (such as host/drift alerts, quota warnings, maintenance notices, and workload events), with optional multi-channel delivery through `NotificationChannelInterface`.
- **Incus 7.0 LTS Capabilities:** Progressive, per-node adoption of Incus 7.0 LTS features while keeping Incus 6.0 LTS as the baseline supported version—gated through server version and authenticated API-extension detection.

## Roadmap Policy

- This document describes planned development, not guaranteed delivery commitments.
- Features may be reprioritized, redesigned, or removed as the project evolves.
- Completed features will be documented in [CHANGELOG.md](CHANGELOG.md).
- Current implementation details and installation instructions are maintained in [README.md](README.md).

