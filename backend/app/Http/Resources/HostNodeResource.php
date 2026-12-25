<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\Host;
use App\Models\VirtualMachine;
use App\Services\HostCapacityGuard;
use App\Services\HostSelector;
use App\Services\Storage\PoolCapacityGuard;
use App\Support\Cast;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Override;

/**
 * API Resource transforming Host cluster node entity.
 *
 * @property-read Host $resource
 *
 * @mixin Host
 */
final class HostNodeResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    #[Override]
    public function toArray(Request $request): array
    {
        $host = $this->resource;

        $guard = app(HostCapacityGuard::class);
        $poolGuard = app(PoolCapacityGuard::class);
        $isLightweight = (bool) $host->getAttribute('lightweight_resource')
            || $request->routeIs('admin.ip_pools.*', 'admin.ip-pools.*', 'ip_pools.*', 'ip-pools.*', 'admin.images.*', 'images.*');
        $committed = ['cpu' => 0, 'ram' => 0, 'disk' => 0];

        /** @var mixed $precomputed */
        $precomputed = $host->getAttribute('precomputed_committed_usage');

        if (is_array($precomputed) && isset($precomputed['cpu'], $precomputed['ram'], $precomputed['disk'])) {
            $committed = [
                'cpu' => Cast::int($precomputed['cpu']),
                'ram' => Cast::int($precomputed['ram']),
                'disk' => Cast::int($precomputed['disk']),
            ];
        } elseif ($host->relationLoaded('virtualMachines')) {
            $activeVms = $host->virtualMachines->filter(
                static fn (VirtualMachine $vm): bool => $vm->consumesResources()
            );
            $committed = [
                'cpu' => Cast::int($activeVms->sum('cpu_cores')),
                'ram' => Cast::int($activeVms->sum('ram_mb')),
                'disk' => Cast::int($activeVms->sum('disk_gb')),
            ];
        } elseif (! $isLightweight) {
            $committed = $guard->getCommittedUsage($host);
        }

        /** @var mixed $precomputedDiskAggregate */
        $precomputedDiskAggregate = $host->getAttribute('precomputed_disk_aggregate');
        $reserves = $guard->getHostReserves();
        $reservedCpu = $isLightweight ? 0 : $reserves['cpu'];
        $reservedRam = $isLightweight ? 0 : $reserves['ram'];
        $usableCpu = $isLightweight ? 0 : max(0, (int) $host->total_cpu_cores - $reservedCpu);
        $usableRam = $isLightweight ? 0 : max(0, (int) $host->total_ram_mb - $reservedRam);

        if (is_array($precomputedDiskAggregate) && isset($precomputedDiskAggregate['total_gb'], $precomputedDiskAggregate['used_gb'], $precomputedDiskAggregate['committed_gb'], $precomputedDiskAggregate['max_allocatable_gb'], $precomputedDiskAggregate['free_gb'])) {
            $diskAggregate = [
                'total_gb' => Cast::int($precomputedDiskAggregate['total_gb']),
                'used_gb' => Cast::int($precomputedDiskAggregate['used_gb']),
                'committed_gb' => Cast::int($precomputedDiskAggregate['committed_gb']),
                'max_allocatable_gb' => Cast::int($precomputedDiskAggregate['max_allocatable_gb']),
                'free_gb' => Cast::int($precomputedDiskAggregate['free_gb']),
            ];
            $cpuOvercommit = Cast::float($host->cpu_overcommit, 1.0);
            $ramOvercommit = Cast::float($host->ram_overcommit, 1.0);
            $max = [
                'cpu' => max(0.0, ((float) $host->total_cpu_cores * $cpuOvercommit) - (float) $reservedCpu),
                'ram' => max(0.0, ((float) $host->total_ram_mb * $ramOvercommit) - (float) $reservedRam),
                'disk' => (float) $diskAggregate['max_allocatable_gb'],
            ];
            $hasKnown = ! $host->capacity_source->isUnknown()
                && $host->total_cpu_cores > 0
                && $host->total_ram_mb > 0
                && (bool) $host->getAttribute('precomputed_has_active_root_pool');
            $physCpu = $hasKnown ? $usableCpu : 0;
            $physRam = $hasKnown ? $usableRam : 0;
            $maxInstance = [
                'cpu' => $hasKnown ? min($physCpu, max(0, (int) floor($max['cpu'] - (float) $committed['cpu']))) : 0,
                'ram' => $hasKnown ? min($physRam, max(0, (int) floor($max['ram'] - (float) $committed['ram']))) : 0,
                'disk' => $hasKnown ? Cast::int($host->getAttribute('precomputed_max_single_disk_gb')) : 0,
            ];
            $freeCpu = max(0, (int) floor($max['cpu'] - (float) $committed['cpu']));
            $freeRam = max(0, (int) floor($max['ram'] - (float) $committed['ram']));
        } elseif ($isLightweight) {
            $cpuOvercommit = Cast::float($host->cpu_overcommit, 1.0);
            $ramOvercommit = Cast::float($host->ram_overcommit, 1.0);
            $max = ['cpu' => 0.0, 'ram' => 0.0, 'disk' => 0.0];
            $maxInstance = ['cpu' => 0, 'ram' => 0, 'disk' => 0];
            $freeCpu = 0;
            $freeRam = 0;
            $diskAggregate = ['total_gb' => 0, 'used_gb' => 0, 'committed_gb' => 0, 'max_allocatable_gb' => 0, 'free_gb' => 0];
        } else {
            $host->loadMissing('storagePools');
            $max = $guard->getMaxAllocatable($host);
            $maxInstance = $guard->getMaxAllocatableForSingleInstance($host, $committed);

            $cpuOvercommit = Cast::float($host->cpu_overcommit, 1.0);
            $ramOvercommit = Cast::float($host->ram_overcommit, 1.0);

            $freeCpu = max(0, (int) floor($max['cpu'] - (float) $committed['cpu']));
            $freeRam = max(0, (int) floor($max['ram'] - (float) $committed['ram']));
            $diskAggregate = $poolGuard->getHostDiskAggregate($host);
        }

        $precomputedStoragePoolsCount = $host->getAttribute('precomputed_storage_pools_count');
        $storagePoolsCount = $precomputedStoragePoolsCount !== null
            ? Cast::int($precomputedStoragePoolsCount)
            : ($host->relationLoaded('storagePools') ? $host->storagePools->count() : ($isLightweight ? 0 : $host->storagePools()->count()));

        $precomputedPendingPoolsCount = $host->getAttribute('precomputed_pending_storage_pools_count');
        $pendingStoragePoolsCount = $precomputedPendingPoolsCount !== null
            ? Cast::int($precomputedPendingPoolsCount)
            : ($host->relationLoaded('storagePools')
                ? $host->storagePools->where('needs_review', true)->count()
                : ($isLightweight ? 0 : $host->storagePools()->where('needs_review', true)->count()));

        /** @var mixed $precomputedFamilies */
        $precomputedFamilies = $host->getAttribute('precomputed_ip_families_available');
        if (is_array($precomputedFamilies)) {
            $ipFamiliesAvailable = array_values(array_map(static fn (mixed $family): int => Cast::int($family), $precomputedFamilies));
        } elseif (! $isLightweight) {
            $ipFamiliesAvailable = app(HostSelector::class)->availableIpFamilies($host);
        } else {
            $ipFamiliesAvailable = null;
        }

        return [
            'id' => $host->id,
            'name' => $host->name,
            'region' => $host->region,
            'endpoint_url' => $host->endpoint_url,
            'driver' => $host->driver,
            'server_version' => $host->server_version,
            'server_fingerprint' => $host->server_fingerprint,
            'server_public_key_pin' => $host->server_public_key_pin,
            'status' => $host->status->getValue(),
            'needs_retrust' => (bool) $host->needs_retrust,
            'last_checked_at' => $host->last_checked_at?->toISOString(),
            'has_token' => $host->token !== null && $host->token !== '',
            'is_active' => (bool) $host->is_active,
            'auto_attach_images' => (bool) $host->auto_attach_images,
            'volumes_supported' => $isLightweight ? false : $poolGuard->hasEligibleVolumePool($host),
            'ip_families_available' => $this->when($ipFamiliesAvailable !== null, $ipFamiliesAvailable),
            'total_cpu_cores' => $host->total_cpu_cores,
            'total_ram_mb' => $host->total_ram_mb,
            'cpu_overcommit' => $cpuOvercommit,
            'ram_overcommit' => $ramOvercommit,
            'storage_pools_count' => $storagePoolsCount,
            'pending_storage_pools_count' => $pendingStoragePoolsCount,
            'capacity_source' => $host->capacity_source->value,
            'capacity_synced_at' => $host->capacity_synced_at?->toISOString(),
            'metrics_health' => [
                'last_success_at' => $host->metrics_last_success_at?->toISOString(),
                'last_error_at' => $host->metrics_last_error_at?->toISOString(),
                'last_error' => $host->metrics_last_error,
                'last_duration_ms' => $host->metrics_last_duration_ms,
                'consecutive_failures' => Cast::int($host->metrics_consecutive_failures),
                'backoff_until' => $host->metrics_backoff_until?->toISOString(),
            ],
            'max_instance' => [
                'cpu_cores' => $maxInstance['cpu'],
                'ram_mb' => $maxInstance['ram'],
                'disk_gb' => $maxInstance['disk'],
            ],
            'capacity' => [
                'source' => $host->capacity_source->value,
                'synced_at' => $host->capacity_synced_at?->toISOString(),
                'cpu' => [
                    'total' => $host->total_cpu_cores,
                    'reserved' => $reservedCpu,
                    'usable' => $usableCpu,
                    'committed' => $committed['cpu'],
                    'free' => $freeCpu,
                    'overcommit' => $cpuOvercommit,
                    'max_allocatable' => max(0, (int) floor((float) $max['cpu'])),
                ],
                'ram' => [
                    'total' => $host->total_ram_mb,
                    'reserved' => $reservedRam,
                    'usable' => $usableRam,
                    'committed' => $committed['ram'],
                    'free' => $freeRam,
                    'overcommit' => $ramOvercommit,
                    'max_allocatable' => max(0, (int) floor((float) $max['ram'])),
                ],
                'disk' => [
                    'total' => $diskAggregate['total_gb'],
                    'used' => $diskAggregate['used_gb'],
                    'committed' => $diskAggregate['committed_gb'],
                    'free' => $diskAggregate['free_gb'],
                    'max_allocatable' => $diskAggregate['max_allocatable_gb'],
                ],
            ],
            'settings' => $host->settings,
            'virtual_machines_count' => $this->whenCounted('virtualMachines'),
            'ip_pools_count' => $this->whenCounted('ipPools'),
            'unresolved_drifts_count' => Cast::int($host->getAttribute('precomputed_unresolved_drifts_count')),
            'created_at' => $host->created_at?->toISOString(),
            'updated_at' => $host->updated_at?->toISOString(),
        ];
    }
}
