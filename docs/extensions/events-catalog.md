# Domain Events Catalog

Ognivo Core emits **18 stable domain events** covering instance lifecycles, compute hosts, storage operations, access control, and scheduled maintenance, plus **14 `@experimental` VPS plan and plan-change events** (`App\Events\Vps\*`). Extensions can listen to these events in-process via Laravel's event dispatcher or out-of-process via [Webhooks](./webhooks-and-tokens.md).

---

## Event Contract & Base Class

All 18 stable domain events, plus the 14 experimental VPS plan events, implement `App\Events\Contracts\OgnivoEventInterface` (`backend/app/Events/Contracts/OgnivoEventInterface.php`) and extend `App\Events\AbstractOgnivoEvent` (`backend/app/Events/AbstractOgnivoEvent.php`).

### `OgnivoEventInterface`

| Method | Return Type | Description |
| --- | --- | --- |
| `getEventName()` | `string` | Unique dot-notation event identifier (e.g. `"instance.created"`). |
| `getPayload()` | `array<string, mixed>` | JSON-serializable structured payload for listeners and webhooks. |
| `getOccurredAt()` | `DateTimeImmutable` | Immutable UTC timestamp recorded when the event was constructed. |
| `getActor()` | `?array{type: string, id: string\|null, label: string\|null}` | Contextual initiator (`user`, `system` / service token, or `null`). |

### Actor Resolution

`AbstractOgnivoEvent` resolves `$actor` automatically unless explicitly passed to the constructor:

1. If `App\Audit\AuditContext` is bound and populated with a non-default actor (`actorId !== null`, `actorLabel !== null`, or `actorType !== 'user'`), `$actor` reflects that context (for example `type: "system"`, `label: "service_token:<name>"`).
2. Otherwise, if an authenticated `App\Models\User` is present via `Auth::user()`, `$actor` is populated with `type: "user"`, `id: (string) $user->id`, and `label: $user->email ?: $user->name`.
3. If neither is available (e.g. an unauthenticated CLI process without context), `getActor()` returns `null`.

---

## Transaction Boundary & After-Commit Guarantee

`AbstractOgnivoEvent` implements Laravel's `Illuminate\Contracts\Events\ShouldDispatchAfterCommit`:

```php
abstract class AbstractOgnivoEvent implements OgnivoEventInterface, ShouldDispatchAfterCommit
```

Core services (such as `VmLifecycleService`, `HostNodeService`, and `VmSnapshotService`) dispatch domain events inside `DB::transaction(...)` blocks alongside state mutations and audit log writes. Because of `ShouldDispatchAfterCommit`:

- Listeners and webhook subscribers are **never invoked until the outermost database transaction commits**.
- If an operation fails, throws an exception, or rolls back, the event is **automatically discarded**—preventing phantom notifications, billing entries, or DNS updates.

---

## Listening to Events in an Extension

You can listen to a specific event class or subscribe to `OgnivoEventInterface` to handle all 18 stable domain events, plus the 14 experimental VPS plan events, uniformly:

```php
<?php

declare(strict_types=1);

namespace Acme\DnsSync\Listeners;

use App\Events\Contracts\OgnivoEventInterface;
use App\Events\Instance\InstanceCreated;
use App\Events\Instance\InstanceTerminated;
use Illuminate\Contracts\Events\Dispatcher;

final class InstanceDnsSubscriber
{
    public function handleCreated(InstanceCreated $event): void
    {
        $payload = $event->getPayload();
        // $payload['instance_id'], $payload['hostname'], etc.
    }

    public function handleAny(OgnivoEventInterface $event): void
    {
        // Fires only after DB transaction commit
        $name = $event->getEventName();
        $occurredAt = $event->getOccurredAt();
    }

    public function subscribe(Dispatcher $events): void
    {
        $events->listen(InstanceCreated::class, [self::class, 'handleCreated']);
        $events->listen(OgnivoEventInterface::class, [self::class, 'handleAny']);
    }
}
```

