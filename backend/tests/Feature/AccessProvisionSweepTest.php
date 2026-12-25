<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\Vm\AccessMethod;
use App\Enums\Vm\AccessStatus;
use App\Jobs\AccessProvisionJob;
use App\Models\AccessProvision;
use App\Models\Host;
use App\Models\User;
use App\Models\VirtualMachine;
use App\Services\Hypervisor\Drivers\FakeHypervisorDriver;
use App\Services\Hypervisor\HypervisorManager;
use App\Services\VmReconciliationService;
use App\States\Vm\Running;
use App\States\Vm\Stopped;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

final class AccessProvisionSweepTest extends TestCase
{
    use RefreshDatabase;

    private User $customer;

    private Host $host;

    protected function setUp(): void
    {
        parent::setUp();

        $this->customer = User::factory()->create([
            'status' => 'active',
            'project_name' => 'tenant-sweep-1',
        ]);

        $this->host = Host::create([
            'name' => 'sweep-node-1',
            'endpoint_url' => 'https://127.0.0.1:8443',
            'driver' => 'fake',
            'is_active' => true,
            'status' => 'ok',
        ]);
    }

    protected function tearDown(): void
    {
        HypervisorManager::resetFake();
        parent::tearDown();
    }

    public function test_sweep_dispatches_access_provision_job_for_stale_running_pending_vms(): void
    {
        config()->set('provisioning.access_provision_sweep_seconds', 120);

        $vmWithProvision = $this->createVm([
            'name' => 'stale-with-provision',
            'status' => Running::class,
            'access_status' => AccessStatus::Pending,
            'credential_revision' => 3,
        ]);

        $provision = AccessProvision::create([
            'vm_id' => $vmWithProvision->id,
            'credential_revision' => 3,
            'hashed_password' => '$6$rounds=5000$saltsalt$hashed',
            'expires_at' => now()->addMinutes(30),
        ]);

        $vmWithoutProvision = $this->createVm([
            'name' => 'stale-without-provision',
            'status' => Running::class,
            'access_status' => AccessStatus::Pending,
            'credential_revision' => 0,
        ]);

        $staleAt = now()->subSeconds(180);
        DB::table('virtual_machines')
            ->whereIn('id', [$vmWithProvision->id, $vmWithoutProvision->id])
            ->update(['updated_at' => $staleAt]);

        Queue::fake();

        $dispatched = app(VmReconciliationService::class)->sweepStalePendingAccess();

        $this->assertSame(2, $dispatched);
        Queue::assertPushed(AccessProvisionJob::class, 2);

        Queue::assertPushed(
            AccessProvisionJob::class,
            static fn (AccessProvisionJob $job): bool => $job->vmId === $vmWithProvision->id
                && $job->accessProvisionId === $provision->id
                && $job->credentialRevision === 3,
        );

        Queue::assertPushed(
            AccessProvisionJob::class,
            static fn (AccessProvisionJob $job): bool => $job->vmId === $vmWithoutProvision->id
                && $job->accessProvisionId === null
                && $job->credentialRevision === 1,
        );
    }

