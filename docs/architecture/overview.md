# System Architecture Overview

**Ognivo** is a multi-tenant cloud control plane for orchestrating **LXC containers** and **KVM virtual machines** on **Incus** and **LXD** hypervisors.

---

## 1. High-Level Architecture

The platform is built as a decoupled, containerized stack:
- **Backend API:** **Laravel 13** (PHP 8.5-FPM) using immutable `readonly` DTOs, constructor-injected domain services, Eloquent Policies, Spatie Model States (`VmState`), and a pluggable hypervisor driver layer (`HypervisorDriverInterface`).
- **Frontend Web App:** **Next.js 16** (App Router, React 19, TypeScript, Tailwind CSS v4) organized with Route Groups (`(auth)` and `(dashboard)`), scoped domain contexts, bilingual i18n (`en` / `bg`), Dark/Light/OS themes, and real-time Echo WebSocket synchronization.
- **Console Proxy:** A standalone **Node.js 26** microservice (`console-proxy`) that redeems single-use 60-second Redis tickets (`GETDEL`) and pipes `xterm.js` WebSocket frames over mTLS to Incus/LXD.
- **Data & Messaging:** **MySQL 8.4 LTS** (transactional state + privilege-separated audit tables), **VictoriaMetrics** (single-node time-series telemetry on an isolated `internal: true` `metrics-network`), **Redis 7 Alpine** (queues, distributed locks, cache, console tickets), and **Laravel Reverb** (real-time WebSocket broadcasting).

```mermaid
flowchart TB
    Browser["Browser Client<br/>(Next.js 16 / React 19 / Echo / xterm.js)"]

    subgraph Docker["Docker Bridge Network (app-network)"]
        Nginx["Nginx Reverse Proxy<br/>(:80 HTTP / :443 HTTPS)"]
        Frontend["Next.js 16 Server<br/>(:3000)"]
        Backend["Laravel 13 PHP-FPM<br/>(:9000)"]
        Reverb["Laravel Reverb WS<br/>(:8080)"]
        ConsoleProxy["console-proxy (Node 26)<br/>(:8085)"]
        Queue["queue-worker (fast)<br/>(high, metrics, default)"]
        QueueHeavy["queue-worker-heavy<br/>(heavy, default)"]
        Scheduler["scheduler<br/>(php artisan schedule:work)"]
        IncusEvents["incus-events<br/>(php artisan incus:listen)"]
        MySQL[("MySQL 8.4 LTS<br/>(:3306 internal)")]
        Redis[("Redis 7 Alpine<br/>(:6379 internal)")]
    end

    subgraph MetricsNet["Isolated Metrics Network (metrics-network, internal)"]
        VictoriaMetrics[("VictoriaMetrics<br/>(:8428 internal)")]
    end

    Incus["Incus / LXD Hypervisor Nodes<br/>(mTLS REST & WSS :8443)"]

    Browser --> Nginx
    Nginx -->|"/"| Frontend
    Nginx -->|"/api/v1, /sanctum, /docs"| Backend
    Nginx -->|"/app/{key}"| Reverb
    Nginx -->|"/console (WSS)"| ConsoleProxy

    Backend --> MySQL
    Backend --> Redis
    Backend --> VictoriaMetrics
    Backend --> Reverb
    Queue --> MySQL
    Queue --> Redis
    Queue --> VictoriaMetrics
    QueueHeavy --> MySQL
    QueueHeavy --> Redis
    Scheduler --> MySQL
    Scheduler --> Redis
    IncusEvents --> MySQL
    IncusEvents --> Redis

    ConsoleProxy -->|"GETDEL ticket"| Redis
    Backend -->|"mTLS (:8443)"| Incus
    Queue -->|"mTLS (:8443)"| Incus
    QueueHeavy -->|"mTLS (:8443)"| Incus
    IncusEvents -->|"mTLS Events (:8443)"| Incus
    ConsoleProxy -->|"WSS Secret + SPKI Pin (:8443)"| Incus
```

## 2. Backend Domain Architecture

### 2.1 Core Eloquent Models (`backend/app/Models/`)

