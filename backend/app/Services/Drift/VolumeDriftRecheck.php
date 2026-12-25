<?php

declare(strict_types=1);

namespace App\Services\Drift;

use App\Models\DriftReport;
use App\Models\StorageVolume;
use App\Models\StorageVolumeAttachment;
use App\Services\Hypervisor\Contracts\HypervisorDriverInterface;
use App\Support\Cast;
use Closure;
use Throwable;

/**
 * Stateless collaborator evaluating open custom volume drift reports against the live hypervisor.
 */
final class VolumeDriftRecheck
{
    public static function supports(string $kind): bool
    {
        return in_array($kind, ['orphan_volume', 'volume_missing_on_host', 'volume_missing_in_db', 'volume_attachment_mismatch'], true);
    }

    public static function isVolumeHoldActive(DriftReport $drift): bool
    {
        return in_array($drift->kind, ['orphan_volume', 'volume_missing_on_host'], true)
            && $drift->storageVolume?->resources_held === true;
    }

    /**
     * @param  Closure(string): void  $markResolved
     * @return array{outcome: string, message: string}
     */
    public function handle(
        DriftReport $drift,
        ?HypervisorDriverInterface $driver,
        Closure $markResolved,
    ): array {
        if ($driver === null) {
            return ['outcome' => 'hypervisor_error', 'message' => 'Hypervisor driver could not be initialized.'];
        }

        return match ($drift->kind) {
            'orphan_volume' => $this->recheckOrphanVolume($drift, $driver, $markResolved),
            'volume_missing_on_host' => $this->recheckMissingOnHost($drift, $driver, $markResolved),
            'volume_missing_in_db' => $this->recheckMissingInDb($drift, $driver, $markResolved),
            'volume_attachment_mismatch' => $this->recheckAttachmentMismatch($drift, $driver, $markResolved),
            default => ['outcome' => 'unchanged', 'message' => 'Drift kind does not support automated re-check resolution.'],
        };
    }

    /**
     * @param  Closure(string): void  $markResolved
     * @return array{outcome: string, message: string}
     */
    private function recheckOrphanVolume(DriftReport $drift, HypervisorDriverInterface $driver, Closure $markResolved): array
    {
        $volume = $drift->storageVolume;
        if ($volume === null) {
            $markResolved('volume_removed');

            return ['outcome' => 'resolved', 'message' => 'Volume record has already been removed. Drift resolved.'];
        }

        $exists = $this->volumeExistsOnHost($drift, $driver, $volume->host_storage_pool_id);
        if ($exists === null) {
            return ['outcome' => 'hypervisor_error', 'message' => 'Failed to list custom volumes on hypervisor.'];
        }

        if (! $exists) {
            $drift->update(['actual_state' => 'not_found']);

            return ['outcome' => 'still_missing', 'message' => 'Volume is absent on the hypervisor. Use Confirm Deletion to release held resources.'];
        }

        $drift->update(['actual_state' => 'present']);

        return ['outcome' => 'still_present', 'message' => 'Volume is still present on the hypervisor. Resources remain held.'];
    }

    /**
     * @param  Closure(string): void  $markResolved
     * @return array{outcome: string, message: string}
     */
    private function recheckMissingOnHost(DriftReport $drift, HypervisorDriverInterface $driver, Closure $markResolved): array
    {
        $volume = $drift->storageVolume;
        if ($volume === null) {
            $markResolved('volume_removed');

            return ['outcome' => 'resolved', 'message' => 'Volume record has already been removed. Drift resolved.'];
        }

        $exists = $this->volumeExistsOnHost($drift, $driver, $volume->host_storage_pool_id);
        if ($exists === null) {
            return ['outcome' => 'hypervisor_error', 'message' => 'Failed to list custom volumes on hypervisor.'];
        }

        if ($exists) {
            $markResolved('present');

            return ['outcome' => 'resolved', 'message' => 'Volume is now present on the hypervisor. Drift resolved.'];
        }

        $drift->update(['actual_state' => 'not_found']);

        return ['outcome' => 'still_missing', 'message' => 'Volume is still missing on the hypervisor.'];
    }

    /**
     * @param  Closure(string): void  $markResolved
     * @return array{outcome: string, message: string}
     */
    private function recheckMissingInDb(DriftReport $drift, HypervisorDriverInterface $driver, Closure $markResolved): array
    {
        $poolId = is_array($drift->details) ? Cast::int($drift->details['pool_id'] ?? 0) : 0;
        $existsInDb = StorageVolume::query()
            ->where('host_id', $drift->host_id)
            ->where('incus_project', $drift->incus_project)
            ->where('incus_name', $drift->instance_name)
            ->exists();

        if ($existsInDb) {
            $markResolved('tracked_in_db');

            return ['outcome' => 'resolved', 'message' => 'Volume is now tracked in the database. Drift resolved.'];
        }

        $exists = $poolId > 0 ? $this->volumeExistsOnHost($drift, $driver, $poolId) : null;
        if ($exists === false) {
            $markResolved('not_found');

            return ['outcome' => 'resolved', 'message' => 'Unmanaged volume is no longer present on the hypervisor. Drift resolved.'];
        }

        return $exists === null
            ? ['outcome' => 'hypervisor_error', 'message' => 'Failed to list custom volumes on hypervisor.']
            : ['outcome' => 'still_present', 'message' => 'Unmanaged volume is still present on the hypervisor.'];
    }

    /**
     * @param  Closure(string): void  $markResolved
     * @return array{outcome: string, message: string}
     */
    private function recheckAttachmentMismatch(DriftReport $drift, HypervisorDriverInterface $driver, Closure $markResolved): array
    {
        $vm = $drift->virtualMachine;
        if ($vm === null) {
            $markResolved('vm_removed');

            return ['outcome' => 'resolved', 'message' => 'Virtual machine no longer exists. Drift resolved.'];
        }

        try {
            $layout = $driver->getInstanceStorageLayout($vm);
        } catch (Throwable) {
            return ['outcome' => 'hypervisor_error', 'message' => 'Failed to inspect live VM storage layout.'];
        }

        $liveMap = [];
        foreach ($layout->attachedVolumes as $device) {
            $liveMap[$device->deviceName] = $device->source;
        }
        ksort($liveMap);

        $dbMap = [];
        foreach (StorageVolumeAttachment::query()->with('volume:id,incus_name')->where('virtual_machine_id', $vm->id)->where('status', 'attached')->get() as $attachment) {
            $dbMap[$attachment->device_name] = $attachment->volume->incus_name;
        }
        ksort($dbMap);

        if ($liveMap === $dbMap) {
            $markResolved('matched');

            return ['outcome' => 'resolved', 'message' => 'Live VM volume attachments now match database state. Drift resolved.'];
        }

        $drift->update(['actual_state' => json_encode($liveMap, JSON_THROW_ON_ERROR)]);

        return ['outcome' => 'still_mismatched', 'message' => 'Live VM volume attachments still differ from database state.'];
    }

    private function volumeExistsOnHost(DriftReport $drift, HypervisorDriverInterface $driver, int $poolId): ?bool
    {
        $pool = $drift->host->storagePools()->where('id', $poolId)->first();
        if ($pool === null) {
            return null;
        }

        try {
            $volumes = $driver->listCustomVolumes($drift->host, $pool->name, $drift->incus_project);
        } catch (Throwable) {
            return null;
        }

        foreach ($volumes as $volume) {
            if ($volume['name'] === $drift->instance_name) {
                return true;
            }
        }

        return false;
    }
}
