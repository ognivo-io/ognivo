<?php

declare(strict_types=1);

namespace App\Jobs\Middleware;

use App\Services\Hypervisor\VmOperationLease;
use Closure;

/**
 * Queue job middleware that acquires a VmOperationLease for the duration of
 * job execution and releases the job back to the queue on contention.
 */
final readonly class WithVmOperationLease
{
    public const int DEFAULT_RELEASE_DELAY_SECONDS = 15;

    /**
     * @param  (Closure(object): string)|null  $keyResolver
     */
    public function __construct(
        private ?string $key = null,
        private ?int $vmId = null,
        private ?int $ttlSeconds = null,
        private int $releaseDelaySeconds = self::DEFAULT_RELEASE_DELAY_SECONDS,
        private ?Closure $keyResolver = null,
    ) {}

    public static function forVm(int $vmId, ?int $ttlSeconds = null, int $releaseDelaySeconds = self::DEFAULT_RELEASE_DELAY_SECONDS): self
    {
        return new self(
            vmId: $vmId,
            ttlSeconds: $ttlSeconds,
            releaseDelaySeconds: $releaseDelaySeconds,
        );
    }

    public static function forKey(string $key, ?int $ttlSeconds = null, int $releaseDelaySeconds = self::DEFAULT_RELEASE_DELAY_SECONDS): self
    {
        return new self(
            key: $key,
            ttlSeconds: $ttlSeconds,
            releaseDelaySeconds: $releaseDelaySeconds,
        );
    }

    /**
     * @param  Closure(object): string  $resolver
     */
    public static function resolve(Closure $resolver, ?int $ttlSeconds = null, int $releaseDelaySeconds = self::DEFAULT_RELEASE_DELAY_SECONDS): self
    {
        return new self(
            ttlSeconds: $ttlSeconds,
            releaseDelaySeconds: $releaseDelaySeconds,
            keyResolver: $resolver,
        );
    }

    /**
     * @param  Closure(object): mixed  $next
     */
    public function handle(object $job, Closure $next): mixed
    {
        $lease = $this->createLease($job);

        if (! $lease->acquire()) {
            if (method_exists($job, 'release')) {
                $job->release($this->releaseDelaySeconds);
            }

            return null;
        }

        try {
            return $next($job);
        } finally {
            $lease->release();
        }
    }

    private function createLease(object $job): VmOperationLease
    {
        if ($this->keyResolver !== null) {
            return VmOperationLease::forKey(($this->keyResolver)($job), $this->ttlSeconds);
        }

        if ($this->key !== null && $this->key !== '') {
            return VmOperationLease::forKey($this->key, $this->ttlSeconds);
        }

        if ($this->vmId !== null) {
            return VmOperationLease::forVm($this->vmId, $this->ttlSeconds);
        }

        throw new \InvalidArgumentException('WithVmOperationLease requires a vmId, key, or keyResolver.');
    }
}