1. **`User`** — Tenant and administrator accounts (`HasApiTokens`, `HasRoles`) with lifecycle states (`pending`, `active`, `suspended`, `inactive`, `deleting`, `deletion_failed`) and restriction metadata (`status_reason`, `status_note`, `status_changed_at`, `status_changed_by_id`, `status_changed_by_source`). Generates isolated per-tenant Incus projects (`proj-{uuid}`) via `ensureProjectName()`. Transitioning to `suspended` atomically bumps `session_version`, revokes Sanctum tokens, closes active console sessions, locks eligible workloads with `account_suspended`, and dispatches per-VM `EnforceVmSuspensionJob` on the `high` queue.
2. **`UserQuota` & `QuotaGroup`** — Tiered resource plans and per-user limits for VMs, vCPU cores, RAM, disk, public IPs, and snapshots (`-1` denotes unlimited `∞`). Editing a `QuotaGroup` automatically synchronizes all assigned users.
3. **`Host`** — Hypervisor cluster nodes (`incus`, `lxd`, or `fake` driver) with `status` (`ok`, `unreachable`, `not_trusted`, `fingerprint_mismatch`, `error`), capacity boundaries, pinned TLS certificate fingerprint, and `needs_retrust` flag.
4. **`VirtualMachine`** — Customer workloads (KVM VMs and LXC containers) managed via `VmState` (`Provisioning`, `Running`, `Stopped`, `Suspended` [runtime pause/freeze], `Deleting`, `Deleted`, `Failed`). Carries `resources_held` (boolean) so `Failed` VMs with unconfirmed deletion keep holding IP allocations, quota, and host capacity, and multi-source policy locks stored in `vm_locks` (`UNIQUE(virtual_machine_id, scope)` for `admin`, `external`, and `account`, modeled by `VmLock` and `VmLockScope`) enforced by `SuspendVmAction`, `UnsuspendVmAction`, and `EnforceVmSuspensionJob`. Dispatches `VirtualMachineStatusUpdated` (tenant-safe lock fields only) and `AdminVirtualMachineStatusUpdated` (full lock metadata) on state, lock, and IP mutations.
5. **`VmSnapshot`** — Crash-consistent point-in-time disk captures (`creating`, `ready`, `restoring`, `deleting`, `failed`) with `source` discriminator (`manual`, `scheduled`).
6. **`IpPool` & `IpAllocation`** — Ranged IPv4 and IPv6 (`ip_version`) subnet pools (`routed`, `bridged`, `macvlan`, or `manual` mode) and individual IP allocations (`allocated`, `cooling`).
7. **`Image` & `ImageTypeProfile`** — Curated OS image catalog and per-type (`container` / `virtual-machine`) capability profiles (`has_cloud_init`, `has_agent`, `ssh_server`, `default_user`).
8. **`SshKey` & `AccessProvision`** — Customer SSH public key vault and ephemeral `APP_KEY`-encrypted guest password material with bounded TTL.
9. **`VpsPlan`, `VpsPlanVersion` & `VpsPlanChange`** — Versioned VPS product catalog and async online plan-change orchestration records.
10. **`PanelCertificate`** — Self-signed `secp384r1` mTLS client certificate and encrypted private key (`active`, `retiring`, `revoked`).
11. **`ServiceToken`, `WebhookEndpoint`, `WebhookDelivery` & `IdempotencyKey`** — Scoped `srv_` external API tokens, HMAC-SHA256 outbound webhooks, and per-actor idempotency records.
12. **`AuditLog` & `AuditSeal`** — Tamper-evident audit events and periodic SHA-256 + HMAC cryptographic seals.
13. **`DriftReport`** — Records of state discrepancies detected between the control-plane database and live Incus/LXD hypervisors, classified by `DriftSeverity` (`critical`, `warning`, `info`), including idempotent open `orphan_instance` and `cleanup_failed` records for unconfirmed VM deletions (`resources_held = true`). Managed through the admin-only `/admin/drift` workspace and `DriftManagementService` (`GET /api/v1/admin/drift`, `GET /api/v1/admin/drift/badge`, `POST /api/v1/admin/drift/{id}/recheck`, `POST /api/v1/admin/drift/{id}/sync-state`, and guarded `POST /api/v1/admin/drift/{id}/resolve`).
14. **`SystemSetting`** — Global key-value configuration (public registration toggle, allowed instance types, `allow_tenant_cloud_init`, metrics settings, SMTP settings).

### 2.2 Service & Driver Layer (`backend/app/Services/`)

- **`ProvisionInstanceAction` (`app/Actions/Vm/`) & Provisioning Pipeline (`app/Pipelines/Vm/Provision/`)** — Performs preflight validation, authorization, race-free quota and IP allocation inside database transactions with `lockForUpdate()` and Redis distributed locks, then dispatches `ProvisionVmJob` after commit.
- **`HypervisorManager` & Drivers (`IncusDriver`, `LxdDriver`, `FakeHypervisorDriver`)** — Implements `HypervisorDriverInterface` over mTLS REST (`/1.0/instances`, `/1.0/projects`, `/1.0/certificates`, `/1.0/events`).
- **`InstanceSpecBuilder` & Guest OS Adapters (`GuestOsResolver`, `GuestOsAdapterInterface`)** — Responsible for generating compliant Incus instance payloads (devices, root disk, `eth0` NIC, `agent:config` drive) and tailoring cloud-init networking and hypervisor configuration across distinct OS families.
- **`IncusTrustService` & `PanelCertificateService`** — Handles single-use trust token onboarding, TLS peer certificate fingerprint verification, and mTLS key rotation.
- **`ConsoleTicketService`** — Issues 60-second single-use Redis console tickets without exposing hypervisor credentials to the client.
- **`VmSnapshotService` & `LocalSnapshotTarget`** — Coordinates snapshot operations through `BackupTargetInterface` with per-VM mutex locks.
- **`AuditLogger` & `AuditSealService`** — Writes transactional and out-of-band fail-closed audit events and signs periodic HMAC hash chains.

