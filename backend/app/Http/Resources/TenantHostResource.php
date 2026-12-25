<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Enums\Storage\VolumeContentType;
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
 * API Resource transforming Host cluster node entity for tenant visibility.
 *
 * @property-read Host $resource
 *
 * @mixin Host
 */
final class TenantHostResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    #[Override]
    public function toArray(Request $request): array
    {
        $host = $this->resource;

        $guard = app(HostCapacityGuard::class);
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
        } elseif ($request->routeIs('hosts.active')) {
            $committed = $guard->getCommittedUsage($host);
        }

        $maxInstance = $guard->getMaxAllocatableForSingleInstance($host, $committed);

        /** @var mixed $precomputedFamilies */
        $precomputedFamilies = $host->getAttribute('precomputed_ip_families_available');
        if (is_array($precomputedFamilies)) {
            $ipFamiliesAvailable = array_values(array_map(static fn (mixed $family): int => Cast::int($family), $precomputedFamilies));
        } elseif (! $request->routeIs('admin.ip_pools.*', 'admin.ip-pools.*', 'ip_pools.*', 'ip-pools.*', 'admin.images.*', 'images.*')) {
            $ipFamiliesAvailable = app(HostSelector::class)->availableIpFamilies($host);
        } else {
            $ipFamiliesAvailable = null;
        }

        $poolGuard = app(PoolCapacityGuard::class);
        $volumesSupported = $poolGuard->hasEligibleVolumePool($host);

        return [
            'id' => $host->id,
            'name' => $host->name,
            'region' => $host->region,
            'driver' => $host->driver,
            'status' => $host->status->getValue(),
            'is_active' => (bool) $host->is_active,
            'ip_families_available' => $this->when($ipFamiliesAvailable !== null, $ipFamiliesAvailable),
            'volumes_supported' => $volumesSupported,
            'max_volume_gb' => [
                'block' => $volumesSupported ? $poolGuard->getMaxSingleVolumeGb($host, VolumeContentType::Block) : 0,
                'filesystem' => $volumesSupported ? $poolGuard->getMaxSingleVolumeGb($host, VolumeContentType::Filesystem) : 0,
            ],
            'max_instance' => [
                'cpu_cores' => $maxInstance['cpu'],
                'ram_mb' => $maxInstance['ram'],
                'disk_gb' => $maxInstance['disk'],
            ],
        ];
    }
}
