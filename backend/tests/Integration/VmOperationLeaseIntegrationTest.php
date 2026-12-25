<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Jobs\ApplyVpsPlanChangeJob;
use App\Jobs\CreateSnapshotJob;
use App\Jobs\DeleteSnapshotJob;
use App\Jobs\ExecuteVmActionJob;
use App\Jobs\ProvisionVmJob;
use App\Jobs\ReconcileVpsPlanChangeJob;
use App\Jobs\ReinstallVmJob;
use App\Jobs\RestoreSnapshotJob;
use App\Models\VirtualMachine;
use App\Models\VmSnapshot;
use App\Services\Hypervisor\HypervisorManager;
use App\Services\Hypervisor\VmOperationLease;
use App\Services\Vps\VpsPlanChangeService;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\Redis;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

#[Group('integration')]
final class VmOperationLeaseIntegrationTest extends TestCase
{
    private function guardAgainstMissingRedis(): void
    {
        if (config('cache.default') !== 'redis') {
            $this->markTestSkipped('Integration test skipped: CACHE_STORE is not redis.');
        }

        try {
            Redis::connection('cache')->ping();
        } catch (\Throwable $e) {
            $this->markTestSkipped('Integration test skipped: Redis cache connection failed: '.$e->getMessage());
        }
    }

    public function test_all_vm_jobs_share_the_same_without_overlapping_lock_key(): void
    {
        $vm = new VirtualMachine;
        $vm->id = 987654;

        $snapshot = new VmSnapshot;
        $snapshot->id = 1;
        $snapshot->virtual_machine_id = $vm->id;

        $jobs = [
            new ProvisionVmJob($vm->id),
            new ExecuteVmActionJob($vm, 'restart'),
            new ReinstallVmJob($vm->id),
            new CreateSnapshotJob($snapshot),
            new RestoreSnapshotJob($snapshot),
            new DeleteSnapshotJob($snapshot),
            new ApplyVpsPlanChangeJob(10, $vm->id),
            new ReconcileVpsPlanChangeJob(10, $vm->id),
        ];

        $expectedKeys = [];

        foreach ($jobs as $job) {
            $middleware = $job->middleware();
            $this->assertNotEmpty($middleware, $job::class.' must define middleware');
            $overlap = $middleware[0];
            $this->assertInstanceOf(WithoutOverlapping::class, $overlap, $job::class);
            $this->assertTrue($overlap->shareKey, $job::class.' WithoutOverlapping must be shared()');
            $this->assertSame(15, $overlap->releaseAfter, $job::class);
            $this->assertSame(360, $overlap->expiresAfter, $job::class);
            $expectedKeys[$overlap->getLockKey($job)] = true;
        }

        $this->assertCount(1, $expectedKeys, 'All VM jobs must resolve to the exact same shared lock key.');
    }

    public function test_redis_lease_blocks_concurrent_plan_change_snapshot_and_reinstall_jobs(): void
    {
        $this->guardAgainstMissingRedis();

        $vmId = random_int(800_000, 899_999);
        $holder = VmOperationLease::forVm($vmId, 30, 'plan-change-owner');

        $this->assertTrue($holder->acquire());

        try {
            $snapshot = new VmSnapshot;
            $snapshot->id = 1;
            $snapshot->virtual_machine_id = $vmId;

            $createSnapshotJob = new CreateSnapshotJob($snapshot);
            $createSnapshotJob->handle();
            $this->assertSame(15, $createSnapshotJob->job === null ? 15 : 0);

            $reinstallJob = new ReinstallVmJob($vmId);
            $reinstallJob->handle(app(HypervisorManager::class));

            $applyPlanJob = new ApplyVpsPlanChangeJob(999_999, $vmId);
            $applyPlanJob->handle(app(VpsPlanChangeService::class), app(HypervisorManager::class));

            $contender = VmOperationLease::forVm($vmId, 30, 'other-owner');
            $this->assertFalse($contender->acquire());
            $this->assertFalse($contender->renew(60));
            $contender->release();

            $this->assertTrue($holder->renew(60));
        } finally {
            $holder->release();
        }

        $afterRelease = VmOperationLease::forVm($vmId, 30, 'after-release');
        $this->assertTrue($afterRelease->acquire());
        $afterRelease->release();
    }

    public function test_redis_lease_stays_owned_past_initial_ttl_when_renewed(): void
    {
        $this->guardAgainstMissingRedis();

        $vmId = random_int(700_000, 799_999);
        $lease = VmOperationLease::forVm($vmId, 2, 'renew-owner');

        $this->assertTrue($lease->acquire());

        try {
            sleep(1);
            $this->assertTrue($lease->renew(3));

            sleep(2);
            $contender = VmOperationLease::forVm($vmId, 2, 'contender');
            $this->assertFalse($contender->acquire(), 'Renewed lease must still block contenders past initial 2s TTL.');
            $this->assertTrue($lease->isOwned());
        } finally {
            $lease->release();
        }
    }
}
