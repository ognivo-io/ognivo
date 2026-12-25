# Storage Pools

Ognivo automatically discovers storage pools from each connected Incus (or experimental LXD) compute node and tracks per-pool roles, overcommit multipliers, reserves, and physical fill cutoffs in the `host_storage_pools` table.

> **Experimental LXD note:** Storage pool discovery and placement run best-effort on the LXD driver through the shared REST endpoints. Official live CI targets Incus 6.0+ LTS only.

## Overview

- **Auto-discovered only:** Storage pools are never created manually inside Ognivo. Incus is authoritative; Ognivo exposes edit-only policy management endpoints under `/api/v1/admin/hosts/{host}/storage-pools`.
- **Single source of truth for disk capacity:** `hosts.total_storage_gb` and `hosts.disk_overcommit` were removed in favor of per-pool fields on `host_storage_pools`. `hosts.capacity_source` now reflects CPU and RAM discovery/manual cap status only.
- **No silent pool substitution:** Instance provisioning validates the target pool exists and is healthy on the hypervisor before issuing `POST /1.0/instances`. If missing or unhealthy, provisioning fails fast.

## Discovery & Review Workflow

1. **Initial onboarding:** Only the default root-capable candidate (`default` if present and root-capable, otherwise the first root-capable pool sorted alphabetically) starts `is_active = true`, `is_default = true`, and `needs_review = false`. Every other pool discovered on that node starts `is_active = false` and `needs_review = true`.
2. **Subsequent syncs:** Executed hourly by `php artisan hosts:sync-resources` and on demand via **Sync Pools** (`POST /api/v1/admin/hosts/{host}/sync-resources`). Newly discovered pools start `is_active = false, needs_review = true`, and `is_default` is never moved automatically. Existing policy columns are preserved.
3. **Failure safety:** A pool is marked `missing` only after a verified successful `GET /1.0/storage-pools?recursion=1` response omits it. Unreachable or malformed responses never mark existing pools missing.
4. **Admin notifications:** Pending pools surface via an amber sidebar badge on **Compute Nodes** (`/nodes`, computed client-side from `hosts[].pending_storage_pools_count`), a `+N new pool(s)` chip on `NodesTable`, the Sync toast count, and the `host.storage_pool.discovered` audit event. Admins enable or dismiss pending pools inside the node's Storage Pools drawer via the single `PATCH` endpoint.

## Pool Roles (`usage`) & Invariants

| Role | Meaning |
| :--- | :--- |
| `instances` | Accepts new instance root disks only |
| `volumes` | Accepts new custom storage volumes only |
| `instances_and_volumes` | Accepts both new instance root disks and custom volumes |

- Drivers that cannot host root disks (`cephfs`, `cephobject`, `unknown`) must use `volumes`.
- Drivers that support neither root disks nor custom volumes (`cephobject`, `unknown`) cannot be activated (`422 POOL_DRIVER_UNSUPPORTED`).
- Unknown Incus storage drivers fail closed to `StorageDriver::Unknown`.
- Exactly one pool per host may have `is_default = true` (enforced by `UNIQUE(host_id, default_marker)`). Deactivating the default pool or switching it to `volumes` returns `409 Conflict` until another eligible pool is promoted via `POST .../set-default`.

## Driver Config Allowlist & Physical Fill Cutoff

- Ognivo allowlists only non-secret pool config keys (`zfs.pool_name`, `lvm.vg_name`, `source`, `volume.zfs.remove_snapshots`, `volume.zfs.use_refquota`). Secrets such as `truenas.api_key` are never stored.
- Capacity, overcommit headroom, and physical fill cutoffs (`max_physical_usage_percent`, default `85%`) are evaluated independently per pool.
- When physical usage reaches or exceeds `max_physical_usage_percent`, new placements and disk scale-ups are blocked regardless of overcommit headroom.

## Placement & Plan Eligibility

- Root disk placement ranks eligible pools on a host by:
  1. `is_default === true` first (when eligible and fits)
  2. Highest relative free ratio (`free_gb / max_allocatable_gb`)
  3. Lowest `id`
- Volumes-only pools are excluded from instance placement, `max_instance.disk_gb`, and `VpsPlanVersionService::assertPublishableProfile()`.
- Admin custom deploys (without `vps_plan_id`) may optionally pass `host_storage_pool_id` alongside an explicit `host_id`. Non-admin requests sending `host_storage_pool_id` are rejected with `422 RESOURCE_OVERRIDE_NOT_ALLOWED`.
- Tenant API responses (`TenantHostResource`, tenant `VirtualMachineResource`) never expose pool names or drivers.

## Drift Detection (`pool_mismatch`)

`php artisan vm:reconcile` inspects live instance storage layouts via `getInstanceStorageLayout()` and compares `root.pool` against `virtual_machines.host_storage_pool_id`. Any mismatch records a `pool_mismatch` drift report (`warning` severity) visible in `/admin/drift`.

## Upgrading from `1.0.0-alpha.2`

1. Back up the database and note any compute nodes whose instances do not reside on a pool named `default`.
2. Remove `PROVISION_STORAGE_POOL` from `.env` (no longer read).
3. Run `php artisan migrate --force` (creates `host_storage_pools`, backfills one `default` pool per host migrating `disk_overcommit`/manual cap, sets `virtual_machines.host_storage_pool_id` to `NOT NULL`, drops `hosts.total_storage_gb` and `hosts.disk_overcommit`).
4. Run `php artisan hosts:sync-resources` to discover real pools, drivers, `server_version`, and capacities.
5. Open `/nodes` and click the `+N new pool(s)` chip on any node to enable or dismiss newly discovered non-default pools.
6. Run `php artisan vm:reconcile` and inspect `/admin/drift` for any `pool_mismatch` entries.
