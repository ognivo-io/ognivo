<?php

declare(strict_types=1);

namespace App\Actions\Ipam;

use App\Enums\IpAllocationStatus;
use Illuminate\Support\Facades\DB;

/**
 * Prune IP allocations whose cooling quarantine period has expired.
 */
final readonly class PruneCoolingAllocationsAction
{
    public function handle(?int $poolId = null): int
    {
        $poolsQuery = DB::table('ip_pools')->select(['id', 'cooldown_seconds']);

        if ($poolId !== null) {
            $poolsQuery->where('id', $poolId);
        }

        $pools = $poolsQuery->get();
        $now = now();
        $deletedTotal = 0;

        foreach ($pools as $pool) {
            $cooldownSeconds = is_numeric($pool->cooldown_seconds) ? max(0, (int) $pool->cooldown_seconds) : 0;
            $cutoff = $now->copy()->subSeconds($cooldownSeconds);

            $deleted = DB::table('ip_allocations')
                ->where('pool_id', is_numeric($pool->id) ? (int) $pool->id : 0)
                ->where('status', IpAllocationStatus::Cooling->value)
                ->whereNotNull('released_at')
                ->where('released_at', '<=', $cutoff)
                ->delete();

            $deletedTotal += $deleted;
        }

        return $deletedTotal;
    }
}
