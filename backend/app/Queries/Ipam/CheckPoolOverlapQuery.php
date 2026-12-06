<?php

declare(strict_types=1);

namespace App\Queries\Ipam;

use App\Models\IpPool;
use App\Support\Network\Cidr;
use App\Support\Network\Exceptions\InvalidCidrException;
use Illuminate\Database\Eloquent\Builder;

/**
 * Read-only query checking whether a candidate CIDR overlaps existing IP pools.
 */
final readonly class CheckPoolOverlapQuery
{
    /**
     * @throws InvalidCidrException
     */
    public function findConflict(string $cidr, int $hostId, bool $isPublic, ?int $ignorePoolId = null): ?IpPool
    {
        $parsedCidr = Cidr::fromString($cidr);

        $existingPools = IpPool::query()
            ->where('ip_version', $parsedCidr->family())
            ->when($ignorePoolId !== null, static fn (Builder $q): Builder => $q->where('id', '!=', $ignorePoolId))
            ->where(static function (Builder $q) use ($hostId, $isPublic): void {
                $q->where('host_id', $hostId);
                if ($isPublic) {
                    $q->orWhere('is_public', true);
                }
            })
            ->get();

        foreach ($existingPools as $existingPool) {
            if ($isPublic && ! $existingPool->is_public && $existingPool->host_id !== $hostId) {
                continue;
            }

            if ($parsedCidr->overlaps(Cidr::fromString((string) $existingPool->cidr))) {
                return $existingPool;
            }
        }

        return null;
    }
}