---

## 3. Frontend Architecture (`frontend/src/`)

Routes are organized using **Next.js App Router Route Groups** (see [`frontend/AGENTS.md`](../../frontend/AGENTS.md)):

```text
src/app/
├── layout.tsx                        # Root providers: Theme -> I18n -> Toast -> Auth -> GlobalFilters
├── (auth)/                           # Unauthenticated routes (/reset-password, /verify-email)
└── (dashboard)/                      # Authenticated routes sharing DashboardProvider & DashboardShell
    ├── layout.tsx                    # Persistent Sidebar, Navbar, QuotaSection, FilterToolbar, Modals
    ├── page.tsx                      # -> / (Instances overview)
    ├── instances/page.tsx            # -> /instances (VmsTab)
    ├── snapshots/page.tsx            # -> /snapshots (Global SnapshotsTab)
    ├── networking/page.tsx           # -> /networking (NetworkingTab & IPAM)
    ├── plans/page.tsx                # -> /plans (Customer VPS Plans)
    ├── ssh-keys/page.tsx             # -> /ssh-keys (Tenant SSH Key Vault)
    ├── users/page.tsx                # -> /users (UsersTab, admin-only)
    ├── nodes/page.tsx                # -> /nodes (NodesTab, admin-only)
    ├── admin/plans/page.tsx          # -> /admin/plans (Admin VPS Plans & Plan Changes)
    ├── integrations/page.tsx         # -> /integrations (Service Tokens & Webhooks, admin-only)
    ├── audit/page.tsx                # -> /audit (AuditLogTab, admin-only)
    └── activity/page.tsx             # -> /activity (Tenant activity log)
```

- **State & Caching:** Domain hooks (`useVms`, `useNetworking`, `useUsers`) use `useCachedFetch` with session-isolated cache keys (`user?.id`), `AbortController` request cancellation, and automatic cache clearing on login/logout/impersonation.
- **Real-Time Synchronization:** `useDashboardRealtime` subscribes to `private-users.{userId}` and `private-admin.workloads` over Laravel Echo, updating VM and snapshot badges in place without page reloads.

---

## 4. Core Lifecycle Flows

### 4.1 Instance Provisioning Flow

```mermaid
sequenceDiagram
    participant UI as Next.js Dashboard
    participant API as VirtualMachineController
    participant Act as ProvisionInstanceAction
    participant DB as MySQL 8.4
    participant Queue as queue-worker-heavy (heavy queue)
    participant Incus as Incus Hypervisor
    participant WS as Laravel Reverb

    UI->>API: POST /api/v1/vms
    API->>Act: handle(user, CreateVmDTO)
    Act->>DB: Transaction + lockForUpdate (UserQuota, Host & IpAllocation)
    Act->>DB: Insert VirtualMachine (status = Provisioning)
    Act->>Queue: Dispatch ProvisionVmJob to heavy queue (afterCommit)
    API-->>UI: 202 Accepted (Provisioning badge)
    Queue->>Incus: mTLS POST /1.0/instances & startInstance
    Queue->>DB: Transition status -> Running
    DB->>WS: Broadcast VirtualMachineStatusUpdated
    WS-->>UI: Live update status -> Running
```

> **Note:** `ProvisionVmJob` is dispatched to the `heavy` queue and processed by `queue-worker-heavy`, isolating long-running provisioning tasks from fast control-plane jobs on `high`, `metrics`, and `default`.

### 4.2 WebSocket Broadcasting Channels (`backend/routes/channels.php`)

- **Endpoint:** `/api/v1/broadcasting/auth` (authenticated via the session cookie and `X-XSRF-TOKEN`, with `X-Ognivo-Activity: passive`).
- **`private-users.{id}`:** Receives `VirtualMachineStatusUpdated` and `SnapshotStatusUpdated` events for workloads owned by user `{id}`.
- **`private-admin.workloads`:** Receives cluster-wide workload and snapshot updates for users with the `admin` role.
