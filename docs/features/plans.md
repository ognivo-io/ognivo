# VPS Plans & Online Plan Changes

Ognivo provides a versioned **VPS Plan Catalog** and an **Online Plan-Change** orchestration subsystem for KVM virtual machines and LXC containers running on Incus and LXD hypervisors.

> [!NOTE]
> For manual troubleshooting of plan changes stuck in `reconciliation_required`, see the [VPS Plan Change Reconciliation Runbook](../operations/vps-plan-reconciliation.md).

---

## 1. Overview

- **Catalog & Immutable Versioning:** Administrators manage reusable VPS plans (`draft`, `published`, `archived`) whose resource profiles are stored in immutable version records (`draft`, `published`, `superseded`) with monotonic `MAX+1` version numbering.
- **Exact Binary Resource Units:** Memory is stored and verified in **MiB** (`1 MiB = 1,048,576 bytes`) and root disk capacity in **GiB** (`1 GiB = 1,073,741,824 bytes`).
- **Online Plan & Custom Resource Changes:** Tenants and administrators can preview eligibility, upgrade/downgrade CPU, RAM, and network speed limits, or scale up root disk storage asynchronously without destroying the instance.
- **Mode Isolation (Plan ↔ Plan, Custom ↔ Custom):** Plan-based instances (`vps_plan_version_id != NULL`) can only switch to another published plan, and custom-resource instances (`vps_plan_version_id = NULL`) can only resize via `custom_resources` (`to_version_id = NULL`). Cross-mode transitions (`CUSTOM_TO_PLAN_NOT_ALLOWED`, `PLAN_TO_CUSTOM_NOT_ALLOWED`, `PLAN_MODE_MISMATCH`) are rejected for all roles.
- **Administrative Suspension Lock:** Plan changes (targets, preview, request, cancel) are denied for tenants (`403 Forbidden`) and report blocking reason `VM_ADMINISTRATIVELY_SUSPENDED` in `VpsPlanChangeValidator` while an instance is administratively suspended.
- **Extension Hooks (`@experimental`):** External billing, approval, or UI integrations can participate via `VpsProvisioningAuthorizerInterface`, `VpsPlanChangeAuthorizerInterface`, domain events, and UI slots.

![VPS Plans Catalog](../assets/vps-plans-catalog.webp)

---

## 2. VPS Plan Catalog & Version Lifecycle

### 2.1 Plan Lifecycle (`vps_plans`)

```mermaid
stateDiagram-v2
    [*] --> draft: Create plan (with initial draft version)
    draft --> published: Publish plan
    published --> draft: Unpublish plan
    draft --> archived: Archive plan
    published --> archived: Archive plan
    archived --> draft: Unarchive plan
```

| State | Customer Catalog Visibility | New Provisioning / Plan Changes | Existing VMs |
| :--- | :--- | :--- | :--- |
| `draft` | Hidden | Blocked for customers (`PLAN_NOT_AVAILABLE`) | Unaffected |
| `published` | Visible at `GET /api/v1/vps/plans` | Allowed against `current_version_id` | Unaffected |
| `archived` | Hidden | Blocked for both customers and admins | Unaffected (can still be inspected or migrated off) |

**Slug immutability:** While a plan has never published any version (`versions()->whereNotNull('version')->exists()` is false), its `slug` can be edited via `PATCH /api/v1/admin/vps/plans/{plan}`. Once **any** version of the plan has been published, the `slug` becomes immutable (metadata updates to `name`, `description`, and `sort_order` remain allowed without bumping the version).

### 2.2 Version Immutability (`vps_plan_versions`)

```mermaid
stateDiagram-v2
    [*] --> draft: Create or replace draft profile
    draft --> [*]: Discard draft (does not consume version number)
    draft --> published: Publish draft (assigns version = MAX + 1)
    published --> superseded: Newer draft version published
```