    public function test_sweep_ignores_recent_pending_applied_and_stopped_vms(): void
    {
        config()->set('provisioning.access_provision_sweep_seconds', 120);

        $recentPending = $this->createVm([
            'name' => 'recent-pending-vm',
            'status' => Running::class,
            'access_status' => AccessStatus::Pending,
        ]);

        $appliedVm = $this->createVm([
            'name' => 'stale-applied-vm',
            'status' => Running::class,
            'access_status' => AccessStatus::Applied,
        ]);

        $appliedUnverifiedVm = $this->createVm([
            'name' => 'stale-applied-unverified-vm',
            'status' => Running::class,
            'access_status' => AccessStatus::AppliedUnverified,
        ]);

        $failedVm = $this->createVm([
            'name' => 'stale-failed-vm',
            'status' => Running::class,
            'access_status' => AccessStatus::Failed,
        ]);

        $stoppedPendingVm = $this->createVm([
            'name' => 'stale-stopped-pending-vm',
            'status' => Stopped::class,
            'access_status' => AccessStatus::Pending,
        ]);

        DB::table('virtual_machines')
            ->where('id', $recentPending->id)
            ->update(['updated_at' => now()->subSeconds(30)]);

        DB::table('virtual_machines')
            ->whereIn('id', [
                $appliedVm->id,
                $appliedUnverifiedVm->id,
                $failedVm->id,
                $stoppedPendingVm->id,
            ])
            ->update(['updated_at' => now()->subSeconds(300)]);

        Queue::fake();

        $dispatched = app(VmReconciliationService::class)->sweepStalePendingAccess();

        $this->assertSame(0, $dispatched);
        Queue::assertNotPushed(AccessProvisionJob::class);
        Queue::assertNothingPushed();
    }

    public function test_reconcile_invokes_access_sweep_for_target_host_and_all_hosts(): void
    {
        config()->set('provisioning.access_provision_sweep_seconds', 120);

        $secondHost = Host::create([
            'name' => 'sweep-node-2',
            'endpoint_url' => 'https://127.0.0.2:8443',
            'driver' => 'fake',
            'is_active' => true,
            'status' => 'ok',
        ]);
        ensureDefaultPoolId($secondHost);

        $vmHostOne = $this->createVm([
            'host_id' => $this->host->id,
            'name' => 'host-one-stale-vm',
            'status' => Running::class,
            'access_status' => AccessStatus::Pending,
            'credential_revision' => 2,
        ]);

        $vmHostTwo = $this->createVm([
            'host_id' => $secondHost->id,
            'name' => 'host-two-stale-vm',
            'status' => Running::class,
            'access_status' => AccessStatus::Pending,
            'credential_revision' => 4,
        ]);

        DB::table('virtual_machines')
            ->whereIn('id', [$vmHostOne->id, $vmHostTwo->id])
            ->update(['updated_at' => now()->subSeconds(240)]);

        $fakeDriver = new FakeHypervisorDriver;
        $fakeDriver->projects = ['tenant-sweep-1'];
        $fakeDriver->instances = [];
        HypervisorManager::fake($fakeDriver);

        $service = app(VmReconciliationService::class);

        Queue::fake();
        $service->reconcile($this->host);

        Queue::assertPushed(AccessProvisionJob::class, 1);
        Queue::assertPushed(
            AccessProvisionJob::class,
            static fn (AccessProvisionJob $job): bool => $job->vmId === $vmHostOne->id
                && $job->credentialRevision === 2,
        );

        Queue::fake();
        $service->reconcile();

        Queue::assertPushed(AccessProvisionJob::class, 2);
        Queue::assertPushed(
            AccessProvisionJob::class,
            static fn (AccessProvisionJob $job): bool => $job->vmId === $vmHostOne->id,
        );
        Queue::assertPushed(
            AccessProvisionJob::class,
            static fn (AccessProvisionJob $job): bool => $job->vmId === $vmHostTwo->id,
        );
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function createVm(array $overrides = []): VirtualMachine
    {
        return VirtualMachine::create(array_merge([
            'user_id' => $this->customer->id,
            'host_id' => $this->host->id,
            'host_storage_pool_id' => ensureDefaultPoolId($this->host->id),
            'name' => 'sweep-vm-'.uniqid(),
            'incus_project' => 'tenant-sweep-1',
            'instance_type' => 'virtual-machine',
            'status' => Running::class,
            'cpu_cores' => 2,
            'ram_mb' => 2048,
            'disk_gb' => 20,
            'os_image' => 'ubuntu:24.04',
            'access_method' => AccessMethod::Exec,
            'access_status' => AccessStatus::Pending,
            'credential_revision' => 1,
        ], $overrides));
    }
}
