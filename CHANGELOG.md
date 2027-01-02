# Changelog

All notable changes to **Ognivo** are documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

### Added
- **Plan-Versioned Automatic Snapshots:** Added daily/weekly automatic snapshot policies (`1–14` retained) per VPS plan version, isolated from manual snapshot quotas, with hourly scheduling (`snapshots:run-scheduled`), automatic pruning, plan-change warnings, and UI filters/controls.
- **Production Installer (`install.sh`) & Setup Wizard (`/admin/setup`):** Added production-only [`install.sh`](install.sh) (interactive and `UNATTENDED=1` modes, preflight checks, idempotent reruns, TLS certificate generation, initial admin creation), a 6-step resumable `/admin/setup` GUI wizard, optional registration email verification (`registration_verification_enabled`), and [`docs/getting-started/setup-wizard.md`](docs/getting-started/setup-wizard.md).
- **Tenant Custom Resources & Mode-Isolated Resizing:** Added admin-controlled `allow_tenant_custom_resources` setting (default `false`) allowing non-admins to deploy and resize custom-sized instances subject to quotas, with strict `plan ↔ plan` and `custom ↔ custom` mode isolation.
- **Account Restriction & Administrative Instance Suspension:** Added multi-source policy locks (`admin`, `external`, `account`), dedicated admin and external suspend/unsuspend endpoints with optional reason/note metadata, immediate console/session revocation, and automatic hypervisor convergence.
- **Per-Node Storage Pool Discovery & Safeguards:** Added automatic discovery and editing of per-node storage pools (`/nodes` drawer, default pool selection, overcommit and physical usage cutoffs, ZFS `refquota` advisory, and non-CoW `dir` snapshot free-space checks), plus [`docs/features/storage.md`](docs/features/storage.md).
- **External Volume API & Drift Reconciliation:** Added `volumes:read` / `volumes:write` external API endpoints (`/api/v1/external/volumes*`), hourly `volumes:sync` drift reconciliation, and audited admin volume deletion confirmation.
- **Optional Per-User Two-Factor Authentication (2FA):** Added TOTP (recommended, local SVG QR) and Email Verification Code (gated on configured SMTP), 8 single-use recovery codes, admin/CLI reset (`auth:reset-2fa`), hourly code pruning (`auth:prune-two-factor-codes`), and [`docs/features/two-factor-authentication.md`](docs/features/two-factor-authentication.md).
- **Admin Drift Management UI & Live Re-check:** Added `/admin/drift` workspace with severity-tiered sidebar badges, live hypervisor existence re-checks, state sync, audited manual resolution, and [`docs/operations/drift-reconciliation.md`](docs/operations/drift-reconciliation.md).

### Changed
- Enforced read-only tenant access (`403`) on administratively suspended VMs and unified user suspension to immediately invalidate sessions, revoke tokens, close active consoles, and lock non-deleted workloads (reactivation unlocks only account-level locks and leaves VMs stopped).
- Relabeled the runtime hypervisor `suspend` UI action to **Pause / Freeze**.
- **Breaking (Storage Pools):** Replaced host-level disk capacity fields (`hosts.total_storage_gb`, `hosts.disk_overcommit`) and `PROVISION_STORAGE_POOL` with per-pool accounting on `host_storage_pools` (`PROVISION_HOST_DISK_RESERVE_GB` remains the global fallback). Run `php artisan hosts:sync-resources` and `php artisan vm:reconcile` after upgrading.
- Invalidated all other active browser sessions when enabling, disabling, switching, or resetting 2FA or resetting a password; required current password + 2FA for self-service email/password changes; and added confirmation when disabling SMTP with active Email 2FA users.
- Hardened drift resolution to require a reason (`5–500` chars) and block manual resolution of unconfirmed deletions while resources remain held.

### Fixed
- Fixed Incus WebSocket event listener reconnect loops with RFC 6455 masked `PING`/`PONG` frames, keepalive timeouts, and immediate temporary mTLS cert cleanup.
- Fixed `bridged` and `macvlan` provisioning and reinstalls to require `has_cloud_init = true` and use `cloud_init_alias_override` instead of falling back to non-cloud base images.
- Persisted observed guest IPv4/IPv6 addresses and displayed both expected and observed addresses on IP mismatch.
- Unified per-VM operation locking (`PROVISION_VM_OPERATION_LEASE_TTL_SECONDS=300`) across lifecycle, snapshot, reinstall, drift sync, and plan-change jobs.
- Prevented premature release of IPs, quotas, and host capacity on unconfirmed VM deletions (including `force: true`), failed reinstalls when old instances cannot be confirmed deleted, and added audited admin deletion confirmation.

### Security
- Enforced scoped Admin > External lock precedence so external tokens cannot override admin or account-level locks/suspensions.
- Blocked administrative VM/user suspension, drift actions, and 2FA reads/writes during active tenant impersonation, and restricted lock/suspension notes to admin/external responses.
- Encrypted TOTP secrets at rest (supported by `app:reencrypt-secrets`), redacted 2FA secrets/codes from logs and idempotency records, and enforced `Cache-Control: no-store` on secret-bearing responses.