- **At most one draft:** A plan can hold at most one `draft` version (`version = NULL`). Updating the draft via `PUT /api/v1/admin/vps/plans/{plan}/versions/draft` edits or creates that single draft without modifying any already-published version.
- **Monotonic `MAX+1` numbering:** When a draft version is published (`POST /api/v1/admin/vps/plans/{plan}/versions/draft/publish`), `VpsPlanVersionService::publishDraft()` locks the plan, assigns `version = MAX(version) + 1` (starting at `1`), transitions any previously `published` version to `superseded`, sets `vps_plans.current_version_id`, and transitions the draft to `published`.
- **Published & superseded immutability:** Once published, a version's resource profile (`cpu_cores`, `ram_mb`, `disk_gb`, `instance_type`, `net_download_mbps`, `net_upload_mbps`, `auto_snapshot_frequency`, `auto_snapshot_retention`) is never mutated in place. Existing instances pinned to a `superseded` version retain their exact resource snapshot and `vps_plan_version_id` until they undergo a plan change.
- **Publish eligibility (`assertPublishableProfile`):** Publishing a plan or draft version requires at least one active, healthy (`status = ok`) compute host with known physical capacity (`capacity_source != 'unknown'`) whose single-instance physical limit covers `cpu_cores`, `ram_mb`, and `disk_gb`. If `net_download_mbps` or `net_upload_mbps` is non-null, that covering host must also have at least one active bandwidth-limit-capable IP pool (`network_mode` not in `['manual', 'macvlan']`; *`macvlan` NIC limits rejection is unverified on live Incus 6.0 LTS hardware*).

### 2.3 Resource Bounds (`App\Support\Vps\ResourceBounds`)

| Field | Unit | Minimum | Maximum | Notes |
| :--- | :--- | :--- | :--- | :--- |
| `cpu_cores` | vCPU | `1` | `64` | Integer |
| `ram_mb` | MiB | `512` | `131072` | Integer (`512 MiB` – `128 GiB`) |
| `disk_gb` | GiB | `5` | `2000` | Integer |
| `instance_type` | enum | `virtual-machine` | `container` | Immutable across plan changes for a given instance |
| `net_download_mbps` | Mbps | `1` | `100000` | Nullable; `NULL` means unlimited |
| `net_upload_mbps` | Mbps | `1` | `100000` | Nullable; `NULL` means unlimited |
| `auto_snapshot_frequency` | enum | `daily` | `weekly` | Nullable; must be paired with `auto_snapshot_retention` |
| `auto_snapshot_retention` | snapshots | `1` | `14` | Nullable; must be paired with `auto_snapshot_frequency` |

---

## 3. Provisioning from a Plan vs. Custom Specs

When creating an instance via `POST /api/v1/vms`:

