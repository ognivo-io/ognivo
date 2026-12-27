# Drift Reconciliation Runbook

This runbook explains how Ognivo detects, classifies, and safely reconciles infrastructure drift between the control-plane database and live Incus/LXD hypervisor hosts.

## 1. Drift Kinds & Severity Tiers

| Kind | Severity | Meaning | Resource Impact |
|------|----------|---------|-----------------|
| `orphan_instance` | `critical` | Deletion could not be confirmed by the hypervisor — the instance may still exist on the host. | VM stays `failed` with `resources_held = true`. IP, CPU, RAM, and disk remain reserved. |
| `cleanup_failed` | `critical` | Post-deletion cleanup failed on the hypervisor. | VM stays `failed` with `resources_held = true`. IP, CPU, RAM, and disk remain reserved. |
| `missing_in_db` | `critical` | An instance exists in a managed Incus project with no active record in Ognivo. | Consumes host hardware outside panel tracking. |
| `resource_mismatch` | `warning` | Observed CPU, RAM, disk, or network limits differ from the database specification. | Possible plan-change reconciliation pending. |
| `missing_on_host` | `warning` | The database expects an instance on the host, but reconciliation did not find it. | VM may have been destroyed outside the panel. |
| `state_mismatch` | `info` | Live hypervisor power state differs from the database state. | Display/state discrepancy only. |
| `pool_mismatch` | `warning` | Live `devices.root.pool` differs from `virtual_machines.host_storage_pool_id`. | Post-upgrade backfill discrepancy or out-of-band `incus move -s`. |
| `orphan_volume` | `critical` | Custom volume create/delete could not be confirmed (`resources_held = true` in `failed`, or stuck `deleting`). | User volume quota and pool capacity remain reserved until deletion is confirmed or retried. |
| `volume_missing_on_host` | `critical` | DB expects custom volume to exist on a verified `(pool, project)`, but Incus did not return it. | Volume may have been destroyed outside the panel; quota remains held. |
| `volume_missing_in_db` | `warning` | Custom volume exists inside a managed `proj-{uuid}` on Incus with no DB row. | Consumes pool capacity outside panel tracking. |
| `volume_attachment_mismatch` | `warning` | Live custom disk devices attached to an instance differ from `storage_volume_attachments`. | Possible out-of-band attach/detach or incomplete reconciliation. |

Severity sorting on `/admin/drift` defaults to **Critical → Warning → Info**, then newest `id` first.

## 2. Admin UI Workflow (`/admin/drift`)

Navigate to **Control & Administration → Drift** (`/admin/drift`). The sidebar badge is:
- **Red** when one or more `critical` drifts are unresolved.
- **Amber** when unresolved drifts exist with no critical items.
- **Hidden** when no unresolved drifts exist.

Available filters: **Host**, **Kind**, **Severity**, **Status** (`unresolved`, `resolved`, `all`), and optional `vm_id` deep-link chip (linked directly from `NodesTable`, `VmTable`, and `VmDetailsModal` for admins).

## 3. Remediation Actions

### 3.0 Forced Convergence for Administratively Suspended Instances
When `IncusEventSyncService` (`instance-started`) or `VmReconciliationService::reconcileHost()` observes an administratively suspended instance (`suspended_at != null`) as `running` or `frozen`, Ognivo syncs the observed runtime state, **skips creating a `state_mismatch` drift report**, and dispatches `EnforceVmSuspensionJob` on the `high` queue (gated by a 60-second Redis throttle key `vm:enforce-suspension:{id}`). `sweepStalePendingAccess()` also skips locked instances.

### 3.1 Re-check (`POST /api/v1/admin/drift/{id}/recheck`)
Performs a targeted read-only Incus probe (`GET /1.0/instances/{name}?project={project}`) via `InstanceProbeResult`:
- **Host unreachable / HTTP error / HTML 404 from proxy:** Leaves the drift open and never releases held resources.
- **`orphan_instance` / `cleanup_failed` with verified Incus JSON `404`:** Calls `VmLifecycleService::finalizeConfirmedNotFoundFromRecheck()` under `Cache::lock("vm:{id}", 30)`, marks the VM `deleted`, releases CPU/RAM/disk/quota, moves IPs to `cooling`, resolves open drifts, and emits `InstanceTerminated`.
- **`missing_in_db`:** Resolves when the instance is absent (JSON `404`) or now exists in DB.
- **`missing_on_host`:** Resolves when the instance is found on the host.
- **`state_mismatch`:** Resolves when live state matches DB state.
- **`resource_mismatch`:** Resolves when observed limits match DB columns and no active `reconciliation_required` plan change exists.
- **`pool_mismatch`:** Resolves when live `root.pool` matches `virtual_machines.host_storage_pool_id` (`pool.name`).
- **`orphan_volume` / `volume_missing_on_host` / `volume_missing_in_db` / `volume_attachment_mismatch`:** Re-evaluated live via `VolumeDriftRecheck` (`listCustomVolumes` / `getInstanceStorageLayout`) without releasing held resources on unreachable hosts.

