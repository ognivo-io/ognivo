<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Enums\DriftSeverity;
use App\Models\DriftReport;
use App\Support\Cast;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Override;

/**
 * API Resource transforming an infrastructure DriftReport for administrators.
 *
 * @property-read DriftReport $resource
 *
 * @mixin DriftReport
 */
final class DriftReportResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    #[Override]
    public function toArray(Request $request): array
    {
        $drift = $this->resource;
        $vm = $drift->relationLoaded('virtualMachine') ? $drift->virtualMachine : null;
        $volume = $drift->relationLoaded('storageVolume') ? $drift->storageVolume : null;
        $host = $drift->relationLoaded('host') ? $drift->host : null;
        $resourcesHeld = $vm !== null && (bool) $vm->resources_held;
        $volumeResourcesHeld = $volume !== null && (bool) $volume->resources_held;

        $canManualResolve = ! (
            (in_array($drift->kind, ['orphan_instance', 'cleanup_failed'], true) && $resourcesHeld)
            || (in_array($drift->kind, ['orphan_volume', 'volume_missing_on_host'], true) && $volumeResourcesHeld)
        );

        $rawPlanChangeId = $drift->getAttribute('active_plan_change_id');
        $activePlanChangeId = $rawPlanChangeId !== null ? Cast::int($rawPlanChangeId) : null;

        return [
            'id' => $drift->id,
            'host_id' => $drift->host_id,
            'host' => $host !== null ? [
                'id' => $host->id,
                'name' => $host->name,
                'endpoint_url' => $host->endpoint_url,
                'status' => $host->status->getValue(),
            ] : null,
            'virtual_machine_id' => $drift->virtual_machine_id,
            'virtual_machine' => $vm !== null ? [
                'id' => $vm->id,
                'name' => $vm->name,
                'status' => $vm->status->getValue(),
                'user_id' => $vm->user_id,
                'resources_held' => (bool) $vm->resources_held,
                'cpu_cores' => $vm->cpu_cores,
                'ram_mb' => $vm->ram_mb,
                'disk_gb' => $vm->disk_gb,
                'ipv4_address' => $vm->ipv4_address,
                'ipv6_address' => $vm->ipv6_address,
            ] : null,
            'storage_volume_id' => $drift->storage_volume_id,
            'storage_volume' => $volume !== null ? [
                'id' => $volume->id,
                'label' => $volume->label,
                'incus_name' => $volume->incus_name,
                'incus_project' => $volume->incus_project,
                'content_type' => $volume->content_type->value,
                'size_gb' => $volume->size_gb,
                'status' => (string) $volume->status,
                'user_id' => $volume->user_id,
                'host_storage_pool_id' => $volume->host_storage_pool_id,
                'resources_held' => (bool) $volume->resources_held,
                'error' => $volume->error,
            ] : null,
            'instance_name' => $drift->instance_name,
            'incus_project' => $drift->incus_project,
            'kind' => $drift->kind,
            'severity' => DriftSeverity::forKind($drift->kind)->value,
            'expected_state' => $drift->expected_state,
            'actual_state' => $drift->actual_state,
            'details' => $drift->details,
            'can_manual_resolve' => $canManualResolve,
            'active_plan_change_id' => $activePlanChangeId,
            'resolved_at' => $drift->resolved_at?->toISOString(),
            'created_at' => $drift->created_at?->toISOString(),
            'updated_at' => $drift->updated_at?->toISOString(),
        ];
    }
}
