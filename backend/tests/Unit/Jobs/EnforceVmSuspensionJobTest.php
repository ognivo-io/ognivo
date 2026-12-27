<?php

declare(strict_types=1);

use App\Actions\Vm\EnforceVmSuspensionAction;
use App\Enums\QueueName;
use App\Enums\SuspensionSource;
use App\Enums\Vm\VmLockScope;
use App\Enums\Vm\VmSuspensionReason;
use App\Events\Instance\InstanceStopped;
use App\Jobs\EnforceVmSuspensionJob;
use App\Models\Host;
use App\Models\User;
use App\Models\VirtualMachine;
use App\Models\VmLock;
use App\Services\Hypervisor\Contracts\HypervisorDriverInterface;
use App\Services\Hypervisor\HypervisorManager;
use App\Services\Hypervisor\VmOperationLease;
use App\States\Vm\Provisioning;
use App\States\Vm\Running;
use App\States\Vm\Stopped;
use App\States\Vm\Suspended;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    $this->user = User::factory()->create(['status' => 'active']);
    $this->host = Host::create([
        'name' => 'enforce-node-1',
        'endpoint_url' => 'https://127.0.0.1:8443',
        'driver' => 'fake',
        'is_active' => true,
        'total_cpu_cores' => 16,
        'total_ram_mb' => 32768,
    ]);
});

afterEach(function (): void {
    HypervisorManager::resetFake();
});

test('EnforceVmSuspensionJob routes to QueueName::High and stores only scalar identifiers', function (): void {
    Queue::fake();

    $job = new EnforceVmSuspensionJob(42, true);

    expect($job->vmId)->toBe(42)
        ->and($job->force)->toBeTrue()
        ->and($job->queue)->toBe(QueueName::High->value)
        ->and($job->timeout)->toBe(120)
        ->and($job->tries)->toBe(0)
        ->and($job->maxExceptions)->toBe(3)
        ->and($job->backoff)->toBe([10, 30, 60]);

    $retryUntil = $job->retryUntil();
    expect($retryUntil)->toBeInstanceOf(DateTimeInterface::class)
        ->and($retryUntil->getTimestamp())->toBeGreaterThanOrEqual(now()->addMinutes(14)->getTimestamp())
        ->and($retryUntil->getTimestamp())->toBeLessThanOrEqual(now()->addMinutes(16)->getTimestamp());

    $middleware = $job->middleware();
    expect($middleware)->toHaveCount(1)
        ->and($middleware[0])->toBeInstanceOf(WithoutOverlapping::class);

    EnforceVmSuspensionJob::dispatch(42, false);
    Queue::assertPushedOn(QueueName::High->value, EnforceVmSuspensionJob::class);
});

test('EnforceVmSuspensionAction stops running locked VM gracefully and transitions to stopped', function (): void {
    Event::fake([InstanceStopped::class]);

    $vm = VirtualMachine::create([
        'user_id' => $this->user->id,
        'host_id' => $this->host->id,
        'host_storage_pool_id' => ensureDefaultPoolId($this->host->id),
        'name' => 'locked-running-vm',
        'incus_project' => 'proj-enforce',
        'instance_type' => 'virtual-machine',
        'status' => Running::class,
        'cpu_cores' => 1,
        'ram_mb' => 1024,
        'disk_gb' => 10,
        'os_image' => 'ubuntu:24.04',
    ]);
    VmLock::create([
        'virtual_machine_id' => $vm->id,
        'scope' => VmLockScope::Admin,
        'reason' => VmSuspensionReason::Manual,
        'created_by_source' => SuspensionSource::Admin,
    ]);

    $driver = Mockery::mock(HypervisorDriverInterface::class);
    $driver->shouldReceive('stopInstance')->once()->withArgs(
        fn (VirtualMachine $target, bool $force): bool => $target->id === $vm->id && $force === false
    )->andReturnTrue();
    HypervisorManager::fake($driver);

    $result = app(EnforceVmSuspensionAction::class)->handle($vm->id, false);

    expect($result)->toBeTrue()
        ->and($vm->fresh()->status->equals(Stopped::class))->toBeTrue();

    Event::assertDispatched(InstanceStopped::class, fn (InstanceStopped $e): bool => $e->instanceId === $vm->id);
});

test('EnforceVmSuspensionAction falls back to force stop when graceful stop fails', function (): void {
    Event::fake([InstanceStopped::class]);

    $vm = VirtualMachine::create([
        'user_id' => $this->user->id,
        'host_id' => $this->host->id,
        'host_storage_pool_id' => ensureDefaultPoolId($this->host->id),
        'name' => 'locked-frozen-vm',
        'incus_project' => 'proj-enforce',
        'instance_type' => 'container',
        'status' => Suspended::class,
        'cpu_cores' => 1,
        'ram_mb' => 512,
        'disk_gb' => 5,
        'os_image' => 'alpine:3.20',
    ]);
    VmLock::create([
        'virtual_machine_id' => $vm->id,
        'scope' => VmLockScope::Admin,
        'reason' => VmSuspensionReason::Abuse,
        'created_by_source' => SuspensionSource::Admin,
    ]);

    $driver = Mockery::mock(HypervisorDriverInterface::class);
    $driver->shouldReceive('stopInstance')->once()->withArgs(
        fn (VirtualMachine $target, bool $force): bool => $target->id === $vm->id && $force === false
    )->andReturnFalse();
    $driver->shouldReceive('stopInstance')->once()->withArgs(
        fn (VirtualMachine $target, bool $force): bool => $target->id === $vm->id && $force === true
    )->andReturnTrue();
    HypervisorManager::fake($driver);

    $result = app(EnforceVmSuspensionAction::class)->handle($vm->id, false);

    expect($result)->toBeTrue()
        ->and($vm->fresh()->status->equals(Stopped::class))->toBeTrue();
});

