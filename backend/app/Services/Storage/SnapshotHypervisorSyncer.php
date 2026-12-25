<?php

declare(strict_types=1);

namespace App\Services\Storage;

use App\Contracts\BackupTargetInterface;
use App\Models\VirtualMachine;
use App\Models\VmSnapshot;
use App\States\Snapshot\Creating;
use App\States\Snapshot\Deleting;
use App\States\Snapshot\Failed;
use App\States\Snapshot\Ready;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Reconciles persisted VmSnapshot rows with live snapshots reported by a BackupTarget.
 */
final class SnapshotHypervisorSyncer
{
    /**
     * @return Collection<int, VmSnapshot>
     */
    public function sync(BackupTargetInterface $backupTarget, VirtualMachine $vm): Collection
    {
        /** @var array<string, array{name: string, created_at: string, size: int|null}> $liveByName */
        $liveByName = [];
        foreach ($backupTarget->list($vm) as $item) {
            $name = trim($item['name']);
            if ($name === '') {
                continue;
            }
            $liveByName[$name] = ['name' => $name, 'created_at' => $item['created_at'], 'size' => $item['size']];
        }

        DB::transaction(function () use ($vm, $liveByName): void {
            /** @var Collection<int, VmSnapshot> $dbSnapshots */
            $dbSnapshots = $vm->snapshots()->get();
            $seenNames = [];

            foreach ($dbSnapshots as $dbSnapshot) {
                $name = $dbSnapshot->name;
                if (! isset($liveByName[$name])) {
                    if (! $dbSnapshot->status->equals(Creating::class, Deleting::class, Failed::class)) {
                        $dbSnapshot->delete();
                    }

                    continue;
                }

                $seenNames[$name] = true;
                $this->syncExisting($dbSnapshot, $liveByName[$name]['size']);
            }

            foreach ($liveByName as $name => $live) {
                if (isset($seenNames[$name])) {
                    continue;
                }

                VmSnapshot::create([
                    'virtual_machine_id' => $vm->id,
                    'user_id' => $vm->user_id,
                    'name' => $name,
                    'source' => VmSnapshot::SOURCE_MANUAL,
                    'status' => Ready::class,
                    'size_bytes' => $live['size'],
                    'error' => null,
                ]);
            }
        });

        return $vm->snapshots()->orderBy('id')->get();
    }

    private function syncExisting(VmSnapshot $snapshot, ?int $size): void
    {
        if ($size !== null) {
            $snapshot->size_bytes = $size;
        }

        if ($snapshot->status->equals(Creating::class)) {
            $snapshot->error = null;
            $snapshot->status->transitionTo(Ready::class);

            return;
        }

        if ($snapshot->status->equals(Ready::class)) {
            $snapshot->error = null;
        }

        if ($snapshot->isDirty()) {
            $snapshot->save();
        }
    }
}
