<?php

declare(strict_types=1);

namespace App\Actions\Ipam;

use App\Audit\AuditAction;
use App\Audit\AuditEntry;
use App\Audit\AuditLogger;
use App\Audit\AuditOutcome;
use App\Enums\IpAllocationStatus;
use App\Exceptions\PoolHasActiveAllocationsException;
use App\Models\IpPool;
use Illuminate\Support\Facades\DB;

/**
 * Delete an IP pool after verifying no active allocations exist.
 *
 * Lock order:
 * 1. IpPool row (IpPool lockForUpdate) to serialize deletion against concurrent IP allocations.
 */
final readonly class DeletePoolAction
{
    public function __construct(
        private ?AuditLogger $auditLogger = null,
    ) {}

    /**
     * @throws PoolHasActiveAllocationsException|\Throwable
     */
    public function handle(IpPool $ipPool): void
    {
        DB::transaction(function () use ($ipPool): void {
            /** @var IpPool $lockedPool */
            $lockedPool = IpPool::where('id', $ipPool->id)->lockForUpdate()->firstOrFail();

            $activeCount = $lockedPool->allocations()->where('status', IpAllocationStatus::Allocated->value)->count();
            if ($activeCount > 0) {
                throw new PoolHasActiveAllocationsException;
            }

            ($this->auditLogger ?? app(AuditLogger::class))->record(new AuditEntry(
                action: AuditAction::IpPoolDeleted,
                outcome: AuditOutcome::Success,
                subject: $lockedPool,
                tenantUserId: null,
                visibility: 'admin',
                context: [
                    'name' => $lockedPool->name,
                    'cidr' => $lockedPool->cidr,
                    'host_id' => $lockedPool->host_id,
                ],
            ));

            $lockedPool->allocations()->delete();
            $lockedPool->delete();
        });
    }
}