- **Plan-based provisioning (`vps_plan_id`):** Resolves the plan's `currentVersion` (must be in `published` status on a `published` plan), snapshots `cpu_cores`, `ram_mb`, `disk_gb`, `instance_type`, `net_download_mbps`, and `net_upload_mbps` onto the `VirtualMachine`, and records `vps_plan_version_id = currentVersion.id`.
- **Custom provisioning (`vps_plan_id` omitted / `NULL`):** Uses caller-supplied `cpu_cores`, `ram_mb`, `disk_gb`, and `instance_type` (with optional `host_id`) with `vps_plan_version_id = NULL` and no network bandwidth limits. Available to administrators always, and to non-admin tenants when `allow_tenant_custom_resources` is enabled (default `false`); `host_storage_pool_id`, `net_download_mbps`, and `net_upload_mbps` remain restricted to administrators. In the UI, when no published plans exist and custom provisioning is permitted, the Plan selector and toggle are hidden and only the custom form is shown.
- **Dual-Stack IPv6 & Quotas:** Enabling IPv6 (`ip_families: [4, 6]`) does not modify plan CPU, RAM, disk, or bandwidth resource profiles. However, the per-user `max_ips` quota counts **allocated IP addresses**, so a dual-stack VM consumes **2** quota units (1 IPv4 + 1 IPv6; see [Network Modes & Host IPAM](networking.md#9-ip-version-support)).

Before entering the provisioning database transaction and locks, `ProvisionInstanceAction` (`AuthorizeProvisioningStage`) invokes `VpsProvisioningAuthorizerInterface::authorize()` (bounded by `vps.authorizer_timeout_seconds`). See [Service Contracts](../extensions/service-contracts.md) for details.

---

## 4. Online Plan-Change Flow

### 4.1 Discovery, Preview & Submission

1. **List eligible targets (`GET /api/v1/vms/{vm}/plan-change/targets`):** Evaluates all published plans' `currentVersion` records against the VM via `VpsPlanChangeValidator` (throttled via `plan-change-preview`). Returns `[]` for custom-resource instances (`vps_plan_version_id = NULL`).
2. **Preflight preview (`POST /api/v1/vms/{vm}/plan-change/preview`):** Evaluates either a target plan (`vps_plan_id`, or `vps_plan_version_id` for admins) on plan-based VMs, or `custom_resources: { cpu_cores, ram_mb, disk_gb }` on custom-resource VMs without mutating state. Returns:
   - `can_submit` (`bool`) and `requires_shutdown` (`bool`)
   - `from` and `to` resource snapshots
   - `changes` (`cpu`, `ram`, `disk`, `net_download`, `net_upload`: `increase`, `decrease`, `unchanged`, `set`, `remove`; `auto_snapshots`: `unchanged`, `added`, `removed`, `changed`)
   - `warnings` (for example `DISK_GUEST_RESIZE_MAY_BE_REQUIRED`, `AUTO_SNAPSHOTS_RETENTION_REDUCED`, `AUTO_SNAPSHOTS_DISABLED`)
   - `blocking_reasons` (`code`, `message`, optional `kind`)
   - Transitioning between `v1` and `v2` where only automatic snapshot policy fields differ is permitted (`can_submit = true`), and downgrading to a lower retention or disabled policy never deletes existing scheduled snapshots immediately.
3. **Submit plan change (`POST /api/v1/vms/{vm}/plan-change`):**
   - Protected by `throttle:vm-actions` and `idempotency` middleware (`Idempotency-Key` scoped per `(user_id, key)`).
   - Runs preflight validation (including hypervisor `assessResourceUpdate()`), invokes `VpsPlanChangeAuthorizerInterface::authorize()` **outside** any database lock or transaction, then acquires `Cache::lock("user_quota_lock:{$userId}", 10)` and `DB::transaction` (`UserQuota` -> `Host` -> `VirtualMachine` row locks) to re-validate without repeating the driver call and insert the `VpsPlanChange` row.
   - Returns **`202 Accepted`** with `VpsPlanChangeResource`. Dispatches `ApplyVpsPlanChangeJob` onto the `high` queue (unless the authorizer returned `Pending`, in which case the operation waits in `awaiting_authorization` until `VpsPlanChangeService::resumeAuthorization()` is called).
4. **Track & cancel:** Poll `GET /api/v1/vms/{vm}/plan-changes/{public_id}` (or listen on Reverb WebSocket updates), list history at `GET /api/v1/vms/{vm}/plan-changes`, or cancel a `pending` / `awaiting_authorization` operation via `POST /api/v1/vms/{vm}/plan-changes/{public_id}/cancel`.

### 4.2 Custom-to-Custom Resource Resizing (`from_version_id = NULL`, `to_version_id = NULL`)

- Custom-resource instances (`vps_plan_version_id = NULL`) resize using `custom_resources: { cpu_cores, ram_mb, disk_gb }`. Both `from_version_id` and `to_version_id` are `NULL` on `VpsPlanChange`, while `old_resources` and `new_resources` snapshot the before/after specs.
- Same instance-type, no-disk-shrink, quota, `ResourceBounds`, node `max_instance`, and `allow_tenant_custom_resources` (or admin) checks apply.
- On completion, `VirtualMachine.vps_plan_version_id` remains `NULL`, and `instance.resized` is emitted with `operation_id` and `null` plan version IDs.

### 4.3 Plan-Change State Machine & Stages

```mermaid
stateDiagram-v2
    [*] --> awaiting_authorization: Authorizer returns pending
    [*] --> pending: Authorizer returns allowed
    awaiting_authorization --> pending: resumeAuthorization(allowed)
    awaiting_authorization --> failed: resumeAuthorization(denied) / VM missing
    awaiting_authorization --> cancelled: User cancel / authorization timeout
    pending --> applying: ApplyVpsPlanChangeJob starts
    pending --> cancelled: User cancel
    pending --> failed: Validation/preflight failure
    applying --> completed: Hypervisor update & verification match target
    applying --> failed: Clean pre-apply rejection or rollback
    applying --> reconciliation_required: Partial apply, verify mismatch, or deadline exceeded
    reconciliation_required --> completed: Admin resolve (complete) or auto-reconcile
    reconciliation_required --> failed: Admin resolve (fail)
    reconciliation_required --> applying: Admin resolve (retry)
```

Active states (`pending`, `awaiting_authorization`, `applying`, `reconciliation_required`) hold an active concurrency lock (only one active plan change per VM; concurrent requests fail with `ANOTHER_CHANGE_IN_PROGRESS`) and reserve positive CPU, RAM, and disk deltas via `ResourceReservationService`. Terminal states (`completed`, `failed`, `cancelled`) release all reservations.

Execution stages recorded on `VpsPlanChange.stage`: `authorization` → `validating` → `applying` → `verifying` → `committing`.

---

## 5. Disk, Network Limits & Capacity Rules

### 5.1 Disk Scale-Up Only & Guest Filesystem Expansion Notice

- **Disk shrinking is prohibited:** Target versions with `disk_gb < vm.disk_gb` are rejected with `DISK_SHRINK_NOT_SUPPORTED`.
- **Guest filesystem expansion notice:** Increasing `disk_gb` (`target.disk_gb > vm.disk_gb`) adds the `DISK_GUEST_RESIZE_MAY_BE_REQUIRED` warning in preview responses and in `ChangePlanModal`. Incus/LXD resizes the instance's block device or ZFS/LVM/dir quota, but inside KVM virtual machines (or guests without automatic root-partition growth on boot), the guest partition table and filesystem (`growpart` / `resize2fs` / `xfs_growfs`) may need to be expanded inside the guest OS before the extra space appears in `df -h`.

### 5.2 Network Speed Limits & `manual` / `macvlan` Mode Restrictions

- Plan versions specify optional `net_download_mbps` (ingress) and `net_upload_mbps` (egress) in Mbps (`1`–`100000`). Setting either or both to `NULL` leaves that direction unlimited.
- **Unit conversion on hypervisor:** Drivers map `net_download_mbps` / `net_upload_mbps` to Incus NIC `limits.ingress` / `limits.egress` (`<mbps>Mbit`), and clear those keys when set to `NULL`. On dual-stack instances, patching `limits.*` preserves `ipv4.address`, `ipv6.address`, and `hwaddr`.
- **`manual` and `macvlan` network mode restrictions (`NETWORK_LIMIT_NOT_SUPPORTED_MODE`):** Bandwidth limits require an Ognivo-managed NIC that supports Incus `limits.*` (`routed` or `bridged` IP pools). Both `manual` and `macvlan` pools do **not** support NIC bandwidth limits (*`macvlan` NIC limit rejection is unverified on live Incus 6.0 LTS hardware*):
  - Provisioning with a plan that defines `net_download_mbps` or `net_upload_mbps` onto a host or pool using `manual` or `macvlan` mode fails with HTTP `422` and error code `NETWORK_LIMIT_NOT_SUPPORTED_MODE`.
  - Plan-change preview and submission onto a VM whose allocation is in a `manual` or `macvlan` IP pool and whose target plan sets network limits are blocked with `NETWORK_LIMIT_NOT_SUPPORTED_MODE`.
  - `VirtualMachineResource.network_limits.applicable` is `false` for VMs on `manual` and `macvlan` pools.
  - If the VM has no local NIC device at all when applying network limits, the hypervisor assessment blocks the change with `NETWORK_LIMIT_NO_NIC`.

### 5.3 Network Capacity & IP Quota Rules

`ResourceReservationService` and `HostCapacityGuard` track and reserve **CPU cores (`cpu_cores`), memory (`ram_mb`), and storage (`disk_gb`)** deltas for active plan changes (`pending`, `awaiting_authorization`, `applying`, `reconciliation_required`). Network bandwidth limits (`net_download_mbps`, `net_upload_mbps`) are per-NIC traffic shaping policies enforced at the hypervisor NIC level and are **not** subtracted from host capacity or user quotas, nor reserved across in-flight plan changes.

IPv6 dual-stack networking does not change plan CPU, RAM, disk, or bandwidth profiles; IP capacity is governed independently by the user's `max_ips` quota, which counts allocated IP addresses (a dual-stack VM consumes **2** units).

---

## 6. REST API Endpoints Summary

### Customer / Tenant Endpoints (`auth:sanctum`, `active`)

| Method | Endpoint | Description |
| :--- | :--- | :--- |
| `GET` | `/api/v1/vps/plans` | List published VPS plans and their `current_version` |
| `GET` | `/api/v1/vps/plans/{slug}` | Show a single published VPS plan by slug |
| `GET` | `/api/v1/vms/{vm}/plan-change/targets` | List published plans evaluated for eligibility against `{vm}` |
| `POST` | `/api/v1/vms/{vm}/plan-change/preview` | Preflight plan-change evaluation (`can_submit`, `changes`, `warnings`, `blocking_reasons`) |
| `POST` | `/api/v1/vms/{vm}/plan-change` | Submit async plan change (`202 Accepted`, supports `Idempotency-Key`) |
| `GET` | `/api/v1/vms/{vm}/plan-changes` | Paginated plan-change history for `{vm}` |
| `GET` | `/api/v1/vms/{vm}/plan-changes/{public_id}` | Show single plan-change status and stage |
| `POST` | `/api/v1/vms/{vm}/plan-changes/{public_id}/cancel` | Cancel a `pending` or `awaiting_authorization` plan change |

> **Note:** Service tokens (`srv_`) are rejected with `403 Forbidden` on `VmPlanChangeController` endpoints (`plans`, `targets`, `preview`, `store`, `cancel`).

### Admin Catalog & Plan-Change Endpoints

Requires `vps.plans.manage` (catalog) or `vps.plan_change.manage` (plan-change inspection & resolution):

| Method | Endpoint | Description |
| :--- | :--- | :--- |
| `GET` | `/api/v1/admin/vps/plans` | List all plans (filter by `status`, `search`) |
| `POST` | `/api/v1/admin/vps/plans` | Create plan in `draft` with initial draft version (`201 Created`) |
| `GET` | `/api/v1/admin/vps/plans/{plan}` | Show plan with `currentVersion` and `draftVersion` |
| `PATCH` | `/api/v1/admin/vps/plans/{plan}` | Update plan metadata (`name`, `description`, `sort_order`, and `slug` before first publish) |
| `POST` | `/api/v1/admin/vps/plans/{plan}/publish` | Publish a `draft` plan |
| `POST` | `/api/v1/admin/vps/plans/{plan}/unpublish` | Return a `published` plan to `draft` |
| `POST` | `/api/v1/admin/vps/plans/{plan}/archive` | Archive a `draft` or `published` plan |
| `POST` | `/api/v1/admin/vps/plans/{plan}/unarchive` | Restore an `archived` plan to `draft` |
| `GET` | `/api/v1/admin/vps/plans/{plan}/versions` | List all versions for a plan |
| `PUT` | `/api/v1/admin/vps/plans/{plan}/versions/draft` | Create or update the plan's draft version |
| `DELETE` | `/api/v1/admin/vps/plans/{plan}/versions/draft` | Discard the plan's draft version |
| `POST` | `/api/v1/admin/vps/plans/{plan}/versions/draft/publish` | Publish draft version (`MAX+1`), superseding any prior published version |
| `GET` | `/api/v1/admin/vps/plans/{plan}/usage` | Active (non-deleted) VM counts per plan version |
| `GET` | `/api/v1/admin/vps/plan-changes` | List all plan changes (`status`, `plan_id`, `user_id`, `vm_id`, `search`, `direction`) |
| `GET` | `/api/v1/admin/vps/plan-changes/{public_id}` | Show full plan-change details |
| `POST` | `/api/v1/admin/vps/plan-changes/{public_id}/resolve` | Manually resolve `reconciliation_required` (`complete`, `fail`, `retry`) |
