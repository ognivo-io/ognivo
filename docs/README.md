# Ognivo Documentation Hub

Welcome to the **Ognivo** technical documentation. All guides are organized into six categories. For a short overview of the project, see the [main README](../README.md).
---

## 1. Getting Started (`docs/getting-started/`)
- **[Installation Guide](getting-started/installation.md)** - Requirements, cloning the repository, development and production installs, TLS certificates, firewall, connecting the first Incus node, verification, updating, removal, and installation troubleshooting.
- **[First-Run Setup Wizard](getting-started/setup-wizard.md)** - 6-step `/admin/setup` wizard for platform settings, SMTP, image catalog, compute nodes, default quota group, registration gating, and backup reminders.
- **[Quickstart Guide](getting-started/quickstart.md)** - Prerequisites, generating `.env` secrets, and starting Development or Production in minutes.
- **[Development Environment](getting-started/development.md)** - Docker service layout, hot reloading, seeded demo data (accounts, quota tiers, nodes, images, IP pool, instances), and local ports.
- **[Compute Node Setup](getting-started/compute-node-setup.md)** - Prepare a dedicated Linux server as an Incus hypervisor host (KVM checks, genisoimage, sysctl, NAT/firewall rules, remote API).

## 2. Architecture & Security (`docs/architecture/`)
- **[System Architecture Overview](architecture/overview.md)** - High-level topology, Backend Eloquent models & services, Next.js 16 App Router architecture, API endpoint map, Reverb WebSockets, and lifecycle sequence diagrams.
- **[Security & Tamper-Evident Audit Log](architecture/security-and-audit.md)** - Defense-in-depth controls, mTLS key protection, strict MySQL privilege separation, SHA-256 hash-chain + HMAC sealing, PII pseudonymisation, and HMAC key rotation.

## 3. Features & Subsystems (`docs/features/`)
- **[Host Onboarding & mTLS Certificates](features/host-onboarding.md)** - Preparing the Incus/LXD host, panel X.509 client certificate lifecycle, single-use trust tokens, pre-trusted certificate setup, certificate and public-key pinning, and connection verification states.
- **[Storage Pools & Custom Volumes](features/storage.md)** - Auto-discovered per-node storage pools, usage roles, deterministic instance placement, physical fill cutoffs, custom storage volumes, `pool_mismatch` and volume drift detection, and LXD experimental boundary.
- **[OS Images](features/images.md)** - The image catalog (allowlist), per-type capability profiles (`container` / `virtual-machine`), image fields and Incus aliases, per-node image selection and auto-attach, impact preview before detaching, and what happens to existing instances when images change.
- **[Instance Access & SSH Keys](features/instance-access.md)** - Exec-first (`container` and `has_agent` VMs) vs. `cloud-init` fallback credential delivery, one-time password reveal, customer SSH key vault (`/ssh-keys`), optional OpenSSH setup (`ssh_server`), post-creation password reset and key sync, reinstall re-provisioning, custom tenant cloud-init gating (`allow_tenant_cloud_init`), sectioned create-instance UI, and secret boundaries.
- **[Network Modes & Host IPAM](features/networking.md)** - Routed (`routed`), Bridged (`bridged`), Macvlan (`macvlan`), and Manual (`manual`) IPv4 and IPv6 subnet pools, dual-stack provisioning, pool address/free-IP inspection, required hypervisor `sysctl` / Proxy ARP / Proxy NDP and bridge/NIC requirements, preflight pool verification, and IP version support.
- **[Interactive Web Terminal](features/console.md)** - `xterm.js` terminals through the `console-proxy`, the `exec` and serial `console` drivers, single-use Redis tickets, session limits and idle timeout, the read-only boot log, and strict tenant privacy isolation.
- **[Virtual Machine Snapshots](features/snapshots.md)** - Point-in-time VM/container snapshots, state machine, concurrency locks, storage-pool safeguards (ZFS `remove_snapshots`, `dir` free-space checks, physical fill cutoff), quota enforcement, REST API, and `BackupTargetInterface` extension points.
- **[Instance Metrics](features/metrics.md)** - Per-instance historical telemetry (`1h`–`30d`), `METRICS_ENABLED` flag, `incus-agent` requirements, single-node VictoriaMetrics storage (`METRICS_RETENTION_DAYS=35`), `metrics-network` isolation, capacity sizing, and volume backups.
- **[Two-Factor Authentication (2FA)](features/two-factor-authentication.md)** - Optional per-user 2FA with TOTP (RFC 6238, recommended, local SVG QR) and synchronous SMTP Email codes, one-time recovery codes, pending-state login isolation, `session_version` invalidation, impersonation blocking, admin & Artisan reset, and secret redaction.
- **[VPS Plans & Online Plan Changes](features/plans.md)** - Versioned VPS plan catalog (`draft` / `published` / `archived`, immutable versions), online plan-change flow, disk scale-up rules, network bandwidth limits, and custom-to-plan assignment.