## [1.0.0-alpha.2] - 2026-12-16

> **Pre-Release & Upgrade Notice (Alpha):**
> `1.0.0-alpha.2` introduces breaking changes to API routing, browser authentication, WebSocket console tickets, and environment configuration:
> - **API Version Prefix:** All REST endpoints moved from `/api/*` to `/api/v1/*` with no backward-compatibility alias.
> - **Cookie-Based Browser Sessions:** Browser authentication now uses `httpOnly`, `SameSite=Strict` cookies (`__Host-ognivo_session` in production) with `X-XSRF-TOKEN` instead of `localStorage` Bearer tokens. Add `SESSION_COOKIE`, `SESSION_SAME_SITE`, `SESSION_ABSOLUTE_LIFETIME`, `SANCTUM_STATEFUL_DOMAINS`, `CONSOLE_ALLOWED_ORIGINS`, `SCRAMBLE_ALLOW_PUBLIC`, and `SCRAMBLE_TRY_IT_ENABLED` to `.env.production`, deploy `backend`, `frontend`, and `console-proxy` together, and run `php artisan auth:purge-legacy-tokens` once after upgrading (`--dry-run` first).
> - **Environment & Compose Changes:** Replaced global `PROVISION_*_OVERCOMMIT` variables, build-time `ARG NEXT_PUBLIC_*` args, and legacy MySQL metrics retention keys with per-node overcommit columns, runtime `<ConfigProvider>` config, and single-node VictoriaMetrics (`METRICS_RETENTION_DAYS`, `VICTORIAMETRICS_URL`, `VICTORIAMETRICS_HTTP_USER`, `VICTORIAMETRICS_HTTP_PASSWORD`). Docker Compose now includes `queue-worker-heavy` and `victoriametrics`.

### Added
- **Instance Access & Tenant SSH Key Vault:** Added per-type image capability profiles with remote discovery, tenant SSH key vault (`/ssh-keys`), exec-first guest credential provisioning with `cloud-init` fallback, one-time password reveal, post-creation password/key controls, `allow_tenant_cloud_init` setting, and [`docs/features/instance-access.md`](docs/features/instance-access.md).
- **VPS Product Catalog & Online Plan Changes:** Added versioned VPS plans (`/plans`, `/admin/plans`), async online plan-change orchestration (disk scale-up only, NIC bandwidth limits), `vps:reconcile-plan-changes`, admin triage, and [`docs/features/plans.md`](docs/features/plans.md) / [`docs/operations/vps-plan-reconciliation.md`](docs/operations/vps-plan-reconciliation.md).
- **Dual-Stack IPv6 IPAM & Provisioning:** Added IPv6 pools, dual-stack (`[4, 6]`) provisioning, overflow-safe utilization, exact IPv6 lookup, `ipam:check-family-consistency`, and [`docs/operations/ipv6-host-setup.md`](docs/operations/ipv6-host-setup.md) *(live Incus 6.0 LTS hardware behavior unverified)*.
- **Instance Historical Metrics (VictoriaMetrics):** Added per-instance telemetry (`1h`–`30d`) scraped from Incus into isolated **VictoriaMetrics** (`METRICS_ENABLED=true`, `METRICS_RETENTION_DAYS=35`), tenant-isolated `ETag` caching, responsive SVG charts, and [`docs/features/metrics.md`](docs/features/metrics.md).
- **External Integration API, Extensions & Webhooks:** Added scoped `srv_` `/api/v1/external/*` endpoints, OpenAPI spec at `/docs/external-api`, `/integrations` Admin UI, extension registry with 18 domain events and 6 service contracts, signed outbound webhooks with SSRF protection, idempotency middleware, and [`docs/integrations/external-api.md`](docs/integrations/external-api.md) / [`docs/extensions/`](docs/extensions/index.md).
- **Compute Capacity, Queues & CLI Tooling:** Added per-node overcommit multipliers, typed worker queues (`high`, `metrics`, `default`, `heavy`), `snapshots:sync`, live VM `ttyS0` boot log streaming, runtime `<ConfigProvider>`, and `app:reencrypt-secrets`, `access:purge-expired`, and `idempotency:prune` commands.

### Changed
- **Core API & Auth Migration:** Migrated all REST endpoints to `/api/v1/*`, switched browser sessions to `httpOnly` `SameSite=Strict` cookies with CSRF and 24h absolute lifetime, scoped `/docs/api` to admins in production, and enforced `Origin` allowlists + ticket expiry in `console-proxy`.
- Standardized binary `MiB`/`GiB` units, enforced physical capacity caps and host reserve validation, counted `max_ips` per allocated IP, required password confirmation on registration, and added exponential crash backoff to `incus:listen`.

### Performance
- Eliminated N+1 hypervisor calls in `vm:reconcile`, added TLS keep-alive pooling and mTLS cert caching, replaced IPAM utilization/allocation with SQL aggregates and $O(\text{gap})$ cursors, moved time-series storage out of MySQL to VictoriaMetrics, and tuned PHP-FPM, OPcache, and Nginx timeouts.

