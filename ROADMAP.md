
# Ognivo Roadmap

Ognivo is evolving into a complete, extensible control plane for VPS hosting and infrastructure management built on Incus.

This roadmap outlines the project's current development priorities and planned improvements across storage, compute, automation, and networking.

Development priorities may change based on technical requirements, community feedback, and project direction. No delivery dates are guaranteed.

## Current Priorities

### Storage & Backups

- **Storage Pool Selection:** Allow administrators to select and configure the Incus storage pool used for VM and container provisioning, with support for node-specific storage configuration and capacity awareness.
- **Expanded Backup Targets:** Extend the existing `BackupTargetInterface` with additional backup destinations and storage backends, enabling remote and off-site backups, configurable retention policies, and more flexible backup strategies.

### Compute & GPU Management

- **GPU Management:** Introduce GPU resource management through Incus, including:
    - GPU device discovery and availability tracking.
    - GPU allocation and assignment to virtual machines.
    - GPU passthrough support.
    - Resource visibility and management for administrators.
    - Tenant-aware GPU allocation and resource limits.

### External API & Automation

- **External VM Lifecycle API:** Extend the External Integration API to provide complete VM lifecycle management for external systems and automation platforms.

  Planned operations include:
    - Start virtual machines.
    - Stop virtual machines.
    - Suspend virtual machines.
    - Delete virtual machines.
    - Retrieve VM status and operation results.

  API operations will build on the existing service-token authentication and authorization model, with tenant isolation, scoped permissions, idempotency protection, and audit logging.

  This will enable integrations with billing platforms, hosting automation systems, and third-party management tools.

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

## Roadmap Policy

- This document describes planned development, not guaranteed delivery commitments.
- Features may be reprioritized, redesigned, or removed as the project evolves.
- Completed features will be documented in [CHANGELOG.md](CHANGELOG.md).
- Current implementation details and installation instructions are maintained in [README.md](README.md).

