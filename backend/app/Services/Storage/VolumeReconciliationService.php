<?php

declare(strict_types=1);

namespace App\Services\Storage;

use App\Enums\Storage\StoragePoolStatus;
use App\Models\DriftReport;
use App\Models\Host;
use App\Models\HostStoragePool;
use App\Models\StorageVolume;
use App\Models\StorageVolumeAttachment;
use App\Models\VirtualMachine;
use App\Services\Hypervisor\Contracts\HypervisorDriverInterface;
use App\Services\Hypervisor\HypervisorManager;
use App\States\Vm\Deleted as VmDeleted;
use App\Support\Cast;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Reconciles custom storage volumes and VM disk device attachments between the database
 * and hypervisor hosts without creating false positives on unreachable or failing hosts.
 */
final readonly class VolumeReconciliationService
{
    public function __construct(
        private HypervisorManager $hypervisorManager,
    ) {}

    /**
     * Reconcile custom storage volumes across all active hosts or a targeted host.
     *
     * @return array{hosts_checked: int, drifts_detected: int, drifts_resolved: int}
     */
    public function reconcile(?Host $targetHost = null): array
    {
        $hosts = $targetHost !== null
            ? collect([$targetHost])
            : Host::query()->where('is_active', true)->whereIn('driver', ['incus', 'lxd', 'fake'])->get();

        $stats = [
            'hosts_checked' => 0,
            'drifts_detected' => 0,
            'drifts_resolved' => 0,
        ];

        foreach ($hosts as $host) {
            $stats['hosts_checked']++;
            $hostStats = $this->reconcileHost($host);
            $stats['drifts_detected'] += $hostStats['drifts_detected'];
            $stats['drifts_resolved'] += $hostStats['drifts_resolved'];
        }

        return $stats;
    }

    /**
     * @return array{drifts_detected: int, drifts_resolved: int}
     */
    private function reconcileHost(Host $host): array
    {
        $driver = $this->resolveDriver($host);
        if ($driver === null) {
            return ['drifts_detected' => 0, 'drifts_resolved' => 0];
        }

        try {
            $liveProjects = $driver->listProjects();
        } catch (Throwable $e) {
            Log::warning(sprintf('Volume reconciliation skipped unreachable host #%d (%s): %s', $host->id, $host->name, $e->getMessage()));

            return ['drifts_detected' => 0, 'drifts_resolved' => 0];
        }

        $stats = ['drifts_detected' => 0, 'drifts_resolved' => 0];
        $this->reconcileOrphanVolumes($host, $stats);
        $this->reconcilePoolProjectVolumes($host, $driver, $liveProjects, $stats);
        $this->reconcileAttachments($host, $driver, $stats);

        return $stats;
    }

    /**
     * Detect unconfirmed creates/deletes (resources_held=true in failed state, or stuck deleting > 5 min).
     *
     * @param  array{drifts_detected: int, drifts_resolved: int}  $stats
     */
    private function reconcileOrphanVolumes(Host $host, array &$stats): void
    {
        $staleDeletingCutoff = now()->subMinutes(5);
        $candidates = StorageVolume::query()
            ->where('host_id', $host->id)
            ->where('resources_held', true)
            ->where(static function (EloquentBuilder $query) use ($staleDeletingCutoff): void {
                $query->where('status', 'failed')
                    ->orWhere(static function (EloquentBuilder $inner) use ($staleDeletingCutoff): void {
                        $inner->where('status', 'deleting')->where('updated_at', '<=', $staleDeletingCutoff);
                    });
            })
            ->get();

        $activeOrphanIds = [];
        foreach ($candidates as $volume) {
            $activeOrphanIds[] = $volume->id;
            $created = $this->openDrift($host, 'orphan_volume', $volume->incus_name, $volume->incus_project, 'absent', (string) $volume->status, $volume->id, null, [
                'label' => $volume->label,
                'size_gb' => $volume->size_gb,
                'pool_id' => $volume->host_storage_pool_id,
                'resources_held' => true,
            ]);
            if ($created) {
                $stats['drifts_detected']++;
            }
        }

        $stats['drifts_resolved'] += $this->resolveStaleOrphans($host, $activeOrphanIds);
    }

    /**
     * Compare live custom volumes per (pool, project) against DB rows.
     *
     * @param  list<string>  $liveProjects
     * @param  array{drifts_detected: int, drifts_resolved: int}  $stats
     */
    private function reconcilePoolProjectVolumes(Host $host, HypervisorDriverInterface $driver, array $liveProjects, array &$stats): void
    {
        $pools = HostStoragePool::query()
            ->where('host_id', $host->id)
            ->where('status', StoragePoolStatus::Created->value)
            ->get();

        $managedProjects = collect($liveProjects)
            ->filter(static fn (string $p): bool => str_starts_with($p, 'proj-'))
            ->merge(StorageVolume::query()->where('host_id', $host->id)->pluck('incus_project'))
            ->unique()
            ->values()
            ->all();

        /** @var Collection<string, StorageVolume> $dbVolumes */
        $dbVolumes = collect();
        foreach (StorageVolume::query()->where('host_id', $host->id)->get() as $vol) {
            $dbVolumes->put($vol->host_storage_pool_id.'|'.$vol->incus_project.'|'.$vol->incus_name, $vol);
        }

        foreach ($pools as $pool) {
            if ($pool->driver->supportedVolumeTypes() === []) {
                continue;
            }

            foreach ($managedProjects as $project) {
                $this->reconcileSinglePoolProject($host, $driver, $pool, Cast::string($project), $dbVolumes, $stats);
            }
        }
    }

    /**
     * @param  Collection<string, StorageVolume>  $dbVolumes
     * @param  array{drifts_detected: int, drifts_resolved: int}  $stats
     */
    private function reconcileSinglePoolProject(
        Host $host,
        HypervisorDriverInterface $driver,
        HostStoragePool $pool,
        string $project,
        $dbVolumes,
        array &$stats,
    ): void {
        try {
            $liveVolumes = $driver->listCustomVolumes($host, $pool->name, $project);
        } catch (Throwable $e) {
            Log::warning(sprintf('Skipping custom volume check on host #%d pool [%s] project [%s]: %s', $host->id, $pool->name, $project, $e->getMessage()));

            return;
        }

        $liveNames = [];
        foreach ($liveVolumes as $live) {
            $name = $live['name'];
            $liveNames[$name] = true;
            $key = $pool->id.'|'.$project.'|'.$name;

            if (! $dbVolumes->has($key)) {
                $created = $this->openDrift($host, 'volume_missing_in_db', $name, $project, 'absent', $live['content_type'], null, null, [
                    'pool_id' => $pool->id,
                    'pool_name' => $pool->name,
                    'content_type' => $live['content_type'],
                    'used_by' => $live['used_by'],
                ]);
                if ($created) {
                    $stats['drifts_detected']++;
                }
            }
        }

        foreach ($dbVolumes as $volume) {
            if ($volume->host_storage_pool_id !== $pool->id || $volume->incus_project !== $project) {
                continue;
            }

            $existsLive = isset($liveNames[$volume->incus_name]);
            $expectsLive = in_array((string) $volume->status, ['available', 'resizing'], true)
                || ((string) $volume->status === 'failed' && $volume->resources_held);

            if ($expectsLive && ! $existsLive) {
                $created = $this->openDrift($host, 'volume_missing_on_host', $volume->incus_name, $project, (string) $volume->status, 'not_found', $volume->id, null, [
                    'pool_id' => $pool->id,
                    'pool_name' => $pool->name,
                    'label' => $volume->label,
                ]);
                if ($created) {
                    $stats['drifts_detected']++;
                }

                continue;
            }

            if ($existsLive) {
                $stats['drifts_resolved'] += $this->resolveByVolumeAndKind($host->id, $volume->id, 'volume_missing_on_host');
            }
        }

        $openMissingInDb = DriftReport::query()
            ->where('host_id', $host->id)
            ->where('incus_project', $project)
            ->where('kind', 'volume_missing_in_db')
            ->whereNull('resolved_at')
            ->get();

        foreach ($openMissingInDb as $drift) {
            $poolId = is_array($drift->details) ? ($drift->details['pool_id'] ?? null) : null;
            if ($poolId !== null && Cast::int($poolId) !== $pool->id) {
                continue;
            }
            $key = $pool->id.'|'.$project.'|'.$drift->instance_name;
            if (! isset($liveNames[$drift->instance_name]) || $dbVolumes->has($key)) {
                $drift->update(['resolved_at' => now(), 'actual_state' => $dbVolumes->has($key) ? 'tracked_in_db' : 'not_found']);
                $stats['drifts_resolved']++;
            }
        }
    }

    /**
     * Compare DB attachments against live custom disk devices for every active VM on the host.
     *
     * @param  array{drifts_detected: int, drifts_resolved: int}  $stats
     */
    private function reconcileAttachments(Host $host, HypervisorDriverInterface $driver, array &$stats): void
    {
        $vms = VirtualMachine::query()
            ->where('host_id', $host->id)
            ->where('status', '!=', VmDeleted::$name)
            ->get();

        foreach ($vms as $vm) {
            $this->reconcileSingleVmAttachments($host, $driver, $vm, $stats);
        }
    }

    /**
     * @param  array{drifts_detected: int, drifts_resolved: int}  $stats
     */
    private function reconcileSingleVmAttachments(Host $host, HypervisorDriverInterface $driver, VirtualMachine $vm, array &$stats): void
    {
        try {
            $layout = $driver->getInstanceStorageLayout($vm);
        } catch (Throwable) {
            return;
        }

        $liveMap = [];
        foreach ($layout->attachedVolumes as $device) {
            $liveMap[$device->deviceName] = $device->source;
        }
        ksort($liveMap);

        $dbAttachments = StorageVolumeAttachment::query()
            ->with('volume:id,incus_name')
            ->where('virtual_machine_id', $vm->id)
            ->where('status', 'attached')
            ->get();

        $dbMap = [];
        $firstVolumeId = null;
        foreach ($dbAttachments as $attachment) {
            $dbMap[$attachment->device_name] = $attachment->volume->incus_name;
            $firstVolumeId ??= $attachment->storage_volume_id;
        }
        ksort($dbMap);

        if ($liveMap === $dbMap) {
            $stats['drifts_resolved'] += DriftReport::query()
                ->where('host_id', $host->id)
                ->where('virtual_machine_id', $vm->id)
                ->where('kind', 'volume_attachment_mismatch')
                ->whereNull('resolved_at')
                ->update(['resolved_at' => now(), 'actual_state' => 'matched']);

            return;
        }

        $created = $this->openDrift($host, 'volume_attachment_mismatch', $vm->name, $vm->incus_project, json_encode($dbMap, JSON_THROW_ON_ERROR), json_encode($liveMap, JSON_THROW_ON_ERROR), $firstVolumeId, $vm->id, [
            'expected_devices' => $dbMap,
            'actual_devices' => $liveMap,
        ]);
        if ($created) {
            $stats['drifts_detected']++;
        }
    }

    /**
     * @param  array<string, mixed>  $details
     */
    private function openDrift(
        Host $host,
        string $kind,
        string $instanceName,
        string $project,
        ?string $expectedState,
        ?string $actualState,
        ?int $volumeId,
        ?int $vmId,
        array $details,
    ): bool {
        $existing = DriftReport::query()
            ->where('host_id', $host->id)
            ->where('kind', $kind)
            ->where('incus_project', $project)
            ->where('instance_name', $instanceName)
            ->whereNull('resolved_at')
            ->first();

        if ($existing !== null) {
            $existing->update([
                'storage_volume_id' => $volumeId ?? $existing->storage_volume_id,
                'virtual_machine_id' => $vmId ?? $existing->virtual_machine_id,
                'expected_state' => $expectedState,
                'actual_state' => $actualState,
                'details' => $details,
            ]);

            return false;
        }

        DriftReport::query()->create([
            'host_id' => $host->id,
            'virtual_machine_id' => $vmId,
            'storage_volume_id' => $volumeId,
            'instance_name' => $instanceName,
            'incus_project' => $project,
            'kind' => $kind,
            'expected_state' => $expectedState,
            'actual_state' => $actualState,
            'details' => $details,
        ]);

        return true;
    }

    /**
     * @param  list<int>  $activeOrphanIds
     */
    private function resolveStaleOrphans(Host $host, array $activeOrphanIds): int
    {
        $query = DriftReport::query()
            ->where('host_id', $host->id)
            ->where('kind', 'orphan_volume')
            ->whereNull('resolved_at');

        if ($activeOrphanIds !== []) {
            $query->whereNotIn('storage_volume_id', $activeOrphanIds);
        }

        return $query->update(['resolved_at' => now(), 'actual_state' => 'cleared']);
    }

    private function resolveByVolumeAndKind(int $hostId, int $volumeId, string $kind): int
    {
        return DriftReport::query()
            ->where('host_id', $hostId)
            ->where('storage_volume_id', $volumeId)
            ->where('kind', $kind)
            ->whereNull('resolved_at')
            ->update(['resolved_at' => now(), 'actual_state' => 'present']);
    }

    private function resolveDriver(Host $host): ?HypervisorDriverInterface
    {
        try {
            return $this->hypervisorManager->driverForHost($host);
        } catch (Throwable) {
            return null;
        }
    }
}