### 3.2 Contextual Primary Actions
- **Retry Delete** (`orphan_instance` / `cleanup_failed` when host status is `ok`): Sends `POST /api/v1/vms/{id}/action` with `{ action: "delete", force: true }`.
- **Confirm Absence & Release Resources** (`orphan_instance` / `cleanup_failed` while `resources_held = true`): Opens confirmation modal requiring verification checkbox + `reason` (`5–500` chars) and calls `POST /api/v1/admin/vms/{id}/confirm-deletion`.
- **Confirm Volume Absence** (`orphan_volume` / `volume_missing_on_host` while `storage_volume.resources_held = true`): Opens confirmation modal requiring `confirm_volume_absent` + `reason` (`5–500` chars) and calls `POST /api/v1/admin/volumes/{id}/confirm-deletion` (audits `storage.volume.admin_confirmed_deletion`, resolves open volume drifts, and removes the DB row to release quota and pool capacity).
- **Delete VM** (`missing_on_host`): Dispatches forced delete to clean up the orphaned DB record.
- **Sync State from Incus** (`state_mismatch`): Calls `POST /api/v1/admin/drift/{id}/sync-state`, transitions the VM state via Spatie state machine, resolves the drift, and audits `drift.state_synced`.
- **Open Plan Reconciliation** (`resource_mismatch` with active plan change): Navigates to `/admin/plans`.
- **CLI Cleanup Hint** (`missing_in_db`): Provides a copyable `incus delete --project <proj> <name> --force` command, followed by **Re-check**.

### 3.3 Dismiss Manually (`POST /api/v1/admin/drift/{id}/resolve`)
- Requires `reason` (`5–500` characters).
- Returns **`409 Conflict`** for `orphan_instance` and `cleanup_failed` drifts while `virtual_machine.resources_held = true`, and for `orphan_volume` and `volume_missing_on_host` drifts while `storage_volume.resources_held = true`.
- Records `resolved_by_admin_id`, `resolution_reason`, and `resolution_action = 'manual_dismiss'` in `details`.
- Logs `drift.resolved` to the tamper-evident audit log (visibility `admin`).

## 4. API Endpoints

All endpoints require `auth:sanctum`, `active`, and `admin` middleware (never exposed to tenants or external `ServiceToken`s):

| Method & Path | Description |
|---------------|-------------|
| `GET /api/v1/admin/drift` | List drift reports with `host_id`, `kind`, `severity`, `status`, `vm_id`, `per_page` filters and severity-first ordering. |
| `GET /api/v1/admin/drift/badge` | Returns `{ count, critical_count }` for unresolved drifts. |
| `POST /api/v1/admin/drift/{id}/recheck` | Live single-drift probe (`throttle:vm-actions`). |
| `POST /api/v1/admin/drift/{id}/sync-state` | Sync VM state from Incus for open `state_mismatch` (`throttle:vm-actions`). |
| `POST /api/v1/admin/drift/{id}/resolve` | Guarded manual dismissal requiring `reason` (`5–500` chars). |
| `POST /api/v1/admin/volumes/{volume}/confirm-deletion` | Confirm unconfirmed/missing volume absence (`confirm_volume_absent` + `reason` 5–500 chars), release quota/capacity, audit, and resolve open volume drifts. |

## 5. Impersonation & Security Guards

- `ForbidImpersonationActions` blocks `POST /api/v1/admin/drift/{id}/{recheck,sync-state,resolve}`, `POST /api/v1/admin/volumes/{volume}/confirm-deletion`, `POST /api/v1/admin/vms/{vm}/{suspend,unsuspend}`, and `POST /api/v1/admin/users/{user}/status` with `403 Forbidden` during active tenant impersonation and logs an audited `Denied` event.
- `unresolved_drifts_count` is strictly admin-only: exposed on `HostNodeResource` and admin `VirtualMachineResource` responses via zero-N+1 batch/subquery counts, and never exposed on `TenantHostResource` or non-admin `VirtualMachineResource` responses.
