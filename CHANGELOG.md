# Changelog

All notable changes to **Ognivo** are documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

### Added
- **Account Restriction & Administrative Instance Suspension:**
  - Added multi-source administrative policy locks via the `vm_locks` table (`UNIQUE(virtual_machine_id, scope)` for `admin`, `external`, and `account` scopes, backed by `VmLock` and `VmLockScope`) and user status restriction metadata on `users` (`status_reason`, `status_note`, `status_changed_at`, `status_changed_by_id`, `status_changed_by_source`), backed by `SuspensionSource`, `VmSuspensionReason`, and `UserStatusReason` enums.
  - Added dedicated admin and external suspension endpoints (`POST /api/v1/admin/vms/{virtualMachine}/{suspend,unsuspend}` with optional admin `scope: admin|external|all` override, and `POST /api/v1/external/vms/{virtualMachine}/{suspend,unsuspend}` under `vms:lifecycle`) via `SuspendVmAction` and `UnsuspendVmAction`, plus optional `reason` and `note` fields on admin and external user status endpoints.
  - Replaced `SuspendUserWorkloadsJob` with the identifier-only, high-priority `EnforceVmSuspensionJob` (`QueueName::High`, `EnforceVmSuspensionAction`, `VmOperationLease`) performing graceful stop with forced fallback, paired with in-flight lock guards in `ProvisionVmJob`, `ReinstallVmJob`, `AccessProvisionJob`, and `ExecuteVmActionJob`.
  - Added `ConsoleTicketService::closeAllSessionsForVm()` to immediately revoke active Redis console metadata and cancel live Incus terminal operations upon VM or account suspension.
  - Added forced hypervisor convergence (60-second Redis throttle) in `IncusEventSyncService` and `VmReconciliationService` to automatically stop locked instances detected as running/frozen without creating `state_mismatch` drift noise.
  - Added `vm.admin_suspended` and `vm.admin_unsuspended` tamper-evident audit actions (`backend/lang/{en,bg}/audit.php`, `frontend/locale/{en,bg}/auditActions.ts`), real-time delta broadcast propagation with strict admin/tenant privacy separation, `SuspendVmModal`, tenant read-only UI gating across VM/snapshot/storage views, user restriction reason/note controls, and EN/BG `suspension.ts` translations.
- **Snapshot Storage Safeguards:**
  - Enforced per-pool physical fill cutoffs (`max_physical_usage_percent`) and `allow_snapshots` policy toggles on snapshot creation via `SnapshotStorageGuard`.
  - Added fresh physical free-space verification (`>= vm.disk_gb`) before creating snapshots on non-CoW `dir` storage pools, plus a non-CoW snapshot warning in the Storage Pools drawer and edit modal.
  - Enforced ZFS `volume.zfs.remove_snapshots` rules on snapshot restore: non-latest restores are rejected with a translated error when disabled (default), and when enabled the API annotates `will_discard_newer_snapshots` / `newer_snapshots_to_discard` (without leaking pool names or drivers), the restore `ConfirmModal` lists affected snapshots, and `RestoreSnapshotJob` runs `syncFromHypervisor()` immediately after restore.
  - Surfaced the existing `zfs_refquota_advisory` warning inside `EditStoragePoolModal` alongside `HostStoragePoolsDrawer`.
  - Extracted `SnapshotHypervisorSyncer` to keep `VmSnapshotService` within the 400-line collaborator limit.
- **External Volume API & Service Token Scopes**: Added `volumes:read` and `volumes:write` `TokenAbility` scopes and `/api/v1/external/volumes*` endpoints (`GET`, `POST` with `Idempotency-Key`, `attach`, `detach`, `resize`, `DELETE`) with zero storage-pool internals exposed.
- **Volume Drift Reconciliation**: Added `drift_reports.storage_volume_id`, hourly `volumes:sync` reconciliation command (detecting `orphan_volume`, `volume_missing_on_host`, `volume_missing_in_db`, and `volume_attachment_mismatch` without false positives on unreachable hosts), and `VolumeDriftRecheck` collaborator.
- **Admin Volume Deletion Confirmation**: Added `POST /api/v1/admin/volumes/{volume}/confirm-deletion` (blocked during tenant impersonation, requires `confirm_volume_absent` and `reason` 5–500 chars), `storage.volume.admin_confirmed_deletion` audit action, and `/admin/drift` remediation UI (`ConfirmVolumeDeletionModal`, EN/BG checklists, and `/integrations` scope group).
- **Per-Node Storage Pool Discovery, Roles & Placement:**
  - Added `host_storage_pools` table (`UNIQUE(host_id, default_marker)`), `hosts.server_version`, `StorageDriver` (11 drivers, fail-closed `Unknown`), `StoragePoolUsage`, `StoragePoolStatus`, and `InstanceTypeScope` enums, plus `HostStoragePool` model and factories/seeder updates (including secondary `lvm-fast` pool on seeded `eu-west-1`).
  - Added `IncusStorageClient` (strict non-secret `driver_config` allowlist, `getInstanceStorageLayout()`), `PoolCapacityGuard`, `StoragePoolPlacementSelector`, and `SelectOrValidatePoolStage` with per-pool overcommit accounting and hard `max_physical_usage_percent` cutoff.
  - Added edit-only admin Storage Pool API endpoints (`/api/v1/admin/hosts/{host}/storage-pools*` including single `PATCH` policy/enable/dismiss and `POST .../set-default`), `SyncHostStoragePoolsAction`, `ListHostStoragePoolsQuery`, audit events (`host.storage_pool.discovered`, `host.storage_pool.updated`, `host.storage_pool.default_changed` in EN/BG), and `pool_mismatch` drift detection in `vm:reconcile`.
  - Added `/nodes` Storage Pools drawer/edit modal, pending review notifications (sidebar amber badge computed from `hosts`, `NodesTable` `+N new pool(s)` chip, sync toast), ZFS `refquota` advisory, non-blocking experimental LXD warning, optional admin custom-deploy pool selector in `CreateVmModal`, and [`docs/features/storage.md`](docs/features/storage.md).
