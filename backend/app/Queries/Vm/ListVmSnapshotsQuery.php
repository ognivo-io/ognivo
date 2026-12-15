<?php

declare(strict_types=1);

namespace App\Queries\Vm;

use App\Models\VirtualMachine;
use App\Models\VmSnapshot;
use Illuminate\Database\Eloquent\Collection;

/**
 * Read-only query listing snapshots for a virtual machine ordered newest first.
 */
final readonly class ListVmSnapshotsQuery
{
    /**
     * @return Collection<int, VmSnapshot>
     */
    public function handle(VirtualMachine $virtualMachine): Collection
    {
        return $virtualMachine->snapshots()
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->get();
    }
}
