<?php

declare(strict_types=1);

namespace App\Actions\Storage;

use App\Audit\AuditAction;
use App\Audit\AuditEntry;
use App\Audit\AuditLogger;
use App\Audit\AuditOutcome;
use App\DTO\Storage\UpdateStoragePoolPolicyDTO;
use App\Enums\Storage\StoragePoolUsage;
use App\Models\Host;
use App\Models\HostStoragePool;
use App\Support\Cast;
use App\Support\Unchanged;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * Updates administrative policy fields on a discovered storage pool while enforcing role,
 * driver, and default-pool invariants.
 */
final readonly class UpdateStoragePoolPolicyAction
{
    public function __construct(
        private AuditLogger $auditLogger,
    ) {}

    public function handle(Host $host, HostStoragePool $pool, UpdateStoragePoolPolicyDTO $dto): HostStoragePool
    {
        return DB::transaction(fn (): HostStoragePool => $this->updateWithinTransaction($host, $pool, $dto));
    }

    private function updateWithinTransaction(
        Host $host,
        HostStoragePool $pool,
        UpdateStoragePoolPolicyDTO $dto,
    ): HostStoragePool {
        /** @var HostStoragePool $locked */
        $locked = HostStoragePool::query()
            ->where('id', $pool->id)
            ->where('host_id', $host->id)
            ->lockForUpdate()
            ->firstOrFail();

        $nextUsage = $dto->usage instanceof Unchanged ? $locked->usage : $dto->usage;
        $nextAllowedTypes = $dto->allowedInstanceTypes instanceof Unchanged
            ? $locked->allowed_instance_types
            : $dto->allowedInstanceTypes;
        $nextIsActive = $dto->isActive instanceof Unchanged ? $locked->is_active : $dto->isActive;
        $nextAllowSnapshots = $dto->allowSnapshots instanceof Unchanged ? $locked->allow_snapshots : $dto->allowSnapshots;
        $nextManualTotal = $dto->manualTotalGb instanceof Unchanged ? $locked->manual_total_gb : $dto->manualTotalGb;
        $nextReserve = $dto->diskReserveGb instanceof Unchanged ? $locked->disk_reserve_gb : $dto->diskReserveGb;
        $nextOvercommit = $dto->diskOvercommit instanceof Unchanged ? $locked->disk_overcommit : $dto->diskOvercommit;
        $nextCutoff = $dto->maxPhysicalUsagePercent instanceof Unchanged
            ? $locked->max_physical_usage_percent
            : $dto->maxPhysicalUsagePercent;
        $nextMaxVolumeSize = $dto->maxVolumeSizeGb instanceof Unchanged
            ? $locked->max_volume_size_gb
            : $dto->maxVolumeSizeGb;

        $this->assertInvariants($locked, $nextUsage, $nextIsActive, $nextManualTotal);

        $before = [
            'usage' => $locked->usage->value,
            'allowed_instance_types' => $locked->allowed_instance_types->value,
            'is_active' => $locked->is_active,
            'needs_review' => $locked->needs_review,
            'manual_total_gb' => $locked->manual_total_gb,
            'disk_reserve_gb' => $locked->disk_reserve_gb,
            'disk_overcommit' => $locked->disk_overcommit,
            'max_physical_usage_percent' => $locked->max_physical_usage_percent,
            'max_volume_size_gb' => $locked->max_volume_size_gb,
            'allow_snapshots' => $locked->allow_snapshots,
        ];

        HostStoragePool::withoutAuditing(function () use (
            $locked,
            $nextUsage,
            $nextAllowedTypes,
            $nextIsActive,
            $nextAllowSnapshots,
            $nextManualTotal,
            $nextReserve,
            $nextOvercommit,
            $nextCutoff,
            $nextMaxVolumeSize,
        ): void {
            $locked->update([
                'usage' => $nextUsage,
                'allowed_instance_types' => $nextAllowedTypes,
                'is_active' => $nextIsActive,
                'needs_review' => false,
                'allow_snapshots' => $nextAllowSnapshots,
                'manual_total_gb' => $nextManualTotal,
                'disk_reserve_gb' => $nextReserve,
                'disk_overcommit' => $nextOvercommit,
                'max_physical_usage_percent' => $nextCutoff,
                'max_volume_size_gb' => $nextMaxVolumeSize,
            ]);
        });

        $updated = $locked->refresh();

        $this->auditLogger->record(new AuditEntry(
            action: AuditAction::HostStoragePoolUpdated,
            outcome: AuditOutcome::Success,
            subject: $updated,
            tenantUserId: null,
            visibility: 'admin',
            context: [
                'host_id' => $host->id,
                'pool_name' => $updated->name,
                'before' => $before,
                'after' => [
                    'usage' => $updated->usage->value,
                    'allowed_instance_types' => $updated->allowed_instance_types->value,
                    'is_active' => $updated->is_active,
                    'needs_review' => $updated->needs_review,
                    'manual_total_gb' => $updated->manual_total_gb,
                    'disk_reserve_gb' => $updated->disk_reserve_gb,
                    'disk_overcommit' => $updated->disk_overcommit,
                    'max_physical_usage_percent' => $updated->max_physical_usage_percent,
                    'max_volume_size_gb' => $updated->max_volume_size_gb,
                    'allow_snapshots' => $updated->allow_snapshots,
                ],
            ],
        ));

        return $updated;
    }

    private function assertInvariants(
        HostStoragePool $pool,
        StoragePoolUsage $nextUsage,
        bool $nextIsActive,
        ?int $nextManualTotal,
    ): void {
        if (! $pool->driver->supportsRoot() && $nextUsage->allowsInstances()) {
            throw ValidationException::withMessages([
                'usage' => [Cast::string(__('messages.storage.pool_driver_no_root'))],
            ]);
        }

        if ($nextIsActive && $pool->driver->supportedVolumeTypes() === []) {
            $exception = ValidationException::withMessages([
                'is_active' => [Cast::string(__('messages.storage.pool_driver_unsupported'))],
            ]);
            $exception->response = response()->json([
                'message' => Cast::string(__('messages.storage.pool_driver_unsupported')),
                'code' => 'POOL_DRIVER_UNSUPPORTED',
                'errors' => $exception->errors(),
            ], 422);

            throw $exception;
        }

        if ($nextManualTotal !== null && $pool->total_gb > 0 && $nextManualTotal > $pool->total_gb) {
            throw ValidationException::withMessages([
                'manual_total_gb' => [Cast::string(__('messages.storage.manual_total_exceeds_physical', ['max' => $pool->total_gb]))],
            ]);
        }

        if (! $pool->is_default) {
            return;
        }

        if (! $nextIsActive || ! $nextUsage->allowsInstances() || ! $pool->status->isHealthy() || ! $pool->driver->supportsRoot()) {
            throw new ConflictHttpException(Cast::string(__('messages.storage.default_pool_must_be_instance_eligible')));
        }
    }
}
