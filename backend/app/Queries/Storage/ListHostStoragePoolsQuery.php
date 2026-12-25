<?php

declare(strict_types=1);

namespace App\Queries\Storage;

use App\Models\Host;
use App\Models\HostStoragePool;
use Illuminate\Database\Eloquent\Collection;

/**
 * Read-only query listing all discovered storage pools for a compute node.
 */
final readonly class ListHostStoragePoolsQuery
{
    /**
     * @return Collection<int, HostStoragePool>
     */
    public function handle(Host $host): Collection
    {
        return HostStoragePool::query()
            ->where('host_id', $host->id)
            ->orderByDesc('is_default')
            ->orderByDesc('needs_review')
            ->orderBy('name')
            ->get();
    }
}
