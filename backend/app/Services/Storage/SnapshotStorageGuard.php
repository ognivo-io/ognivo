<?php

declare(strict_types=1);

namespace App\Services\Storage;

use App\Enums\Storage\StorageDriver;
use App\Exceptions\InvalidSnapshotStateException;
use App\Exceptions\InvalidVmStateException;
use App\Models\Host;
use App\Models\HostStoragePool;
use App\Models\StorageVolumeAttachment;
use App\Models\VirtualMachine;
use App\Models\VmSnapshot;
use App\Services\Hypervisor\HypervisorManager;
use App\States\Snapshot\Failed;
use App\Support\Cast;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * Enforces storage-pool-level safeguards for VM snapshot creation and restoration.
 */
final class SnapshotStorageGuard
{
    public function __construct(
        private readonly PoolCapacityGuard $capacityGuard,
        private readonly HypervisorManager $hypervisorManager,
    ) {}

    /**
     * Enforce pool snapshot toggle, physical fill cutoff, and dir free-space safeguards on create.
     *
     * @throws InvalidVmStateException
     */
    public function assertCanCreate(VirtualMachine $vm): void
    {
        $pool = $this->resolveStoragePool($vm);
        if ($pool === null) {
            return;
        }

        if (! $pool->allow_snapshots) {
            throw new InvalidVmStateException(
                'snapshots_disabled',
                'create snapshot',
                Cast::string(__('messages.storage.snapshot_disabled_on_pool')),
            );
        }

        if ($this->capacityGuard->isCutoffTripped($pool)) {
            throw new InvalidVmStateException(
                'pool_cutoff',
                'create snapshot',
                Cast::string(__('messages.storage.snapshot_pool_cutoff_reached')),
            );
        }

        if ($pool->driver === StorageDriver::Dir) {
            $this->assertDirFreeSpace($vm, $pool);
        }
    }

    /**
     * Enforce ZFS volume.zfs.remove_snapshots rule when restoring a non-latest snapshot.
     *
     * @throws InvalidSnapshotStateException
     */
    public function assertCanRestore(VirtualMachine $vm, VmSnapshot $snapshot): void
    {
        $pool = $this->resolveStoragePool($vm);
        if ($pool === null || $pool->driver !== StorageDriver::Zfs) {
            return;
        }

        if ($this->zfsRemoveSnapshotsEnabled($pool)) {
            return;
        }

        $newerNames = $this->findNewerSnapshotNames($vm, $snapshot);
        if ($newerNames === []) {
            return;
        }

        throw new InvalidSnapshotStateException(
            $snapshot->status->getValue(),
            'restore',
            Cast::string(__('messages.storage.snapshot_zfs_newer_snapshots_exist', [
                'names' => implode(', ', $newerNames),
            ])),
        );
    }

    /**
     * Determine whether restoring on this VM's pool can delete newer ZFS snapshots and requires post-restore sync.
     */
    public function shouldSyncAfterRestore(VirtualMachine $vm): bool
    {
        $pool = $this->resolveStoragePool($vm);

        return $pool !== null
            && $pool->driver === StorageDriver::Zfs
            && $this->zfsRemoveSnapshotsEnabled($pool);
    }

    /**
     * Check whether volume.zfs.remove_snapshots is explicitly enabled on the pool.
     */
    public function zfsRemoveSnapshotsEnabled(HostStoragePool $pool): bool
    {
        $driverConfig = is_array($pool->driver_config) ? $pool->driver_config : [];

        return ($driverConfig['volume.zfs.remove_snapshots'] ?? null) === 'true';
    }

    /**
     * Annotate a collection of snapshots with ZFS discard and attached-volume metadata without N+1 queries.
     *
     * Sets transient `will_discard_newer_snapshots` (bool), `newer_snapshots_to_discard` (list<string>),
     * and `has_attached_volumes` (bool) attributes on each VmSnapshot without leaking pool names or drivers.
     *
     * @param  iterable<int, VmSnapshot>  $snapshots
     */
    public function annotateDiscardMetadata(iterable $snapshots): void
    {
        /** @var list<VmSnapshot> $items */
        $items = [];
        /** @var list<int> $vmIds */
        $vmIds = [];

        foreach ($snapshots as $snapshot) {
            $items[] = $snapshot;
            $vmIds[] = $snapshot->virtual_machine_id;
        }

        if ($items === []) {
            return;
        }

        $uniqueVmIds = array_values(array_unique($vmIds));
        $vmIdsWithVolumes = $this->findVmIdsWithAttachedVolumes($uniqueVmIds);
        $zfsVmIds = $this->findZfsRemoveSnapshotsVmIds($uniqueVmIds);

        if ($zfsVmIds === []) {
            foreach ($items as $item) {
                $item->setAttribute('will_discard_newer_snapshots', false);
                $item->setAttribute('newer_snapshots_to_discard', []);
                $item->setAttribute('has_attached_volumes', isset($vmIdsWithVolumes[$item->virtual_machine_id]));
            }

            return;
        }

        $snapshotsByVm = $this->loadOrderedSnapshotsByVm($zfsVmIds);

        foreach ($items as $item) {
            $item->setAttribute('has_attached_volumes', isset($vmIdsWithVolumes[$item->virtual_machine_id]));

            if ($item->status->equals(Failed::class)) {
                $item->setAttribute('will_discard_newer_snapshots', false);
                $item->setAttribute('newer_snapshots_to_discard', []);

                continue;
            }

            $vmSnapshots = $snapshotsByVm[$item->virtual_machine_id] ?? null;
            if ($vmSnapshots === null) {
                $item->setAttribute('will_discard_newer_snapshots', false);
                $item->setAttribute('newer_snapshots_to_discard', []);

                continue;
            }

            $newerNames = $this->extractNewerNames($vmSnapshots, $item);
            $item->setAttribute('will_discard_newer_snapshots', $newerNames !== []);
            $item->setAttribute('newer_snapshots_to_discard', $newerNames);
        }
    }