- **Optional Per-User Two-Factor Authentication (2FA):**
  - Added per-user 2FA supporting **TOTP** (RFC 6238, recommended, local server-side SVG QR rendering via `pragmarx/google2fa` and `bacon/bacon-qr-code`) and **Email Verification Code** (6-digit synchronous SMTP delivery; explicitly weaker than TOTP and gated on configured SMTP via `SmtpAvailabilityChecker`).
  - Added method-agnostic driver contract (`TwoFactorMethodDriverInterface`), `TwoFactorMethodRegistry`, `user_two_factor_methods` / `user_two_factor_recovery_codes` / `two_factor_email_codes` tables, `config/two_factor.php` (`TWO_FACTOR_*` env vars), and 8 single-use Crockford Base32 recovery codes (persisted across method switches following Google's 2-Step Verification model).
  - Added pending-state login endpoints (`/api/v1/login/two-factor`, `/resend`, `/cancel`), self-service endpoints (`/api/v1/me/two-factor*`), admin reset (`POST /api/v1/admin/users/{user}/two-factor/reset`), CLI recovery (`php artisan auth:reset-2fa {email} [--force]`), hourly cleanup (`php artisan auth:prune-two-factor-codes`), and full EN/BG UI & email templates.
  - Added 13 `auth.two_factor.*` tamper-evident audit events (`backend/lang/{en,bg}/audit.php`, `frontend/locale/{en,bg}/auditActions.ts`) and [`docs/features/two-factor-authentication.md`](docs/features/two-factor-authentication.md).
- **Admin Drift Management UI, Live Re-check & Safe Remediation:**
  - Added the admin-only `/admin/drift` workspace with a live color-coded sidebar badge (red when critical drifts exist, amber otherwise), severity tiers (`DriftSeverity`: `critical`, `warning`, `info`), filters (`host_id`, `kind`, `severity`, `status`, `vm_id`), plain-language EN/BG explanations and checklists for all 6 drift kinds, copyable CLI cleanup hints for `missing_in_db`, and zero-N+1 clickable indicators on `NodesTable`, `VmTable`, and `VmDetailsModal`.
  - Added read-only hypervisor existence probe `InstanceProbeResult` + `HypervisorDriverInterface::probeInstance()` (strictly distinguishing verified Incus JSON `404` from unreachable hosts and HTML/HTTP errors), `DriftManagementService`, `POST /api/v1/admin/drift/{id}/recheck` (auto-finalizing confirmed-404 orphan deletions under Redis lock), `POST /api/v1/admin/drift/{id}/sync-state`, remediation modals (`ConfirmDeletionModal`, `ManualResolveDriftModal`), audit actions `drift.resolved` and `drift.state_synced` (EN/BG), and [`docs/operations/drift-reconciliation.md`](docs/operations/drift-reconciliation.md).

### Changed
- Enforced full tenant read-only access (`403 Forbidden`, `VM_ADMINISTRATIVELY_SUSPENDED`) on administratively locked VMs across lifecycle, console, boot log, guest access, snapshots, plan changes, and storage volumes; admin and external callers retain `stop`, `delete`, and snapshot `create`/`delete` while blocked mutations (`start`, `restart`, `reinstall`, `suspend`/freeze, guest access, snapshot `restore`, volume `attach`, and plan changes) return `409 Conflict`.
- Unified user suspension across `PUT /api/v1/admin/users/{user}`, `POST /api/v1/admin/users/{user}/status`, and `POST /api/v1/external/users/{user}/status` to immediately bump `session_version`, revoke tokens, terminate active consoles, synchronously lock non-deleted workloads (`account_suspended`), and selectively unlock only `account_suspended` VMs (leaving them `stopped` and preserving individual locks) on reactivation.
- Relabeled the runtime hypervisor `suspend` UI action to **Pause / Freeze** (`en`/`bg`) to clearly distinguish it from administrative suspension locks.
- **Breaking (Storage Pools):** Replaced host-level disk capacity fields with per-pool accounting on `host_storage_pools`:
  - `virtual_machines.host_storage_pool_id` is `nullable` (`nullOnDelete`, matching `virtual_machines.host_id` so historical deleted VMs do not block host deletion), required for all active VMs, and backfilled directly to each host's `default` pool during migration (no separate backfill command). Run `php artisan hosts:sync-resources` and `php artisan vm:reconcile` after upgrading to discover real pools and flag any `pool_mismatch` drift.
  - Removed `hosts.total_storage_gb` and `hosts.disk_overcommit` columns, DTO/Request fields, `HostNodeResource` top-level fields, and frontend host form disk inputs (migrated to each host's `default` pool in `up()`).
  - Removed `PROVISION_STORAGE_POOL` environment variable and `config('provisioning.storage_pool')` (`PROVISION_HOST_DISK_RESERVE_GB` is now the global fallback when `host_storage_pools.disk_reserve_gb` is `null`).
  - Removed `TenantProjectProvisioner::discoverStoragePool()` and hardcoded `'default'` pool fallbacks; `InstanceSpecBuilder::build()` now requires an explicit storage pool name.
- Added `users.session_version` verified by `EnforceSessionLifetimes` so enabling, disabling, switching, resetting 2FA, or resetting a password immediately invalidates all other active browser sessions across all session drivers (including Redis).
- Deferred `auth.login.success` and Sanctum session creation on 2FA accounts until the second-factor challenge succeeds.
- Required `current_password` plus a second factor (or recovery code) for both self-service email and password changes (`PUT /api/v1/me`) when 2FA is active; email changes invalidate pending email codes.
- Added `email_two_factor_users_count` to `GET /api/v1/admin/settings` and a `409 smtp_disable_requires_confirmation` guard (plus frontend warning `ConfirmModal`) when disabling or clearing SMTP while users have active Email 2FA.
- Hardened `POST /api/v1/admin/drift/{id}/resolve` with `ResolveDriftRequest` requiring a `reason` (`5–500` chars), returning `409 Conflict` for `orphan_instance`/`cleanup_failed` while `resources_held = true`, and recording `drift.resolved` audit entries.
- Added `critical_count` alongside `count` in `GET /api/v1/admin/drift/badge`, enriched `GET /api/v1/admin/drift` with `DriftReportResource` (`severity`, `can_manual_resolve`, `active_plan_change_id`, `host.status`, VM resource columns), and exposed admin-only `unresolved_drifts_count` on `HostNodeResource` and `VirtualMachineResource` without N+1 queries.

### Fixed
- Unified VM operation locking across lifecycle, snapshot, reinstall, drift state sync, stale provisioning sweep, and VPS plan-change jobs (`ApplyVpsPlanChangeJob`, `ReconcileVpsPlanChangeJob`): introduced the owner-safe, renewable Redis-backed `VmOperationLease` (`vm-op:{vmId}`, default TTL `PROVISION_VM_OPERATION_LEASE_TTL_SECONDS=300`) and `WithVmOperationLease` middleware, switched all VM jobs to shared `WithoutOverlapping("vm:{$id}")->shared()->releaseAfter(15)->expireAfter(360)`, renewed leases between multi-step stages, and removed the separate `vm_snapshot_create:{id}` lock key and legacy 30-second inline `Cache::lock("vm:{$id}", 30)` blocks.
- Prevented premature release of IP allocations, tenant quotas, and host compute capacity on unconfirmed VM deletion (even when `force: true`): added `virtual_machines.resources_held` with single-source-of-truth query/model helpers across capacity, placement, quota, and overview accounting; introduced strict Incus JSON `404` classification (`HypervisorDeletionClassifier`) replacing loose substring matching in `ProvisioningCompensator`; enforced idempotent `orphan_instance` / `cleanup_failed` `DriftReport` tracking and auto-resolution on confirmed deletion or `instance-deleted` events; and added the non-impersonable, audited admin-only confirmation endpoint `POST /api/v1/admin/vms/{virtualMachine}/confirm-deletion` (`vm.deletion.admin_confirmed`).
- Reinstall now fails when the old instance cannot be confirmed as deleted, instead of reporting success.

### Security
- Enforced scoped Admin > External lock precedence: external service tokens manage only their own `external` lock slot in `vm_locks` (receiving `403 ADMIN_LOCK_OVERRIDE_FORBIDDEN` when no `external` lock exists on an `admin`/`account`-locked VM, or when attempting any status mutation on a non-active user suspended by an administrator or for `abuse` / `security`).
- Blocked `POST /api/v1/admin/vms/*/{suspend,unsuspend}` and `POST /api/v1/admin/users/*/status` during active tenant impersonation in `ForbidImpersonationActions`, and restricted `locks[].note`, `locks[].created_by_*`, `suspension_note`, `suspended_by_*`, `status_note`, and `status_changed_by_*` strictly to admin/external responses and admin broadcast channels.
- Blocked all `/api/v1/me/two-factor*` reads and writes during impersonation (`403`, audited as `auth.two_factor.denied`) and omitted 2FA fields from `GET /api/v1/me` while impersonating.
- Blocked `POST /api/v1/admin/drift/{id}/{recheck,sync-state,resolve}` during active tenant impersonation (`403 Forbidden`, audited as `Denied`) in `ForbidImpersonationActions`.
- Encrypted TOTP secrets at rest with Laravel's `'encrypted'` cast (automatically handled by `app:reencrypt-secrets` during `APP_KEY` rotation), added 2FA secret/code keys to `AuditRedactor::REDACTED_KEYS` and `IdempotencyMiddleware::REDACTED_REQUEST_FIELDS`, marked secret parameters `#[\SensitiveParameter]`, enforced `Cache-Control: no-store` on secret-bearing responses, and sent email codes strictly synchronously (never queued or logged via `MAIL_MAILER=log`).

## [1.0.0-alpha.2] - 2026-12-16

> **Pre-Release & Upgrade Notice (Alpha):**
> `1.0.0-alpha.2` introduces breaking changes to API routing, browser authentication, WebSocket console tickets, and environment configuration.
> - **API Version Prefix:** All REST endpoints moved from `/api/*` to `/api/v1/*` with no backward-compatibility alias.
> - **Cookie-Based Browser Sessions:** Browser authentication now uses `httpOnly`, `SameSite=Strict` cookies (`__Host-ognivo_session` in production) with `X-XSRF-TOKEN` instead of `localStorage` Bearer tokens. Add `SESSION_COOKIE`, `SESSION_SAME_SITE`, `SESSION_ABSOLUTE_LIFETIME`, `SANCTUM_STATEFUL_DOMAINS`, `CONSOLE_ALLOWED_ORIGINS`, `SCRAMBLE_ALLOW_PUBLIC`, and `SCRAMBLE_TRY_IT_ENABLED` to `.env.production`, deploy `backend`, `frontend`, and `console-proxy` together, and run `php artisan auth:purge-legacy-tokens` once after upgrading (`--dry-run` first).
> - **Environment & Compose Changes:** Global `PROVISION_*_OVERCOMMIT` variables, build-time `ARG NEXT_PUBLIC_*` arguments, and legacy 3-tier MySQL metrics retention keys were removed in favor of per-node overcommit columns, runtime `<ConfigProvider>` configuration, and single-node VictoriaMetrics (`METRICS_RETENTION_DAYS`, `VICTORIAMETRICS_URL`, `VICTORIAMETRICS_HTTP_USER`, `VICTORIAMETRICS_HTTP_PASSWORD`). Docker Compose now includes `queue-worker-heavy` and `victoriametrics` (on an isolated `internal: true` `metrics-network`); additive database migrations run on startup.

### Added
- **Instance Access, Capability Profiles & Tenant SSH Key Vault:**
  - Added per-type image capability profiles (`image_type_profiles` for `container` and `virtual-machine`, `ssh_server`: `present`/`install`/`absent`, `has_cloud_init`, `cloud_init_alias_override`, `has_agent`, `agent_requires_cdrom`, `default_user`) with remote discovery (**Fill from remote**) and `PUT|DELETE /api/v1/admin/images/{image}/profiles/{type}`.
  - Added tenant SSH public key vault (`/ssh-keys`, `GET|POST|DELETE /api/v1/ssh-keys`) with pure-PHP `SshPublicKeyParser` (`ssh-ed25519`, `ecdsa-sha2-*`, `ssh-rsa` >= 3072 bits) and inline key creation inside create/reinstall modals.
  - Added **exec-first** credential provisioning (`AccessProvisionJob` via Incus `/exec` and `/files`) with `cloud-init` fallback (`CloudConfigComposer`), one-time `generated_password` reveal (`Cache-Control: no-store`, `idempotency:redact=generated_password`), derived `ssh_password_auth`, unified non-root `default_user` + `sudo` policy, `/etc/ssh/sshd_config.d/00-ognivo-access.conf` + `sshd -T` effective policy verification, `GuestAccessLock`, ephemeral `access_provisions` TTL (`ACCESS_MATERIAL_TTL_MINUTES`, `PASSWORD_HASH_ROUNDS`, `ACCESS_PROVISION_SWEEP_SECONDS`, `ACCESS_LOCK_TTL_SECONDS`, `SSH_INSTALL_BUDGET_SECONDS`), and post-creation controls (`POST /api/v1/vms/{vm}/access/password`, `PUT /api/v1/vms/{vm}/access/ssh-keys`, `POST /api/v1/vms/{vm}/access/retry`).
  - Added admin-controlled `allow_tenant_cloud_init` platform setting (default `false`, returning `422 CLOUD_INIT_NOT_ALLOWED` for non-admins) and [`docs/features/instance-access.md`](docs/features/instance-access.md).
- **VPS Product Catalog & Online Plan Changes:**
  - Added `vps_plans` and immutable `vps_plan_versions` (`draft`/`published`/`archived`, monotonic `MAX+1` publishing, `ResourceBounds` in exact binary `MiB`/`GiB`, `/plans` and `/admin/plans` UI, and `POST /api/v1/vms` `vps_plan_id` support).
  - Added async online plan-change orchestration (`GET /api/v1/vms/{vm}/plan-change/targets`, `POST .../preview`, `POST .../plan-change`, `POST .../cancel`), disk scale-up only (`DISK_SHRINK_NOT_SUPPORTED`) with guest resize notice, NIC bandwidth limits (`routed`/`bridged`), `vps:reconcile-plan-changes`, admin triage/resolution (`POST /api/v1/admin/vps/plan-changes/{public_id}/resolve`), and `@experimental` authorizer contracts, 14 VPS events, and UI slots ([`docs/features/plans.md`](docs/features/plans.md), [`docs/operations/vps-plan-reconciliation.md`](docs/operations/vps-plan-reconciliation.md)).
- **Dual-Stack IPv6 IPAM & Provisioning:**
  - Added immutable `ip_version` (`4` | `6`) on IP pools, packed-byte `IpAddress`/`Cidr` primitives, overflow-safe capped utilization (`has_free`, `capped` at `9007199254740991`), non-free IPv6 inspector with exact lookup, dual-stack provisioning (`ip_families: [4, 6]`; `[6]` rejected with `IPV6_ONLY_NOT_SUPPORTED`), compatible pool-pair selection, per-family network statuses (`ipv6_network_status`, `network.summary_status`), IPv6 preflight advisories, `NETWORK_MAX_EXCLUDED_IPS` / `NETWORK_IPV6_ACCEPT_RA`, `ipam:check-family-consistency`, and [`docs/operations/ipv6-host-setup.md`](docs/operations/ipv6-host-setup.md) *(live Incus 6.0 LTS hardware behavior remains unverified)*.
- **Instance Historical Metrics (`METRICS_ENABLED=true`, VictoriaMetrics):**
  - Added per-instance telemetry (`1h`–`30d`) scraped from Incus `GET /1.0/metrics` into single-node **VictoriaMetrics** (`victoriametrics/victoria-metrics:v1.116.0`) over an isolated `internal: true` `metrics-network` with HTTP Basic Auth (`VICTORIAMETRICS_HTTP_USER` / `VICTORIAMETRICS_HTTP_PASSWORD`, auto-generated by `scripts/gen-secrets.sh`) and unified retention (`METRICS_RETENTION_DAYS=35`, `METRICS_PURGE_ON_DELETE=true`).
  - Added `MetricsStoreInterface` (`VictoriaMetricsStore`) with Prometheus text batch import, MetricsQL `rollup()` `min`/`avg`/`max` band queries and `max_over_time()` availability tracking, mandatory `{vm_id, tenant_id}` tenant isolation, controlled sample-batch drop on TSDB outage (without triggering hypervisor backoff), retryable `503 metrics_store_unavailable` UI handling, tenant-isolated Redis `ETag` caching, windowed cross-tenant admin auditing (`vm.metrics.viewed`), and responsive SVG charts ([`docs/features/metrics.md`](docs/features/metrics.md)).
- **External Integration API, Extensions, Webhooks & Idempotency:**
  - Added isolated `/api/v1/external/*` endpoints (for FOSSBilling/WHMCS) authenticated with scoped `srv_` `ServiceToken`s (`TokenAbility`, soft-revocation, per-token `rate_limit_per_minute`, `429 Retry-After`), Scramble OpenAPI 3.1 spec at `/docs/external-api`, and `/integrations` Admin UI ([`docs/integrations/external-api.md`](docs/integrations/external-api.md)).
  - Added `ExtensionRegistry` (`ognivo-extension.json`, `extensions/hello-ognivo`), **18 stable domain events** (`ShouldDispatchAfterCommit`, including `access.service_token_revoked`), **6 service contracts** (`BackupTargetInterface` frozen; `DnsProviderInterface`, `NotificationChannelInterface`, `BillingProviderInterface`, and VPS authorizers `@experimental`), signed outbound webhooks (`DeliverWebhookJob`, `X-Ognivo-Timestamp`, `WebhookUrlGuard` SSRF guard, encrypted secrets), `IdempotencyMiddleware` (per-actor scoping, secret redaction), frontend `slotRegistry`/`navigationRegistry`/`themeRegistry`, contract tests, and [`docs/extensions/`](docs/extensions/index.md).
- **Compute Capacity, Queue Isolation, UI & CLI Tooling:**
  - Added per-node overcommit multipliers (`cpu_overcommit`, `ram_overcommit`, `disk_overcommit`), dynamic `max_instance` caps in `CreateVmModal`, typed `QueueName` isolation (`high`, `metrics`, `default`, `heavy`) with `queue-worker-heavy`, `snapshots:sync`, live VM `ttyS0` boot log streaming + `instance-agent-started` transition, `RowActions`/`ActionMenu` table actions, runtime `<ConfigProvider>` in `layout.tsx`, and `app:reencrypt-secrets --status|--dry-run|--include-users`, `access:purge-expired`, and `idempotency:prune` CLI commands.

### Changed
- **Core API & Auth Migration:** Migrated all REST endpoints to `/api/v1/*` (`Api/V1` and `Api/V1/Admin` controllers), switched browser sessions to `httpOnly` `SameSite=Strict` cookies (`__Host-ognivo_session`) with CSRF (`X-XSRF-TOKEN`) and 24h absolute lifetime, scoped `/docs/api` to admins in production (`SCRAMBLE_ALLOW_PUBLIC=false`, `SCRAMBLE_TRY_IT_ENABLED=false`), and enforced `Origin` allowlists + `ticket.<ticket>` WebSocket subprotocol with `session_expires_at` expiry in `console-proxy`.
- **Architecture & Domain Hardening:** Refactored IPAM and VM provisioning into `Actions`, `Queries`, and `Pipelines` with `ArchTest` and strict Pint rules; standardized binary `MiB`/`GiB` units; enforced single-instance physical capacity caps, strict host reserve validation, and auto-discovered onboarding capacity (`<=` physical hardware); counted `max_ips` per allocated IP (2 for dual-stack); required password confirmation on registration and excluded `Deleted` VMs from user workload counts; and switched `ProvisionVmJob` / `ReinstallVmJob` / `AccessProvisionJob` to scalar IDs.
- **Resilience & Configuration:** Added exponential crash backoff (`15s`–`300s`) and MySQL reconnect checks to `incus:listen`, configurable `OGNIVO_LIVE_INCUS_*` variables for live QA tests, `ext-pcntl` requirement, and updated `APP_KEY` rotation runbook.

### Performance
- Eliminated N+1 hypervisor calls in `VmReconciliationService` via bulk `listInstances()`, added `CurlMultiHandler` TLS keep-alive pooling and 60s mTLS certificate caching, shortened `ProvisionInstanceAction` lock transactions, replaced IPAM utilization/allocation with SQL aggregates and an $O(\text{gap})$ streaming cursor, batched Redis metrics counter/capacity caching (`Cache::many`/`putMany`) with VictoriaMetrics query-time `rollup()` aggregation (removing time-series write/binlog load from MySQL), and tuned production OPcache, PHP-FPM (`PHP_FPM_MAX_CHILDREN`), and Nginx `fastcgi_read_timeout` (`90s`).

### Fixed
- Resolved OpenSSH drop-in precedence (`00-ognivo-access.conf`), serialized guest access mutations with `GuestAccessLock` and atomic `credential_revision` increments, hardened shadow `!` unlock and `visudo -cf` rollback, and fixed `VmAccessService::resetPassword()` to mutate only the guest password.
- Fixed host reserve underflow guards, `macvlan` NIC bandwidth limit rejection (`NETWORK_LIMIT_NOT_SUPPORTED_MODE`), family-scoped emergency IP release, explicit NIC `hwaddr` assignment, SUSE/Arch/Gentoo `SshInstallSpec` + `opensuse` default user, and fixed scrollable modal headers.

### Security
- Scrubbed guest secrets across `AuditRedactor`, `SensitiveContextTap` Monolog channels, `IdempotencyMiddleware` (`password` included in HMAC fingerprint; `password_confirmation` / `generated_password` excluded; `Set-Cookie`/`Authorization` stripped), and sanitized `failed()` job logs, verified via `Tests\Support\SecretLeakHarness`.
- Scoped `audit:pseudonymise` to `actor_type = 'user'`, encrypted `webhook_endpoints.secret` at rest, added `WebhookUrlGuard` SSRF + no-redirect protection (`WEBHOOK_ALLOW_PRIVATE_ENDPOINTS`), and documented L2 anti-spoofing status for dual-stack `bridged` and `macvlan` pools.

### Removed
- Removed browser `localStorage` Bearer token auth (`/api/v1/tokens`, `/api/v1/api-credentials`, `POST /api/v1/vms/{id}/console-ticket`), global `PROVISION_*_OVERCOMMIT` environment variables, `messages.ip.ipv6_not_supported_v1`, build-time `ARG NEXT_PUBLIC_*` Docker args, and all `dangerouslySetInnerHTML` inline scripts.

## [1.0.0-alpha.1] - 2026-11-23

> **Pre-Release Notice (Alpha):**
> `v1.0.0-alpha.1` is the first public alpha preview of the **Ognivo 1.0.0** control plane. All core `1.0.0` subsystems are implemented and available for evaluation, staging deployments, and community feedback. While comprehensive automated test suites and security controls are in place, database schemas, internal APIs, and configuration keys may still evolve prior to the final `1.0.0` General Availability (GA) release. **Do not use in mission-critical production without external backups.**

### Vision for `1.0.0`

**Ognivo 1.0.0** establishes a modern, security-first open-source multi-tenant cloud control plane for **Incus** and **LXD** hypervisors, built with **Laravel 13 (PHP 8.5)**, **Next.js 16 (React 19)**, **Laravel Reverb**, and an isolated **Node.js 26 LTS mTLS Console Proxy**.

### Added in `1.0.0-alpha.1`

#### Compute & Workload Orchestration
- **KVM Virtual Machines & LXC Containers:** Unified provisioning and lifecycle state machine (`Provisioning`, `Running`, `Stopped`, `Suspended`, `Deleting`, `Deleted`, `Failed`).
- **VM Reinstall:** Non-destructive operating system reinstallation (`reinstall` lifecycle action with IP preservation and confirmation UI).
- **Atomic Provisioning & Compensation:** Race-free resource reservation using database row locks (`lockForUpdate`) and Redis mutexes, backed by automatic compensating rollbacks (`ProvisioningCompensator`) if hypervisor creation fails.
- **Per-Tenant Hypervisor Isolation:** Automatic provisioning and quota synchronization of dedicated Incus/LXD projects (`proj-{uuid}`) per tenant.
- **OS Image Catalog & Cloud-Init Networking:** Admin-managed image allowlist (any Incus image server) and automated Cloud-Init Netplan network configuration for Manual pools and for virtual machines on Routed pools.
- **Linux-Only Guest OS Catalog:** Restrict guest instance images in the UI and provisioning flow to Linux operating systems for the 1.0.0-alpha.1 release (Windows, BSD, and non-Linux guest families reserved for roadmap releases).
- **Compute Node Reachability Guard:** Preflight reachability enforcement blocking VM actions and snapshot operations with HTTP 422 (Host Unreachable) when the hypervisor compute node is unreachable.

#### Cryptographic Hypervisor Management & Drift Reconciliation
- **mTLS Onboarding & Trust Pinning:** Automated `secp384r1` X.509 client certificate generation, one-time trust token onboarding, SPKI public-key pinning (`CURLOPT_PINNEDPUBLICKEY` / `sha256//...` TOFU + re-trust workflow), and zero-downtime certificate rotation.
- **Host Capacity Discovery & Enforcement:** Automated sync of hypervisor CPU, memory, and disk resources (`php artisan hosts:sync-resources`), intelligent placement (`HostSelector`), and preflight overcommit checks (`HostCapacityGuard`).
- **Multi-Driver Architecture:** Pluggable `HypervisorDriverInterface` supporting `IncusDriver`, `LxdDriver`, and `FakeHypervisorDriver` for deterministic testing.
- **Live Event Streaming & Drift Detection:** Real-time hypervisor event daemon (`php artisan incus:listen`) combined with scheduled state reconciliation (`php artisan vm:reconcile`) and an administrative Drift Resolution UI.

#### Interactive Web Terminal
- **Isolated `console-proxy` Microservice:** Standalone Node.js 26 LTS service streaming live `xterm.js` terminal sessions over mTLS WebSockets using atomic single-use Redis tickets (`GETDEL`, 60 seconds by default) and a pinned upstream connection.
- **Exec Shell with Serial-Console Fallback:** Terminals open an exec shell by default. Virtual machines without a running guest agent fall back to the serial console. A read-only boot log is available alongside the terminal.
- **Session Limits & Idle Timeout:** Configurable limits for concurrent exec and console sessions per instance, a message size limit, and an idle timeout (`TERMINAL_*` settings).
- **Strict Tenant Terminal Privacy:** Policy-level guardrails (`VirtualMachinePolicy::viewConsole`) prevent administrators, even during active user impersonation, from accessing customer guest terminals.

#### Point-in-Time Snapshots
- **Crash-Consistent Disk Snapshots:** Asynchronous crash-consistent block storage snapshot creation, restoration, and deletion with per-VM concurrency locks and real-time WebSocket progress transitions.
- **Pluggable Backup Architecture:** Built around `BackupTargetInterface` with local hypervisor snapshot support, per-VM and global snapshot management views, and tier quota enforcement.

#### Ranged IPAM & Multi-Mode Networking
- **Ranged Multi-Mode IPv4 Subnet Pools:** Support for Routed (L3 point-to-point Netplan /32), Bridged (L2 Linux or Incus bridge), Macvlan (L2 direct NIC), and Manual networking modes (IPv6 pools are planned for a future release).
- **IP Pool Address Inspector:** Paginated inspection of usable IPv4 ranges by state (all, free, allocated, cooling, excluded) with O(page) gap-jumping over large ranges.
- **IP Lifecycle & Quarantine:** Side-effect-free IP allocation listings ordered numerically by IPv4, cooldown quarantine window with background scheduler pruning (ipam:prune-cooling), and preflight hypervisor network verification.
- **Hardened L2/L3 Pool Validation & Mutability:** Strict `parent_interface` enforcement (required for `routed`, `bridged`, and `macvlan`; nullable for `manual`), mandatory `gateway` and `/16`–`/30` prefix for L2 modes with preflight gateway/interface-type checks, and mutable `parent_interface` on pools with existing allocations (for newly created or rebuilt instances).
- **IPAM API Contracts, Indexing & Search:** Validated `GET /api/ips` filters (`ListIpAllocationsRequest`), canonical `meta` pagination (`MetaPaginatedResponse<T>`) across IPAM endpoints, SQL-aggregated pool utilization with composite indexes (`idx_ip_alloc_pool_status`, `idx_ip_alloc_user_status`), and prefix/substring-classified allocation search.

#### Multi-Tenant Quotas, Identity & Access Control
- **Reusable Quota Groups:** Tiered resource plans (vCPU, RAM, disk, instances, public IPs, snapshots, including unlimited tiers) with instant propagation to all assigned tenants and hypervisor projects.
- **Hardened Authentication & Secret Rotation:** Per-user Base62 salt + HMAC password pre-hashing, expiring Sanctum Bearer tokens, personal API credentials, email verification, password reset, `APP_KEY` secret re-encryption (`php artisan app:reencrypt-secrets`), and audited admin impersonation.
- **Automated Tenant Lifecycle Jobs:** Background suspension (`SuspendUserWorkloadsJob`) and cleanup (`DeleteUserWorkloadsJob`) of tenant workloads upon account status changes.

#### Tamper-Evident Audit Subsystem
- **Dual-Connection Transactional Auditing:** Fail-closed transactional logging for successful mutations and dedicated out-of-band connection logging for denied/failed attempts.
- **Privilege Separation & Cryptographic Seals:** Production MySQL `INSERT`/`SELECT`-only grants (`AUDIT_STRICT_GRANTS=true`), periodic SHA-256 hash-chain + HMAC sealing (`php artisan audit:seal` / `audit:verify`), and GDPR-compliant PII pseudonymisation (`php artisan audit:pseudonymise`).

#### Real-Time Dashboard & Turnkey Operations
- **Reactive Next.js 16 Interface:** Live status updates via Laravel Reverb WebSockets, bilingual localization (**English** & **Bulgarian**), **Dark / Light / System** themes, and runtime SMTP testing.
- **Frontend Performance & Reactive Navigation:** Active tab derived reactively from pathname, table row memoization (VmTable and IpTable), dynamic modal imports, and accurate global sidebar counts from admin cluster statistics.
- **Networking & Pool Inspection UI:** Distinct pool mode badges, normalized `allocated`/`cooling` status filters, `PoolDetailModal` address browser, **Operator-managed** badges for manual-pool VMs, bilingual English/Bulgarian pool mode descriptions, and single-shot scheduled refresh on cooling IP expiry.
- **Turnkey Docker Topologies:** One-command development (`make up-dev`) and hardened HTTPS production (`make up-prod`) stacks, OpenAPI v3 documentation (`/docs/api`), and automated pre-deployment checks (`php artisan app:check-production-config`).
- **Networking Documentation & Test Guides:** Added [`docs/features/networking.md`](docs/features/networking.md) covering `routed`, `bridged`, `macvlan`, and `manual` modes alongside [`docs/testing/manual-incus-network-tests.md`](docs/testing/manual-incus-network-tests.md) with step-by-step verification checklists.

### Roadmap to `1.0.0` Stable
- **Alpha Phase (`1.0.0-alpha.x`):** Stress testing with multiple independent Incus/LXD compute nodes, edge-case bug fixes, instance access provisioning, and operator UX refinements.
- **Beta Phase (`1.0.0-beta.x`):** API and database schema freeze, upgrade migration path validation, and external security/audit verification.
- **Release Candidate (`1.0.0-rc.x`) & GA (`1.0.0`):** Final stability sign-off for production deployments.

[Unreleased]: https://github.com/ognivo-io/ognivo/compare/v1.0.0-alpha.2...HEAD
[1.0.0-alpha.2]: https://github.com/ognivo-io/ognivo/compare/1.0.0.0-alpha.1...v1.0.0-alpha.2
[1.0.0-alpha.1]: https://github.com/ognivo-io/ognivo/releases/tag/1.0.0.0-alpha.1