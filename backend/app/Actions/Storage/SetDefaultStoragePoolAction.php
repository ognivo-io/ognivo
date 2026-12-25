<?php

declare(strict_types=1);

namespace App\Actions\Storage;

use App\Audit\AuditAction;
use App\Audit\AuditEntry;
use App\Audit\AuditLogger;
use App\Audit\AuditOutcome;
use App\Models\Host;
use App\Models\HostStoragePool;
use App\Support\Cast;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * Atomically promotes an eligible storage pool to be the host's unique default root pool.
 */
final readonly class SetDefaultStoragePoolAction
{
    public function __construct(
        private AuditLogger $auditLogger,
    ) {}

    public function handle(Host $host, HostStoragePool $pool): HostStoragePool
    {
        return DB::transaction(fn (): HostStoragePool => $this->swapWithinTransaction($host, $pool));
    }

    private function swapWithinTransaction(Host $host, HostStoragePool $pool): HostStoragePool
    {
        $pools = HostStoragePool::query()
            ->where('host_id', $host->id)
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        /** @var HostStoragePool|null $target */
        $target = $pools->firstWhere('id', $pool->id);
        if (! $target instanceof HostStoragePool) {
            throw new ConflictHttpException(Cast::string(__('messages.storage.pool_not_found')));
        }

        if (! $target->is_active || ! $target->status->isHealthy() || ! $target->allowsInstances()) {
            throw new ConflictHttpException(Cast::string(__('messages.storage.default_pool_must_be_instance_eligible')));
        }

        $previousDefault = $pools->firstWhere('is_default', true);
        if ($previousDefault instanceof HostStoragePool && $previousDefault->id === $target->id) {
            return $target;
        }

        HostStoragePool::withoutAuditing(function () use ($previousDefault, $target): void {
            if ($previousDefault instanceof HostStoragePool) {
                $previousDefault->update([
                    'is_default' => false,
                    'default_marker' => null,
                ]);
            }

            $target->update([
                'is_default' => true,
                'default_marker' => 1,
                'needs_review' => false,
            ]);
        });

        $this->auditLogger->record(new AuditEntry(
            action: AuditAction::HostStoragePoolDefaultChanged,
            outcome: AuditOutcome::Success,
            subject: $target,
            tenantUserId: null,
            visibility: 'admin',
            context: [
                'host_id' => $host->id,
                'previous_default_pool' => $previousDefault?->name,
                'new_default_pool' => $target->name,
            ],
        ));

        return $target->refresh();
    }
}