## 4. Operations & Reference (`docs/operations/`)
- **[Production Deployment](operations/production.md)** - Building self-contained images, startup safety enforcement, creating the initial administrator, and installing real TLS certificates.
- **[Configuration Reference](operations/configuration.md)** - Environment variable dictionary with code defaults and production example values, terminal settings, Reverb WebSocket split flow, healthchecks, production safety checks, and `APP_KEY` rotation procedure.
- **[Commands Reference](operations/commands.md)** - Makefile targets, native Docker Compose commands, Laravel Artisan CLI (setup, hypervisor, audit), scheduled tasks and background daemons, and MySQL/Redis container inspection.
- **[IPv6 Host Setup & Operations Runbook](operations/ipv6-host-setup.md)** - Routed IPv6 host `sysctl` settings (`forwarding`, `proxy_ndp`), upstream requirements per network mode, L2 anti-spoofing notes, verification commands, and unverified live-hardware caveats.
- **[VPS Plan Change Reconciliation Runbook](operations/vps-plan-reconciliation.md)** - Triage and manual resolution (`complete`, `fail`, `retry`) for `reconciliation_required` plan changes, `vps:reconcile-plan-changes` scheduled sweep, and `config/vps.php` timings.
- **[Drift Reconciliation Runbook](operations/drift-reconciliation.md)** - Admin `/admin/drift` workflow, all VM and custom volume drift kinds and severity tiers, targeted Incus live re-check, `sync-state`, guarded manual resolve, `confirm-deletion`, API contract, and impersonation protections.
- **[Troubleshooting](operations/troubleshooting.md)** - Solutions for common configuration, port binding, database credential, and Nginx reverse-proxy issues.

## 5. Testing & Quality Assurance (`docs/testing/`)
- **[Automated Testing & Static Analysis](testing/automated-testing.md)** - Running SQLite unit tests, MySQL 8.4 + Redis 7 integration tests, PHPStan Level 10, Psalm ErrorLevel 1, and frontend checks.
- **[Manual QA & API Verification](testing/manual-qa.md)** - End-to-end browser verification scenarios and ready-to-use `curl` API commands.
- **[Manual Incus Network Tests](testing/manual-incus-network-tests.md)** - Hands-on runbook for testing routed, bridged, macvlan, and manual IP pools against a real Incus host.

## 6. Extension Points & Developer Guides (`docs/extensions/`) — *Experimental*

> **Status: Experimental** — Extension points and external integrations are experimental unless a specific contract or event is explicitly marked as stable.

- **[Extension Architecture & Manifest](extensions/index.md)** - Architecture overview, `ognivo-extension.json` manifest specification, Composer PSR-4 discovery via `ExtensionRegistry`, and `/api/v1/extensions` API.
- **[Domain Events Catalog](extensions/events-catalog.md)** - Transaction-safe event dispatching (`ShouldDispatchAfterCommit`), payload schemas, 18 stable core events (including `instance.resized` plan-change keys and `access.service_token_revoked`), and 14 `@experimental` `vps.plan.*` / `vps.plan.version.*` / `vps.plan_change.*` events.
- **[Service Contracts](extensions/service-contracts.md)** - Stable `BackupTargetInterface` plus `@experimental` interfaces (`DnsProviderInterface`, `NotificationChannelInterface`, `BillingProviderInterface`, `VpsPlanChangeAuthorizerInterface`, `VpsProvisioningAuthorizerInterface`) and container binding.
- **[Frontend Slots & Theming](extensions/frontend-slots.md)** - `@experimental` UI slot registry (`slotRegistry.ts`, including `vps.plan.card` and `vps.plan.change.preview`), navigation registry, and theme token customizations.
- **[Webhooks & Service Tokens](extensions/webhooks-and-tokens.md)** - HMAC-SHA256 webhook delivery, retry policies, and `srv_` service tokens with scoped abilities and system audit logging.
- **[External Integration API (FOSSBilling & WHMCS)](integrations/external-api.md)** - Scoped Bearer `ServiceToken` authentication, `/api/v1/external/*` endpoints (including custom storage volumes), `TokenAbility` scopes, per-token rate limits, and `/docs/external-api`.
- **[Idempotency Engine](extensions/idempotency.md)** - `Idempotency-Key` header, request fingerprinting, atomic locks, and replay responses.
- **[Stability Policy](extensions/stability-policy.md)** - SemVer contract freeze from 1.0.0, deprecation cycle, and breaking change guarantees.

---

## API Reference

The interactive OpenAPI documentation is served by a running panel at `/docs/api` (first-party web API) and `/docs/external-api` (external integration API, e.g. `http://localhost/docs/api` and `http://localhost/docs/external-api` in development).

## Project Files

- [README](../README.md) - Project overview, features, and installation summary.
- [CHANGELOG](../CHANGELOG.md) - Release history and roadmap.
- [CONTRIBUTING](../CONTRIBUTING.md) - How to contribute.
- [SECURITY](../SECURITY.md) - How to report a vulnerability.
- [CODE_OF_CONDUCT](../CODE_OF_CONDUCT.md) - Community standards.