Register the subscriber in your extension's `ServiceProvider::boot()` via `Event::subscribe(InstanceDnsSubscriber::class)`.

---

## Complete Catalog of Domain Events (18 Events)

> [!NOTE]
> **Backward compatibility:** All domain event contracts (`OgnivoEventInterface`) remain strictly backward-compatible. Existing payload keys and types are untouched; any future IPv6 fields added to domain events are strictly additive and optional.

### Instance Events (6)

Namespace: `App\Events\Instance\`

| Event Name | Class | Payload Keys & Types |
| --- | --- | --- |
| `instance.created` | `InstanceCreated` | `instance_id` (`int`), `name` (`string`), `hostname` (`string`), `cpu` (`int`), `memory_mb` (`int`), `disk_gb` (`int`), `image` (`string`) |
| `instance.started` | `InstanceStarted` | `instance_id` (`int`), `name` (`string`), `status` (`string`, default `"running"`) |
| `instance.stopped` | `InstanceStopped` | `instance_id` (`int`), `name` (`string`), `status` (`string`, default `"stopped"`) |
| `instance.rebooted` | `InstanceRebooted` | `instance_id` (`int`), `name` (`string`), `status` (`string`, default `"running"`) |
| `instance.terminated` | `InstanceTerminated` | `instance_id` (`int`), `name` (`string`) |
| `instance.resized` | `InstanceResized` | `instance_id` (`int`), `old_specs` (`array{cpu?: int, memory_mb?: int, disk_gb?: int, net_download_mbps?: int\|null, net_upload_mbps?: int\|null}`), `new_specs` (`array{cpu?: int, memory_mb?: int, disk_gb?: int, net_download_mbps?: int\|null, net_upload_mbps?: int\|null}`), and optional (omitted when `null`): `operation_id` (`string`), `from_plan_version_id` (`int`), `to_plan_version_id` (`int`) |

### Host Events (4)

Namespace: `App\Events\Host\`

| Event Name | Class | Payload Keys & Types |
| --- | --- | --- |
| `host.registered` | `HostRegistered` | `host_id` (`int`), `name` (`string`), `hostname` (`string`), `ip_address` (`string`) |
| `host.status_updated` | `HostStatusUpdated` | `host_id` (`int`), `old_status` (`string`), `new_status` (`string`) |
| `host.maintenance_entered` | `HostMaintenanceEntered` | `host_id` (`int`), `reason` (`string`, default `""`) |
| `host.maintenance_exited` | `HostMaintenanceExited` | `host_id` (`int`) |

### Storage Events (4)

Namespace: `App\Events\Storage\`

| Event Name | Class | Payload Keys & Types |
| --- | --- | --- |
| `storage.volume_created` | `VolumeCreated` | `volume_id` (`int`), `name` (`string`), `size_gb` (`int`), `pool` (`string`) |
| `storage.volume_attached` | `VolumeAttached` | `volume_id` (`int`), `instance_id` (`int`), `device_path` (`string`) |
| `storage.volume_detached` | `VolumeDetached` | `volume_id` (`int`), `instance_id` (`int`) |
| `storage.volume_resized` | `VolumeResized` *(experimental)* | `volume_id` (`int`), `old_size_gb` (`int`), `new_size_gb` (`int`) |
| `storage.volume_deleted` | `VolumeDeleted` *(experimental)* | `volume_id` (`int`), `name` (`string`), `pool` (`string`) |
| `storage.snapshot_created` | `SnapshotCreated` | `snapshot_id` (`int`), `instance_id` (`int`), `name` (`string`) |

### Access & System Events (4)

Namespace: `App\Events\Access\`

| Event Name | Class | Payload Keys & Types |
| --- | --- | --- |
| `access.user_role_assigned` | `UserRoleAssigned` | `user_id` (`int`), `role` (`string`) |
| `access.service_token_created` | `ServiceTokenCreated` | `token_id` (`int`), `name` (`string`), `abilities` (`array<int, string>`) |
| `access.service_token_revoked` | `ServiceTokenRevoked` | `token_id` (`int`), `name` (`string`), `token_prefix` (`string\|null`), `revoked_by_user_id` (`int\|null`) |
| `system.maintenance_window_scheduled` | `MaintenanceWindowScheduled` | `title` (`string`), `starts_at` (`string`), `ends_at` (`string`) |

> **Note:** `MaintenanceWindowScheduled` resides in the `App\Events\Access` namespace while returning `"system.maintenance_window_scheduled"` from `getEventName()`. Always filter webhooks and listeners by `getEventName()` or the class FQCN.

---

## Experimental Events (`@experimental` — 14 Events)

> [!NOTE]
> **Status: Developer Preview (`@experimental`)**  
> All events under `App\Events\Vps\` are in Developer Preview and may evolve in minor `1.x` releases before freezing under the [Stability Policy](./stability-policy.md). Like core events, they extend `AbstractOgnivoEvent` and implement `ShouldDispatchAfterCommit`.

Namespace: `App\Events\Vps\`

### VPS Plan Events (6)

| Event Name | Class | Payload Keys & Types |
| --- | --- | --- |
| `vps.plan.created` | `VpsPlanCreated` | `vps_plan_id` (`int`), `slug` (`string`), `name` (`string`), `status` (`string`), `draft_version_id` (`int\|null`) |
| `vps.plan.updated` | `VpsPlanUpdated` | `vps_plan_id` (`int`), `slug` (`string`), `name` (`string`), `sort_order` (`int`), `status` (`string`) |
| `vps.plan.published` | `VpsPlanPublished` | `vps_plan_id` (`int`), `slug` (`string`), `name` (`string`), `current_version_id` (`int`) |
| `vps.plan.unpublished` | `VpsPlanUnpublished` | `vps_plan_id` (`int`), `slug` (`string`), `name` (`string`) |
| `vps.plan.archived` | `VpsPlanArchived` | `vps_plan_id` (`int`), `slug` (`string`), `name` (`string`) |
| `vps.plan.unarchived` | `VpsPlanUnarchived` | `vps_plan_id` (`int`), `slug` (`string`), `name` (`string`) |

### VPS Plan Version Events (2)

| Event Name | Class | Payload Keys & Types |
| --- | --- | --- |
| `vps.plan.version.created` | `VpsPlanVersionCreated` | `vps_plan_id` (`int`), `vps_plan_version_id` (`int`), `cpu_cores` (`int`), `ram_mb` (`int`), `disk_gb` (`int`), `instance_type` (`string`), `net_download_mbps` (`int\|null`), `net_upload_mbps` (`int\|null`), `change_summary` (`string\|null`) |
| `vps.plan.version.published` | `VpsPlanVersionPublished` | `vps_plan_id` (`int`), `vps_plan_version_id` (`int`), `version` (`int`), `superseded_version_id` (`int\|null`), `cpu_cores` (`int`), `ram_mb` (`int`), `disk_gb` (`int`), `instance_type` (`string`), `net_download_mbps` (`int\|null`), `net_upload_mbps` (`int\|null`) |

### VPS Plan Change Events (6)

| Event Name | Class | Payload Keys & Types |
| --- | --- | --- |
| `vps.plan_change.requested` | `VpsPlanChangeRequested` | `vps_plan_change_id` (`int`), `public_id` (`string`), `virtual_machine_id` (`int`), `user_id` (`int`), `from_version_id` (`int\|null`), `to_version_id` (`int`), `old_resources` (`array<string, mixed>`), `new_resources` (`array<string, mixed>`) |
| `vps.plan_change.started` | `VpsPlanChangeStarted` | `vps_plan_change_id` (`int`), `public_id` (`string`), `virtual_machine_id` (`int`), `user_id` (`int`), `from_version_id` (`int\|null`), `to_version_id` (`int`) |
| `vps.plan_change.completed` | `VpsPlanChangeCompleted` | `vps_plan_change_id` (`int`), `public_id` (`string`), `virtual_machine_id` (`int`), `user_id` (`int`), `from_version_id` (`int\|null`), `to_version_id` (`int`), `old_resources` (`array<string, mixed>`), `new_resources` (`array<string, mixed>`) |
| `vps.plan_change.failed` | `VpsPlanChangeFailed` | `vps_plan_change_id` (`int`), `public_id` (`string`), `virtual_machine_id` (`int`), `user_id` (`int`), `from_version_id` (`int\|null`), `to_version_id` (`int`), `error_code` (`string\|null`), `error_message` (`string\|null`), `stage` (`string\|null`) |
| `vps.plan_change.cancelled` | `VpsPlanChangeCancelled` | `vps_plan_change_id` (`int`), `public_id` (`string`), `virtual_machine_id` (`int`), `user_id` (`int`), `from_version_id` (`int\|null`), `to_version_id` (`int`) |
| `vps.plan_change.reconciliation_required` | `VpsPlanChangeReconciliationRequired` | `vps_plan_change_id` (`int`), `public_id` (`string`), `virtual_machine_id` (`int`), `user_id` (`int`), `from_version_id` (`int\|null`), `to_version_id` (`int`), `error_code` (`string\|null`), `error_message` (`string\|null`), `stage` (`string\|null`) |

---

## Real-Time WebSocket Broadcast Events (`ShouldBroadcast`)

In addition to `OgnivoEventInterface` domain events, Ognivo broadcasts real-time instance status and network changes over Reverb WebSockets via `App\Events\VirtualMachineStatusUpdated` (`private-users.{userId}`) and `App\Events\AdminVirtualMachineStatusUpdated` (`private-admin.workloads`), both using the broadcast event alias `'VirtualMachineStatusUpdated'`.

### Delta Payload (`is_delta: true`)

When runtime keys (`status`, `ipv4_address`, `ipv6_address`, `network_status`, `ipv6_network_status`, `access_status`, `access_error`, `access_warnings`, `metadata`) change on an existing instance, a lightweight delta payload is broadcast under `vm`. Dual-stack IPv6 fields (`ipv6`, `ipv6_address`, `ipv6_network_status`) and guest access fields (`access_status`, `access_error`, `access_warnings`) are strictly additive alongside the existing keys:

| Key | Type | Notes |
| --- | --- | --- |
| `id` | `int` | Virtual machine ID |
| `status` | `string` | Instance lifecycle status |
| `failure_reason` | `string\|null` | Failure message from `metadata.failure_reason`, if any |
| `network_status` | `string\|null` | IPv4 network observation status (`NetworkStatus`) |
| `ipv4` | `string\|null` | Assigned IPv4 address (legacy alias) |
| `ipv4_address` | `string\|null` | Assigned IPv4 address |
| `ipv6` | `string\|null` | Assigned IPv6 address (additive) |
| `ipv6_address` | `string\|null` | Assigned IPv6 address (additive) |
| `ipv6_network_status` | `string\|null` | IPv6 network observation status (`NetworkStatus`, additive) |
| `access_status` | `string\|null` | Guest access provisioning status (`pending`, `applied`, `applied_unverified`, `failed`) |
| `access_error` | `string\|null` | Sanitized guest access failure code/message, if any |
| `access_warnings` | `list<string>` | Guest access warning codes (e.g. `root_ssh_password_may_be_refused`) |
| `host` | `array<string, mixed>\|null` | `HostNodeResource` payload (`AdminVirtualMachineStatusUpdated` only) |
| `updated_at` | `string` | ISO-8601 UTC timestamp |
| `is_delta` | `bool` | Always `true` for delta broadcasts |

### Full Payload (`is_delta: false`)

For structural changes (including instance creation), `vm` contains the full `VirtualMachineResource` payload with `is_delta: false` (and `host` included on `AdminVirtualMachineStatusUpdated`), preserving `ipv4_address`, `network_status`, `network.primary`, and `network.settings` while exposing additive IPv6 fields (`ipv6_address`, `ipv6_network_status`, `network.addresses`, `network.settings_by_family`, and `network.summary_status`).
