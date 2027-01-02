<?php

declare(strict_types=1);

namespace App\Actions\Snapshot;

use App\Models\VirtualMachine;
use App\Models\VmSnapshot;
use App\Services\VmSnapshotService;
use App\States\Vm\Running;
use App\States\Vm\Stopped;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Dispatch due automatic snapshots for eligible plan-backed virtual machines.
 */
final readonly class RunScheduledSnapshotsAction
{
    public function __construct(
        private VmSnapshotService $snapshotService,
    ) {}

    public function handle(?Carbon $now = null): int
    {
        $effectiveNow = $now ?? Carbon::now();

        $vms = VirtualMachine::query()
            ->with(['vpsPlanVersion', 'host'])
            ->whereIn('status', [Running::$name, Stopped::$name])
            ->whereDoesntHave('locks')
            ->whereNotNull('vps_plan_version_id')
            ->whereHas('vpsPlanVersion', static function (Builder $query): void {
                $query->whereNotNull('auto_snapshot_frequency')
                    ->whereNotNull('auto_snapshot_retention');
            })
            ->whereDoesntHave('snapshots', static function (Builder $query): void {
                $query->whereIn('status', [
                    VmSnapshot::STATUS_CREATING,
                    VmSnapshot::STATUS_RESTORING,
                    VmSnapshot::STATUS_DELETING,
                ]);
            })
            ->get();

        $dispatched = 0;

        foreach ($vms as $vm) {
            if ($this->processVm($vm, $effectiveNow)) {
                $dispatched++;
            }
        }

        return $dispatched;
    }

    private function processVm(VirtualMachine $vm, Carbon $now): bool
    {
        $planVersion = $vm->vpsPlanVersion;

        if ($planVersion === null || $planVersion->auto_snapshot_frequency === null || $planVersion->auto_snapshot_retention === null) {
            return false;
        }

        if (! $planVersion->auto_snapshot_frequency->isDue($vm->last_auto_snapshot_at, $now)) {
            return false;
        }

        $name = sprintf(
            'auto-%s-%s',
            $planVersion->auto_snapshot_frequency->value,
            $now->format('Ymd-Hi'),
        );

        try {
            $this->snapshotService->create($vm, $name, VmSnapshot::SOURCE_SCHEDULED);
            $vm->last_auto_snapshot_at = $now;
            $vm->save();

            return true;
        } catch (Throwable $e) {
            Log::warning(sprintf('Failed to dispatch scheduled snapshot for VM #%d (%s): %s', $vm->id, $vm->name, $e->getMessage()), [
                'virtual_machine_id' => $vm->id,
                'exception' => $e::class,
            ]);

            return false;
        }
    }
}
