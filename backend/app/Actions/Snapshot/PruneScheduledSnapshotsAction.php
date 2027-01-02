<?php

declare(strict_types=1);

namespace App\Actions\Snapshot;

use App\Models\VirtualMachine;
use App\Models\VmSnapshot;
use App\Services\VmSnapshotService;

/**
 * Prune excess ready scheduled snapshots and stale failed scheduled snapshots for a VM.
 */
final readonly class PruneScheduledSnapshotsAction
{
    public function __construct(
        private VmSnapshotService $snapshotService,
    ) {}

    public function handle(VirtualMachine $vm): int
    {
        $planVersion = $vm->vpsPlanVersion;

        if ($planVersion === null || $planVersion->auto_snapshot_retention === null || $planVersion->auto_snapshot_frequency === null) {
            return 0;
        }

        $retention = $planVersion->auto_snapshot_retention;

        $readySnapshots = VmSnapshot::query()
            ->where('virtual_machine_id', $vm->id)
            ->where('source', VmSnapshot::SOURCE_SCHEDULED)
            ->where('status', VmSnapshot::STATUS_READY)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->get();

        $pruned = 0;

        foreach ($readySnapshots->slice($retention) as $excessSnapshot) {
            $this->snapshotService->delete($excessSnapshot);
            $pruned++;
        }

        $newestReady = $readySnapshots->first();

        if ($newestReady === null || $newestReady->created_at === null) {
            return $pruned;
        }

        $staleFailedSnapshots = VmSnapshot::query()
            ->where('virtual_machine_id', $vm->id)
            ->where('source', VmSnapshot::SOURCE_SCHEDULED)
            ->where('status', VmSnapshot::STATUS_FAILED)
            ->where('created_at', '<', $newestReady->created_at)
            ->get();

        foreach ($staleFailedSnapshots as $failedSnapshot) {
            $this->snapshotService->delete($failedSnapshot);
            $pruned++;
        }

        return $pruned;
    }
}