test('EnforceVmSuspensionAction skips unlocked, stopped, provisioning, and missing VMs', function (): void {
    $driver = Mockery::mock(HypervisorDriverInterface::class);
    $driver->shouldNotReceive('stopInstance');
    HypervisorManager::fake($driver);

    $unlockedVm = VirtualMachine::create([
        'user_id' => $this->user->id,
        'host_id' => $this->host->id,
        'host_storage_pool_id' => ensureDefaultPoolId($this->host->id),
        'name' => 'unlocked-vm',
        'incus_project' => 'proj-enforce',
        'instance_type' => 'virtual-machine',
        'status' => Running::class,
        'cpu_cores' => 1,
        'ram_mb' => 1024,
        'disk_gb' => 10,
        'os_image' => 'ubuntu:24.04',
    ]);

    $stoppedVm = VirtualMachine::create([
        'user_id' => $this->user->id,
        'host_id' => $this->host->id,
        'host_storage_pool_id' => ensureDefaultPoolId($this->host->id),
        'name' => 'stopped-locked-vm',
        'incus_project' => 'proj-enforce',
        'instance_type' => 'virtual-machine',
        'status' => Stopped::class,
        'cpu_cores' => 1,
        'ram_mb' => 1024,
        'disk_gb' => 10,
        'os_image' => 'ubuntu:24.04',
    ]);
    VmLock::create([
        'virtual_machine_id' => $stoppedVm->id,
        'scope' => VmLockScope::External,
        'reason' => VmSuspensionReason::Unpaid,
        'created_by_source' => SuspensionSource::External,
    ]);

    $provisioningVm = VirtualMachine::create([
        'user_id' => $this->user->id,
        'host_id' => $this->host->id,
        'host_storage_pool_id' => ensureDefaultPoolId($this->host->id),
        'name' => 'provisioning-locked-vm',
        'incus_project' => 'proj-enforce',
        'instance_type' => 'virtual-machine',
        'status' => Provisioning::class,
        'cpu_cores' => 1,
        'ram_mb' => 1024,
        'disk_gb' => 10,
        'os_image' => 'ubuntu:24.04',
    ]);
    VmLock::create([
        'virtual_machine_id' => $provisioningVm->id,
        'scope' => VmLockScope::Admin,
        'reason' => VmSuspensionReason::Manual,
        'created_by_source' => SuspensionSource::Admin,
    ]);

    $action = app(EnforceVmSuspensionAction::class);

    expect($action->handle(999999, false))->toBeTrue()
        ->and($action->handle($unlockedVm->id, false))->toBeTrue()
        ->and($action->handle($stoppedVm->id, false))->toBeTrue()
        ->and($action->handle($provisioningVm->id, false))->toBeTrue();
});

test('EnforceVmSuspensionAction returns false when VM operation lease is already held', function (): void {
    $vm = VirtualMachine::create([
        'user_id' => $this->user->id,
        'host_id' => $this->host->id,
        'host_storage_pool_id' => ensureDefaultPoolId($this->host->id),
        'name' => 'busy-locked-vm',
        'incus_project' => 'proj-enforce',
        'instance_type' => 'virtual-machine',
        'status' => Running::class,
        'cpu_cores' => 1,
        'ram_mb' => 1024,
        'disk_gb' => 10,
        'os_image' => 'ubuntu:24.04',
    ]);
    VmLock::create([
        'virtual_machine_id' => $vm->id,
        'scope' => VmLockScope::Admin,
        'reason' => VmSuspensionReason::Manual,
        'created_by_source' => SuspensionSource::Admin,
    ]);

    $lease = VmOperationLease::forVm($vm->id);
    expect($lease->acquire())->toBeTrue();

    try {
        expect(app(EnforceVmSuspensionAction::class)->handle($vm->id, false))->toBeFalse();
    } finally {
        $lease->release();
    }
});

test('EnforceVmSuspensionJob failed handler logs sanitized metadata only', function (): void {
    Log::shouldReceive('error')
        ->once()
        ->withArgs(function (string $message): bool {
            return str_contains($message, 'VM #77')
                && str_contains($message, 'code=enforce_suspension_failed')
                && str_contains($message, 'exception=RuntimeException')
                && ! str_contains($message, 'secret-internal-detail');
        });

    $job = new EnforceVmSuspensionJob(77, false);
    $job->failed(new RuntimeException('secret-internal-detail'));
});
