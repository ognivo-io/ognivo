<?php

declare(strict_types=1);

namespace App\Queries\Catalog;

use App\Models\IpPool;
use Illuminate\Database\Eloquent\Collection;

/**
 * Read-only query returning IP pool subnet metadata for external catalog consumers.
 */
final readonly class ListExternalIpPoolsQuery
{
    /**
     * @return Collection<int, IpPool>
     */
    public function handle(): Collection
    {
        return IpPool::query()
            ->select(['id', 'name', 'ip_version', 'cidr', 'gateway', 'host_id'])
            ->orderBy('id')
            ->get();
    }
}
