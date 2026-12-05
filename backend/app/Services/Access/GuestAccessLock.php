<?php

declare(strict_types=1);

namespace App\Services\Access;

use App\Support\Cast;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;

/**
 * Distributed per-VM lock serializing guest access provisioning and post-create mutations.
 */
final class GuestAccessLock
{
    /**
     * Execute a callback under the distributed per-VM guest access lock.
     *
     * @template TReturn
     *
     * @param  callable(): TReturn  $fn
     * @return TReturn
     *
     * @throws LockTimeoutException
     */
    public function run(int $vmId, callable $fn, int $waitSeconds = 5): mixed
    {
        $ttl = max(1, Cast::int(config('provisioning.access_lock_ttl_seconds', 660)));

        /** @var TReturn $result */
        $result = Cache::lock("access:{$vmId}", $ttl)->block(max(0, $waitSeconds), $fn);

        return $result;
    }
}
