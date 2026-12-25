<?php

declare(strict_types=1);

use App\Jobs\Middleware\WithVmOperationLease;
use App\Services\Hypervisor\VmOperationLease;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

uses(TestCase::class);

it('uses 300 seconds as the default vm operation lease TTL', function (): void {
    expect(config('provisioning.vm_operation_lease_ttl_seconds'))->toBe(300)
        ->and(VmOperationLease::defaultTtlSeconds())->toBe(300);
});

it('builds distinct vm-op and volume-op keys', function (): void {
    $vmLease = VmOperationLease::forVm(42);
    $volumeLease = VmOperationLease::forVolume(7);

    expect($vmLease->key())->toBe('vm-op:42')
        ->and($volumeLease->key())->toBe('volume-op:7')
        ->and($vmLease->owner())->not->toBe($volumeLease->owner());
});

it('prevents a second owner from acquiring, renewing, or releasing an active lease', function (): void {
    $first = VmOperationLease::forVm(101, 60, 'owner-a');
    $second = VmOperationLease::forVm(101, 60, 'owner-b');

    expect($first->acquire())->toBeTrue()
        ->and($first->isOwned())->toBeTrue()
        ->and($second->acquire())->toBeFalse()
        ->and($second->isOwned())->toBeFalse()
        ->and($second->renew(120))->toBeFalse();

    $second->release();

    // First owner still holds the lease after second's release attempt.
    expect($first->renew(120))->toBeTrue();

    $first->release();
    expect($first->isOwned())->toBeFalse()
        ->and($second->acquire())->toBeTrue();

    $second->release();
});

it('renews lease lifetime beyond initial TTL without losing ownership', function (): void {
    Carbon::setTestNow(Carbon::parse('2026-12-25 10:00:00'));

    try {
        $lease = VmOperationLease::forVm(202, 30, 'owner-renew');
        expect($lease->acquire())->toBeTrue();

        Carbon::setTestNow(Carbon::parse('2026-12-25 10:00:25'));
        expect($lease->renew(30))->toBeTrue();

        Carbon::setTestNow(Carbon::parse('2026-12-25 10:00:45'));
        $contender = VmOperationLease::forVm(202, 30, 'owner-contender');
        expect($contender->acquire())->toBeFalse()
            ->and($lease->isOwned())->toBeTrue();

        $lease->release();
    } finally {
        Carbon::setTestNow();
    }
});

it('returns false on renew and marks lease unowned after expiration', function (): void {
    Carbon::setTestNow(Carbon::parse('2026-12-25 11:00:00'));

    try {
        $lease = VmOperationLease::forVm(303, 10, 'owner-expire');
        expect($lease->acquire())->toBeTrue();

        Carbon::setTestNow(Carbon::parse('2026-12-25 11:00:15'));
        expect($lease->renew(10))->toBeFalse()
            ->and($lease->isOwned())->toBeFalse();
    } finally {
        Carbon::setTestNow();
    }
});

it('releases the lease inside run() when callback throws', function (): void {
    $lease = VmOperationLease::forVm(404, 60);

    expect(fn (): mixed => $lease->run(function (): never {
        throw new RuntimeException('boom');
    }))->toThrow(RuntimeException::class, 'boom');

    expect($lease->isOwned())->toBeFalse()
        ->and(VmOperationLease::forVm(404, 60)->acquire())->toBeTrue();

    Cache::lock('vm-op:404')->forceRelease();
});

it('releases contention jobs and cleans up lease on exception in WithVmOperationLease', function (): void {
    $holder = VmOperationLease::forVm(505, 60, 'holder');
    expect($holder->acquire())->toBeTrue();

    $job = new class
    {
        public ?int $releasedDelay = null;

        public function release(int $delay = 0): void
        {
            $this->releasedDelay = $delay;
        }
    };

    $called = false;
    $middleware = WithVmOperationLease::forVm(505, 60, 20);
    $middleware->handle($job, function () use (&$called): void {
        $called = true;
    });

    expect($called)->toBeFalse()
        ->and($job->releasedDelay)->toBe(20);

    $holder->release();

    expect(fn (): mixed => $middleware->handle($job, function (): never {
        throw new RuntimeException('job failure');
    }))->toThrow(RuntimeException::class, 'job failure');

    $reacquired = VmOperationLease::forVm(505, 60, 'after-failure');
    expect($reacquired->acquire())->toBeTrue();
    $reacquired->release();
});