### Fixed
- Fixed OpenSSH drop-in precedence, serialized guest access mutations, host reserve underflow guards, `macvlan` bandwidth limit rejection, explicit NIC `hwaddr` assignment, SUSE/Arch/Gentoo SSH install specs, and scrollable modal headers.

### Security
- Scrubbed guest secrets from audit logs, Monolog, idempotency records, and failed job logs; scoped `audit:pseudonymise` to users; and encrypted webhook secrets at rest with SSRF/no-redirect protection.

### Removed
- Removed browser `localStorage` Bearer token auth, global `PROVISION_*_OVERCOMMIT` env vars, `messages.ip.ipv6_not_supported_v1`, build-time `NEXT_PUBLIC_*` Docker args, and inline `dangerouslySetInnerHTML` scripts.

## [1.0.0-alpha.1] - 2026-11-23

> **Pre-Release Notice (Alpha):**
> `v1.0.0-alpha.1` is the first public alpha preview of the **Ognivo 1.0.0** control plane. All core `1.0.0` subsystems are implemented for evaluation and staging; schemas, internal APIs, and config keys may still evolve before `1.0.0` GA. **Do not use in mission-critical production without external backups.**

### Vision for `1.0.0`

**Ognivo 1.0.0** is an open-source multi-tenant cloud control plane for **Incus** and **LXD** hypervisors, built with **Laravel 13 (PHP 8.5)**, **Next.js 16 (React 19)**, **Laravel Reverb**, and an isolated **Node.js 26 LTS mTLS Console Proxy**.

### Added in `1.0.0-alpha.1`
- **Compute & Workload Orchestration:** Unified KVM VM & LXC container lifecycle (`Provisioning`, `Running`, `Stopped`, `Suspended`, `Deleting`, `Deleted`, `Failed`), non-destructive VM reinstall, atomic provisioning with compensating rollbacks, per-tenant Incus/LXD project isolation, Linux OS image catalog with Cloud-Init Netplan config, and compute node reachability guards.
- **Hypervisor Management & Drift Reconciliation:** Automated `secp384r1` mTLS onboarding with SPKI pinning and zero-downtime rotation, host capacity discovery (`hosts:sync-resources`) and overcommit placement, multi-driver support (`Incus`, `LXD`, `Fake`), and live event streaming (`incus:listen`) paired with scheduled reconciliation (`vm:reconcile`).
- **Interactive Web Terminal:** Isolated `console-proxy` streaming `xterm.js` sessions over mTLS WebSockets with single-use Redis tickets, exec-shell with serial-console fallback, boot log viewer, idle/session limits, and strict tenant terminal privacy (blocked during admin impersonation).
- **Point-in-Time Snapshots:** Asynchronous crash-consistent disk snapshots (create, restore, delete) with per-VM locks, real-time WebSocket progress, and tier quota enforcement.
- **Ranged IPAM & Multi-Mode Networking:** IPv4 pools supporting `routed`, `bridged`, `macvlan`, and `manual` modes ([`docs/features/networking.md`](docs/features/networking.md)), paginated address inspector, quarantine cooldown pruning (`ipam:prune-cooling`), strict L2/L3 validation, and [`docs/testing/manual-incus-network-tests.md`](docs/testing/manual-incus-network-tests.md).
- **Multi-Tenant Quotas, Identity & Access Control:** Reusable quota groups, salted HMAC password pre-hashing, Sanctum tokens, email verification, password reset, `app:reencrypt-secrets`, audited admin impersonation, and automated tenant workload suspension/cleanup.
- **Tamper-Evident Audit Subsystem:** Fail-closed transactional auditing with out-of-band denied-action logging, strict `INSERT`/`SELECT`-only MySQL grants, SHA-256 hash-chain + HMAC sealing (`audit:seal` / `audit:verify`), and GDPR PII pseudonymisation (`audit:pseudonymise`).
- **Real-Time Dashboard & Turnkey Operations:** Reactive Next.js UI with Reverb WebSockets, EN/BG localization, Dark/Light/System themes, runtime SMTP testing, Docker development/production stacks (`make up-dev` / `make up-prod`), OpenAPI v3 docs (`/docs/api`), and `app:check-production-config`.

### Roadmap to `1.0.0` Stable
- **Alpha (`1.0.0-alpha.x`):** Multi-node stress testing, bug fixes, instance access provisioning, and operator UX refinements.
- **Beta (`1.0.0-beta.x`):** API and database schema freeze, upgrade migration validation, and external security/audit verification.
- **Release Candidate (`1.0.0-rc.x`) & GA (`1.0.0`):** Final stability sign-off for production deployments.

[Unreleased]: https://github.com/ognivo-io/ognivo/compare/v1.0.0-alpha.2...HEAD
[1.0.0-alpha.2]: https://github.com/ognivo-io/ognivo/compare/1.0.0.0-alpha.1...v1.0.0-alpha.2
[1.0.0-alpha.1]: https://github.com/ognivo-io/ognivo/releases/tag/1.0.0.0-alpha.1
