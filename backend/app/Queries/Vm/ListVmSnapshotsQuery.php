<?php

declare(strict_types=1);

namespace App\Queries\Vm;

use App\Models\VirtualMachine;
use App\Models\VmSnapshot;
use App\Services\Storage\SnapshotStorageGuard;
use Illuminate\Database\Eloquent\Collection;

/**
 * Read-only query listing snapshots for a virtual machine ordered newest first.
 */
final readonly class ListVmSnapshotsQuery
{
    public function __construct(
        private SnapshotStorageGuard $storageGuard,
    ) {}

    /**
     * @return Collection<int, VmSnapshot>
     */
    public function handle(VirtualMachine $virtualMachine): Collection
    {
        /** @var Collection<int, VmSnapshot> $snapshots */
        $snapshots = $virtualMachine->snapshots()
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->get();

        $this->storageGuard->annotateDiscardMetadata($snapshots);

        return $snapshots;
    }
}