    /**
     * Verify a dir storage pool has at least vm.disk_gb of fresh free physical space before copying.
     *
     * @throws InvalidVmStateException
     */
    private function assertDirFreeSpace(VirtualMachine $vm, HostStoragePool $pool): void
    {
        $host = $this->resolveHost($vm);
        $freeGb = max(0, $pool->total_gb - $pool->used_gb);

        if ($host !== null) {
            try {
                $resources = $this->hypervisorManager->driverForHost($host)->getPoolResources($host, $pool->name);
                $freeGb = max(0, $resources->totalGb - $resources->usedGb);
            } catch (Throwable) {
                // Fall back to last synced pool counters when the live probe fails transiently.
            }
        }

        $requiredGb = max(0, $vm->disk_gb);
        if ($freeGb >= $requiredGb) {
            return;
        }

        throw new InvalidVmStateException(
            'insufficient_space',
            'create snapshot',
            Cast::string(__('messages.storage.snapshot_dir_insufficient_space', [
                'required' => $requiredGb,
                'available' => $freeGb,
            ])),
        );
    }

    /**
     * @return list<string>
     */
    private function findNewerSnapshotNames(VirtualMachine $vm, VmSnapshot $snapshot): array
    {
        /** @var list<string> $names */
        $names = VmSnapshot::query()
            ->where('virtual_machine_id', $vm->id)
            ->where('id', '!=', $snapshot->id)
            ->where('status', '!=', Failed::$name)
            ->where(static function (Builder $query) use ($snapshot): void {
                if ($snapshot->created_at === null) {
                    $query->where('id', '>', $snapshot->id);

                    return;
                }

                $query->where('created_at', '>', $snapshot->created_at)
                    ->orWhere(static function (Builder $tie) use ($snapshot): void {
                        $tie->where('created_at', $snapshot->created_at)
                            ->where('id', '>', $snapshot->id);
                    });
            })
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->pluck('name')
            ->all();

        return $names;
    }

    /**
     * @param  list<int>  $vmIds
     * @return array<int, true>
     */
    private function findVmIdsWithAttachedVolumes(array $vmIds): array
    {
        /** @var list<int> $attachedVmIds */
        $attachedVmIds = StorageVolumeAttachment::query()
            ->whereIn('virtual_machine_id', $vmIds)
            ->distinct()
            ->pluck('virtual_machine_id')
            ->all();

        $map = [];
        foreach ($attachedVmIds as $vmId) {
            $map[$vmId] = true;
        }

        return $map;
    }

    /**
     * @param  list<int>  $vmIds
     * @return list<int>
     */
    private function findZfsRemoveSnapshotsVmIds(array $vmIds): array
    {
        $vms = VirtualMachine::query()
            ->select(['id', 'host_storage_pool_id'])
            ->whereIn('id', $vmIds)
            ->with('storagePool:id,driver,driver_config')
            ->get();

        $result = [];
        foreach ($vms as $vm) {
            $pool = $vm->storagePool;
            if ($pool !== null && $pool->driver === StorageDriver::Zfs && $this->zfsRemoveSnapshotsEnabled($pool)) {
                $result[] = $vm->id;
            }
        }

        return $result;
    }

    /**
     * @param  list<int>  $vmIds
     * @return array<int, list<array{id: int, name: string, created_at: int}>>
     */
    private function loadOrderedSnapshotsByVm(array $vmIds): array
    {
        $rows = VmSnapshot::query()
            ->select(['id', 'virtual_machine_id', 'name', 'created_at'])
            ->whereIn('virtual_machine_id', $vmIds)
            ->where('status', '!=', Failed::$name)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->get();

        /** @var array<int, list<array{id: int, name: string, created_at: int}>> $grouped */
        $grouped = [];
        foreach ($rows as $row) {
            $grouped[$row->virtual_machine_id][] = [
                'id' => $row->id,
                'name' => $row->name,
                'created_at' => $row->created_at instanceof Carbon ? $row->created_at->getTimestamp() : 0,
            ];
        }

        return $grouped;
    }

    /**
     * @param  list<array{id: int, name: string, created_at: int}>  $orderedNewestFirst
     * @return list<string>
     */
    private function extractNewerNames(array $orderedNewestFirst, VmSnapshot $target): array
    {
        if ($target->status->equals(Failed::class)) {
            return [];
        }

        $newer = [];
        $found = false;
        foreach ($orderedNewestFirst as $entry) {
            if ($entry['id'] === $target->id) {
                $found = true;
                break;
            }

            $newer[] = $entry['name'];
        }

        return $found ? $newer : [];
    }

    private function resolveStoragePool(VirtualMachine $vm): ?HostStoragePool
    {
        if ($vm->host_storage_pool_id === null) {
            return null;
        }

        if ($vm->relationLoaded('storagePool')) {
            return $vm->storagePool;
        }

        return HostStoragePool::query()->find($vm->host_storage_pool_id);
    }

    private function resolveHost(VirtualMachine $vm): ?Host
    {
        if ($vm->host_id === null) {
            return null;
        }

        if ($vm->relationLoaded('host')) {
            return $vm->host;
        }

        return Host::query()->find($vm->host_id);
    }
}
