<?php

declare(strict_types=1);

namespace App\Services\Hypervisor;

use Closure;
use Illuminate\Cache\Lock as CacheLock;
use Illuminate\Contracts\Cache\Lock as LockContract;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Owner-safe, renewable distributed operation lease backed by Cache::lock().
 *
 * Key format:
 *  - Instances: vm-op:{vmId}
 *  - Volumes:   volume-op:{volumeId}
 *
 * Only the holder presenting the matching owner token may renew or release a
 * lease. Unexpected cache/Redis exceptions propagate so callers never mistake
 * an infrastructure failure for clean contention.
 */
final class VmOperationLease
{
    private const int DEFAULT_TTL_SECONDS = 300;

    private ?LockContract $lock = null;

    private bool $owned = false;

    private function __construct(
        private readonly string $key,
        private readonly int $ttlSeconds,
        private readonly string $owner,
    ) {}

    public static function forVm(int $vmId, ?int $ttlSeconds = null, ?string $owner = null): self
    {
        return self::forKey("vm-op:{$vmId}", $ttlSeconds, $owner);
    }

    public static function forVolume(int $volumeId, ?int $ttlSeconds = null, ?string $owner = null): self
    {
        return self::forKey("volume-op:{$volumeId}", $ttlSeconds, $owner);
    }

    public static function forKey(string $key, ?int $ttlSeconds = null, ?string $owner = null): self
    {
        $resolvedTtl = max(1, $ttlSeconds ?? self::defaultTtlSeconds());
        $resolvedOwner = $owner !== null && $owner !== '' ? $owner : (string) Str::uuid();

        return new self($key, $resolvedTtl, $resolvedOwner);
    }

    public static function defaultTtlSeconds(): int
    {
        $configured = config('provisioning.vm_operation_lease_ttl_seconds', self::DEFAULT_TTL_SECONDS);

        if (is_int($configured)) {
            return max(1, $configured);
        }

        if (is_numeric($configured)) {
            return max(1, (int) $configured);
        }

        return self::DEFAULT_TTL_SECONDS;
    }

    public function key(): string
    {
        return $this->key;
    }

    public function owner(): string
    {
        return $this->owner;
    }

    public function ttlSeconds(): int
    {
        return $this->ttlSeconds;
    }

    public function isOwned(): bool
    {
        return $this->owned;
    }

    /**
     * Attempt to acquire the lease without blocking.
     */
    public function acquire(): bool
    {
        $lock = $this->resolveLock();
        $acquired = $lock->get() === true;

        if ($acquired) {
            $this->owned = true;
        }

        return $acquired;
    }

    /**
     * Extend the lease TTL atomically only if this instance still owns it.
     */
    public function renew(?int $ttlSeconds = null): bool
    {
        if (! $this->owned) {
            return false;
        }

        $lock = $this->resolveLock();

        if (! $lock instanceof CacheLock) {
            throw new RuntimeException(sprintf(
                'Lock driver for "%s" does not support atomic lease renewal.',
                $this->key,
            ));
        }

        $seconds = max(1, $ttlSeconds ?? $this->ttlSeconds);
        $renewed = (bool) $lock->refresh($seconds);

        if (! $renewed) {
            $this->owned = false;
        }

        return $renewed;
    }

    /**
     * Release the lease only if this instance still owns it.
     */
    public function release(): void
    {
        if (! $this->owned) {
            return;
        }

        $lock = $this->resolveLock();
        $this->owned = false;
        $lock->release();
    }

    /**
     * Execute a callback while holding the lease, releasing it in finally.
     *
     * @template TReturn
     *
     * @param  Closure(self): TReturn  $callback
     * @return TReturn
     */
    public function run(Closure $callback): mixed
    {
        if (! $this->acquire()) {
            throw new RuntimeException(sprintf('Could not acquire operation lease "%s".', $this->key));
        }

        try {
            return $callback($this);
        } finally {
            $this->release();
        }
    }

    private function resolveLock(): LockContract
    {
        if ($this->lock === null) {
            $this->lock = Cache::lock($this->key, $this->ttlSeconds, $this->owner);
        }

        return $this->lock;
    }
}
