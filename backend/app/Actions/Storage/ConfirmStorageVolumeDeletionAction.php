<?php

declare(strict_types=1);

namespace App\Actions\Storage;

use App\Audit\AuditAction;
use App\Audit\AuditEntry;
use App\Audit\AuditLogger;
use App\Audit\AuditOutcome;
use App\Events\Storage\VolumeDeleted;
use App\Events\StorageVolumeStatusUpdated;
use App\Models\DriftReport;
use App\Models\StorageVolume;
use App\Models\User;
use App\States\StorageVolume\Deleting;
use App\States\StorageVolume\Failed;
use App\Support\Cast;
use Illuminate\Support\Facades\DB;

/**
 * Confirms an unconfirmed storage volume deletion (or failed create/delete with held resources),
 * records an audit entry, resolves matching open volume drift reports, and removes the DB row
 * to release user quota and pool capacity.
 */
final readonly class ConfirmStorageVolumeDeletionAction
{
    public function __construct(
        private AuditLogger $auditLogger,
    ) {}

    public function handle(StorageVolume $volume, User $admin, string $reason): void
    {
        /** @var array{volume_id: int, label: string, pool_name: string} $volumeData */
        $volumeData = DB::transaction(function () use ($volume, $admin, $reason): array {
            /** @var StorageVolume $locked */
            $locked = StorageVolume::query()
                ->with('storagePool:id,name')
                ->where('id', $volume->id)
                ->lockForUpdate()
                ->firstOrFail();

            if (! $locked->resources_held || (! ($locked->status instanceof Failed) && ! ($locked->status instanceof Deleting))) {
                abort(409, Cast::string(__('messages.storage.volume_confirm_deletion_invalid_state')));
            }

            if ($locked->attachment()->exists()) {
                abort(409, Cast::string(__('messages.storage.volume_attached')));
            }

            $volumeId = $locked->id;
            $poolName = $locked->storagePool->name;
            $label = $locked->label;
            $incusName = $locked->incus_name;
            $incusProject = $locked->incus_project;
            $userId = $locked->user_id;
            $sizeGb = $locked->size_gb;
            $hostId = $locked->host_id;
            $poolId = $locked->host_storage_pool_id;

            $this->auditLogger->record(new AuditEntry(
                action: AuditAction::StorageVolumeDeletionConfirmed,
                outcome: AuditOutcome::Success,
                subject: $locked,
                tenantUserId: $userId,
                visibility: 'admin',
                context: [
                    'volume_id' => $volumeId,
                    'incus_name' => $incusName,
                    'incus_project' => $incusProject,
                    'size_gb' => $sizeGb,
                    'host_id' => $hostId,
                    'host_storage_pool_id' => $poolId,
                    'confirmed_by_admin_id' => $admin->id,
                    'reason' => $reason,
                ],
            ));

            DriftReport::query()
                ->whereNull('resolved_at')
                ->where('storage_volume_id', $volumeId)
                ->whereIn('kind', ['orphan_volume', 'volume_missing_on_host', 'volume_attachment_mismatch'])
                ->get()
                ->each(static function (DriftReport $drift) use ($admin, $reason): void {
                    /** @var array<string, mixed> $details */
                    $details = is_array($drift->details) ? $drift->details : [];
                    $drift->update([
                        'resolved_at' => now(),
                        'actual_state' => 'admin_confirmed_absent',
                        'details' => array_merge($details, [
                            'resolved_by_admin_id' => $admin->id,
                            'resolution_reason' => $reason,
                            'resolution_action' => 'confirm_volume_deletion',
                        ]),
                    ]);
                });

            StorageVolumeStatusUpdated::dispatch($locked, deleted: true);
            $locked->delete();

            return [
                'volume_id' => $volumeId,
                'label' => $label,
                'pool_name' => $poolName,
            ];
        });

        VolumeDeleted::dispatch(
            $volumeData['volume_id'],
            $volumeData['label'],
            $volumeData['pool_name'],
        );
    }
}
