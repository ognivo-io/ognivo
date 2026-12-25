<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Actions\Ipam\AllocateIpAction;
use App\Enums\IpAllocationStatus;
use App\Enums\NetworkStatus;
use App\Enums\Vm\AccessMethod;
use App\Enums\Vm\AccessStatus;
use App\Events\AdminVirtualMachineStatusUpdated;
use App\Events\VirtualMachineStatusUpdated;
use App\Jobs\AccessProvisionJob;
use App\Jobs\ProvisionVmJob;
use App\Models\AccessProvision;
use App\Models\Host;
use App\Models\Image;
use App\Models\IpPool;
use App\Models\User;
use App\Models\UserQuota;
use App\Models\VirtualMachine;
use App\Services\Hypervisor\Drivers\FakeHypervisorDriver;
use App\Services\Hypervisor\HypervisorManager;
use App\Services\Hypervisor\InstanceSpecBuilder;
use App\States\Vm\Failed;
use App\States\Vm\Running;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

final class ProvisionVmJobTest extends TestCase
{
    use RefreshDatabase;

    private Host $host;

    private User $user;

    private IpPool $pool;

    private FakeHypervisorDriver $driver;

    private HypervisorManager $manager;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake([AccessProvisionJob::class]);
        config(['app.allow_fake_driver' => true]);
        $this->driver = new FakeHypervisorDriver;
        HypervisorManager::fake($this->driver);
        $this->manager = app(HypervisorManager::class);

        Role::firstOrCreate(['name' => 'customer', 'guard_name' => 'web']);

        $this->host = Host::create([
            'name' => 'test-node-'.uniqid(),
            'endpoint_url' => 'https://127.0.0.1:8443',
            'driver' => 'fake',
            'status' => 'ok',
            'is_active' => true,
            'total_cpu_cores' => 32,
            'total_ram_mb' => 65536,
        ]);

        $this->user = User::factory()->create(['status' => 'active']);

        UserQuota::create([
            'user_id' => $this->user->id,
            'max_vms' => 5,
            'max_cpu_cores' => 16,
            'max_ram_mb' => 32768,
            'max_storage_gb' => 500,
            'max_ips' => 5,
        ]);

        $this->pool = IpPool::create([
            'host_id' => $this->host->id,
            'name' => 'Test Pool '.uniqid(),
            'cidr' => '10.50.0.0/24',
            'first_usable' => '10.50.0.10',
            'last_usable' => '10.50.0.50',
            'network_mode' => 'routed',
            'parent_interface' => 'eth0',
            'active' => true,
            'is_public' => true,
        ]);
    }

    private function createVmWithIp(string $name = 'test-vm'): array
    {
        $vm = VirtualMachine::create([
            'user_id' => $this->user->id,
            'host_id' => $this->host->id,
            'host_storage_pool_id' => ensureDefaultPoolId($this->host->id),
            'name' => $name.'-'.uniqid(),
            'incus_project' => 'default',
            'instance_type' => 'virtual-machine',
            'status' => 'provisioning',
            'cpu_cores' => 1,
            'ram_mb' => 1024,
            'disk_gb' => 10,
            'os_image' => 'ubuntu/24.04',
        ]);

        $allocation = app(AllocateIpAction::class)->handle($this->pool, $vm, $this->user);

        return [$vm, $allocation];
    }

    public function test_observed_equals_assigned_marks_network_status_observed(): void
    {
        /** @var VirtualMachine $vm */
        [$vm, $allocation] = $this->createVmWithIp('vm-observed');

        $this->driver->setInstanceStatus($vm, 'Running');
        $this->driver->setInstanceState($vm, [
            'status' => 'Running',
            'network' => [
                'eth0' => [
                    'addresses' => [
                        [
                            'family' => 'inet',
                            'address' => $vm->ipv4_address,
                            'netmask' => '32',
                            'scope' => 'global',
                        ],
                    ],
                ],
            ],
        ]);

        $job = new ProvisionVmJob($vm->id, $allocation->id);
        $job->handle($this->manager);

        $vm->refresh();
        $this->assertTrue($vm->status->equals(Running::class));
        $this->assertSame(NetworkStatus::Observed, $vm->network_status);
    }

    public function test_observed_not_equals_assigned_marks_mismatch_and_vm_running(): void
    {
        /** @var VirtualMachine $vm */
        [$vm, $allocation] = $this->createVmWithIp('vm-mismatch');

        $this->driver->setInstanceStatus($vm, 'Running');
        $this->driver->setInstanceState($vm, [
            'status' => 'Running',
            'network' => [
                'eth0' => [
                    'addresses' => [
                        [
                            'family' => 'inet',
                            'address' => '192.168.1.199',
                            'netmask' => '32',
                            'scope' => 'global',
                        ],
                    ],
                ],
            ],
        ]);

        $job = new ProvisionVmJob($vm->id, $allocation->id);
        $job->handle($this->manager);

        $vm->refresh();
        $this->assertTrue($vm->status->equals(Running::class));
        $this->assertSame(NetworkStatus::Mismatch, $vm->network_status);
    }

    public function test_permanent_create_failure_marks_failed_cools_allocation_and_deletes_instance(): void
    {
        /** @var VirtualMachine $vm */
        [$vm, $allocation] = $this->createVmWithIp('vm-perm-fail');

        // Status Unknown and creation fails permanently
        $this->driver->setInstanceStatus($vm, 'Unknown');
        $this->driver->setFailAction('createInstance', true);

        $job = new ProvisionVmJob($vm->id, $allocation->id);

        // Permanent failure must NOT throw
        $job->handle($this->manager);

        $vm->refresh();
        $this->assertTrue($vm->status->equals(Failed::class));
        $this->assertSame(NetworkStatus::Unassigned, $vm->network_status);
        $this->assertIsArray($vm->metadata);
        $this->assertArrayHasKey('failure_reason', $vm->metadata);
        $this->assertStringContainsString('Hypervisor rejected instance creation', (string) $vm->metadata['failure_reason']);

        $allocation->refresh();
        $this->assertSame(IpAllocationStatus::Cooling, $allocation->status);
        $this->assertNull($allocation->virtual_machine_id);

        $this->assertTrue($this->driver->wasInstanceDeleted($vm));
    }

    public function test_transient_failure_retried_and_succeeds(): void
    {
        /** @var VirtualMachine $vm */
        [$vm, $allocation] = $this->createVmWithIp('vm-transient');

        $this->driver->setInstanceStatus($vm, 'Unknown');

        // First attempt throws a transient ConnectionException
        $attempts = 0;
        $this->driver->setActionCallback('createInstance', function (VirtualMachine $v) use (&$attempts): bool {
            $attempts++;
            if ($attempts === 1) {
                throw new ConnectionException('Connection to hypervisor socket timed out');
            }

            return true;
        });

        $job = new ProvisionVmJob($vm->id, $allocation->id);

        // Attempt 1: Transient error rethrown
        try {
            $job->handle($this->manager);
            $this->fail('Expected transient ConnectionException to be rethrown');
        } catch (ConnectionException $e) {
            $this->assertStringContainsString('timed out', $e->getMessage());
        }

        // VM must NOT be marked Failed after a transient failure
        $vm->refresh();
        $this->assertFalse($vm->status->equals(Failed::class));

        // Attempt 2: Retry succeeds
        $this->driver->setInstanceStatus($vm, 'Running');
        $this->driver->setInstanceState($vm, [
            'status' => 'Running',
            'network' => [
                'eth0' => [
                    'addresses' => [
                        [
                            'family' => 'inet',
                            'address' => $vm->ipv4_address,
                            'netmask' => '32',
                            'scope' => 'global',
                        ],
                    ],
                ],
            ],
        ]);

        $job->handle($this->manager);

        $vm->refresh();
        $this->assertTrue($vm->status->equals(Running::class));
        $this->assertSame(NetworkStatus::Observed, $vm->network_status);
    }

    public function test_job_payload_restored_from_queue_produces_same_behaviour(): void
    {
        config(['provisioning.network_wait_seconds' => 5]);

        /** @var VirtualMachine $vm */
        [$vm, $allocation] = $this->createVmWithIp('vm-payload');

        $this->driver->setInstanceStatus($vm, 'Running');
        $this->driver->setInstanceState($vm, [
            'status' => 'Running',
            'network' => [],
        ]);

        // Attempt 1: In-memory job starts with DB wait timestamp unset
        $job1 = new ProvisionVmJob($vm->id, $allocation->id);
        $job1->handle($this->manager);

        $vm->refresh();
        $this->assertNotNull($vm->network_wait_started_at);
        $this->assertSame(NetworkStatus::Assigned, $vm->network_status);

        // Simulate queue re-queue: restored job has original constructor args
        $serialized = serialize(new ProvisionVmJob($vm->id, $allocation->id));
        /** @var ProvisionVmJob $jobRestored */
        $jobRestored = unserialize($serialized);

        // Run before deadline has elapsed -> still waiting, does not mark unverified prematurely
        $jobRestored->handle($this->manager);
        $vm->refresh();
        $this->assertSame(NetworkStatus::Assigned, $vm->network_status);

        // Fast forward network_wait_started_at past the 5s threshold
        $vm->update(['network_wait_started_at' => now()->subSeconds(6)]);

        // Restored job still succeeds in marking unverified based on DB timestamp
        $serialized2 = serialize(new ProvisionVmJob($vm->id, $allocation->id));
        /** @var ProvisionVmJob $jobRestored2 */
        $jobRestored2 = unserialize($serialized2);

        $jobRestored2->handle($this->manager);

        $vm->refresh();
        $this->assertTrue($vm->status->equals(Running::class));
        $this->assertSame(NetworkStatus::Unverified, $vm->network_status);
    }

    public function test_broadcast_of_network_status_and_ip_changes_via_model_saved_hook(): void
    {
        Event::fake([
            VirtualMachineStatusUpdated::class,
            AdminVirtualMachineStatusUpdated::class,
        ]);

        [$vm] = $this->createVmWithIp('vm-broadcast');

        // Clear events from creation
        Event::fake([
            VirtualMachineStatusUpdated::class,
            AdminVirtualMachineStatusUpdated::class,
        ]);

        $vm->network_status = NetworkStatus::Observed;
        $vm->save();

        Event::assertDispatched(VirtualMachineStatusUpdated::class, function (VirtualMachineStatusUpdated $event) use ($vm) {
            return $event->vm['id'] === $vm->id && ($event->vm['network_status'] ?? null) === 'observed';
        });

        Event::assertDispatched(AdminVirtualMachineStatusUpdated::class, function (AdminVirtualMachineStatusUpdated $event) use ($vm) {
            return $event->vm['id'] === $vm->id && ($event->vm['network_status'] ?? null) === 'observed';
        });
    }

    public function test_spec_builder_domain_exception_marks_vm_failed_immediately_with_readable_reason(): void
    {
        Image::firstOrCreate(
            ['name' => 'ubuntu/24.04'],
            [
                'source' => 'https://images.linuxcontainers.org',
                'protocol' => 'simplestreams',
                'os_type' => 'linux',
                'enabled' => true,
            ]
        );

        $badPool = IpPool::create([
            'host_id' => $this->host->id,
            'name' => 'Empty Interface Pool',
            'cidr' => '10.60.0.0/24',
            'first_usable' => '10.60.0.10',
            'last_usable' => '10.60.0.50',
            'network_mode' => 'bridged',
            'parent_interface' => '',
            'active' => true,
            'is_public' => true,
        ]);

        $vm = VirtualMachine::create([
            'user_id' => $this->user->id,
            'host_id' => $this->host->id,
            'host_storage_pool_id' => ensureDefaultPoolId($this->host->id),
            'name' => 'vm-bad-spec-'.uniqid(),
            'incus_project' => 'default',
            'instance_type' => 'virtual-machine',
            'status' => 'provisioning',
            'cpu_cores' => 1,
            'ram_mb' => 1024,
            'disk_gb' => 10,
            'os_image' => 'ubuntu/24.04',
        ]);

        $allocation = app(AllocateIpAction::class)->handle($badPool, $vm, $this->user);

        $this->driver->setInstanceStatus($vm, 'Unknown');
        $this->driver->setActionCallback('createInstance', function (VirtualMachine $targetVm): bool {
            app(InstanceSpecBuilder::class)->build($targetVm, storagePool: 'default');

            return true;
        });

        $job = new ProvisionVmJob($vm->id, $allocation->id);
        $job->handle($this->manager);

        $vm->refresh();
        $this->assertTrue($vm->status->equals(Failed::class));
        $this->assertSame(NetworkStatus::Unassigned, $vm->network_status);
        $this->assertIsArray($vm->metadata);
        $this->assertStringContainsString('parent_interface', (string) ($vm->metadata['raw_failure_reason'] ?? ''));

        $allocation->refresh();
        $this->assertSame(IpAllocationStatus::Cooling, $allocation->status);
    }

    public function test_serialized_payload_contains_vm_id_without_eloquent_model(): void
    {
        /** @var VirtualMachine $vm */
        [$vm, $allocation] = $this->createVmWithIp('vm-serialize');

        $serialized = serialize(new ProvisionVmJob($vm->id, $allocation->id));

        $this->assertStringContainsString('vmId', $serialized);
        $this->assertStringNotContainsString('VirtualMachine', $serialized);
    }

    public function test_handle_returns_cleanly_when_vm_does_not_exist(): void
    {
        /** @var list<MessageLogged> $loggedEvents */
        $loggedEvents = [];
        Log::listen(function (MessageLogged $event) use (&$loggedEvents): void {
            $loggedEvents[] = $event;
        });

        (new ProvisionVmJob(999999))->handle($this->manager);

        $this->assertNotEmpty($loggedEvents);
        $this->assertTrue(
            collect($loggedEvents)->contains(
                static fn (MessageLogged $event): bool => $event->level === 'info'
                    && str_contains($event->message, 'Skipping ProvisionVmJob for missing VM #999999')
            )
        );
    }

    public function test_failed_handler_sanitizes_exception_message_and_compensates_vm(): void
    {
        /** @var VirtualMachine $vm */
        [$vm, $allocation] = $this->createVmWithIp('vm-failed-sanitized');

        /** @var list<MessageLogged> $loggedEvents */
        $loggedEvents = [];
        Log::listen(function (MessageLogged $event) use (&$loggedEvents): void {
            $loggedEvents[] = $event;
        });

        $job = new ProvisionVmJob($vm->id, $allocation->id);
        $job->failed(new \RuntimeException('SensitiveSecretInException_98765'));

        $freshVm = $vm->fresh();
        $this->assertNotNull($freshVm);
        $this->assertTrue($freshVm->status->equals(Failed::class));
        $this->assertStringNotContainsString(
            'SensitiveSecretInException_98765',
            (string) json_encode($freshVm->metadata),
        );

        $this->assertTrue(
            collect($loggedEvents)->contains(
                static fn (MessageLogged $event): bool => $event->level === 'error'
                    && str_contains($event->message, 'code=provision_job_failed')
                    && str_contains($event->message, 'exception=RuntimeException')
                    && ! array_key_exists('exception', $event->context)
            )
        );

        foreach ($loggedEvents as $event) {
            $this->assertStringNotContainsString('SensitiveSecretInException_98765', $event->message);
            $this->assertStringNotContainsString(
                'SensitiveSecretInException_98765',
                (string) json_encode($event->context),
            );
        }
    }

    public function test_access_provision_job_is_dispatched_only_when_vm_transitions_to_running(): void
    {
        config(['provisioning.network_wait_seconds' => 30]);

        /** @var VirtualMachine $vm */
        [$vm, $allocation] = $this->createVmWithIp('vm-access-dispatch');
        $vm->update([
            'access_method' => AccessMethod::Exec,
            'access_status' => null,
            'credential_revision' => 2,
        ]);

        $provision = AccessProvision::query()->create([
            'vm_id' => $vm->id,
            'credential_revision' => 2,
            'hashed_password' => '$6$salt$hashed',
            'expires_at' => now()->addMinutes(15),
        ]);

        $this->driver->setInstanceStatus($vm, 'Running');
        $this->driver->setInstanceState($vm, [
            'status' => 'Running',
            'network' => [],
        ]);

        $job = new ProvisionVmJob($vm->id, $allocation->id);
        $job->handle($this->manager);

        $vm->refresh();
        $this->assertFalse($vm->status->equals(Running::class));
        Queue::assertNotPushed(AccessProvisionJob::class);

        $this->driver->setInstanceState($vm, [
            'status' => 'Running',
            'network' => [
                'eth0' => [
                    'addresses' => [
                        [
                            'family' => 'inet',
                            'address' => $vm->ipv4_address,
                            'netmask' => '32',
                            'scope' => 'global',
                        ],
                    ],
                ],
            ],
        ]);

        $job->handle($this->manager);

        $vm->refresh();
        $this->assertTrue($vm->status->equals(Running::class));
        $this->assertSame(AccessStatus::Pending, $vm->access_status);

        Queue::assertPushedTimes(AccessProvisionJob::class, 1);
        Queue::assertPushed(
            AccessProvisionJob::class,
            static fn (AccessProvisionJob $dispatched): bool => $dispatched->vmId === $vm->id
                && $dispatched->accessProvisionId === $provision->id
                && $dispatched->credentialRevision === 2
        );
    }

    public function test_access_provision_job_is_not_redispatched_when_vm_is_already_running(): void
    {
        /** @var VirtualMachine $vm */
        [$vm, $allocation] = $this->createVmWithIp('vm-already-running');
        $vm->update([
            'status' => 'running',
            'access_method' => AccessMethod::Exec,
            'access_status' => AccessStatus::Pending,
            'credential_revision' => 3,
        ]);

        $this->driver->setInstanceStatus($vm, 'Running');
        $this->driver->setInstanceState($vm, [
            'status' => 'Running',
            'network' => [
                'eth0' => [
                    'addresses' => [
                        [
                            'family' => 'inet',
                            'address' => $vm->ipv4_address,
                            'netmask' => '32',
                            'scope' => 'global',
                        ],
                    ],
                ],
            ],
        ]);

        $job = new ProvisionVmJob($vm->id, $allocation->id);
        $job->handle($this->manager);

        Queue::assertNotPushed(AccessProvisionJob::class);
    }

    public function test_delayed_cloud_init_provisioning_extends_ttl_and_keeps_password(): void
    {
        $hash = '$6$rounds=5000$delayedttlsalt12$DelayedHashValue1234567890';
        /** @var VirtualMachine $vm */
        [$vm, $allocation] = $this->createVmWithIp('vm-delayed-ttl');
        $vm->update([
            'access_method' => AccessMethod::CloudInit,
            'access_status' => AccessStatus::Pending,
            'default_user' => 'ubuntu',
            'credential_revision' => 1,
            'guest_password_set' => true,
            'ssh_password_auth' => true,
        ]);

        $this->driver->setInstanceStatus($vm, 'Unknown');

        AccessProvision::query()->create([
            'vm_id' => $vm->id,
            'credential_revision' => 1,
            'hashed_password' => $hash,
            'expires_at' => now()->subMinute(),
        ]);

        $capturedSpec = null;
        $this->driver->setActionCallback('createInstance', function (VirtualMachine $targetVm) use ($allocation, &$capturedSpec): bool {
            $capturedSpec = app(InstanceSpecBuilder::class)->build($targetVm, $allocation, 'default');
            $this->driver->setInstanceStatus($targetVm, 'Stopped');

            return true;
        });

        $job = new ProvisionVmJob($vm->id, $allocation->id);
        $job->handle($this->manager);

        $this->assertNotNull($capturedSpec);
        $this->assertStringContainsString($hash, (string) ($capturedSpec['config']['cloud-init.user-data'] ?? ''));
    }

    public function test_cloud_init_provisioning_fails_early_when_material_missing_and_creates_no_instance(): void
    {
        /** @var VirtualMachine $vm */
        [$vm, $allocation] = $this->createVmWithIp('vm-expired-ttl');
        $vm->update([
            'access_method' => AccessMethod::CloudInit,
            'access_status' => AccessStatus::Pending,
            'default_user' => 'ubuntu',
            'credential_revision' => 1,
            'guest_password_set' => true,
            'ssh_password_auth' => true,
        ]);

        $this->driver->setInstanceStatus($vm, 'Unknown');

        AccessProvision::query()->create([
            'vm_id' => $vm->id,
            'credential_revision' => 1,
            'hashed_password' => null,
            'expires_at' => now()->subMinute(),
        ]);

        $createCalled = false;
        $this->driver->setActionCallback('createInstance', function () use (&$createCalled): bool {
            $createCalled = true;

            return true;
        });

        $job = new ProvisionVmJob($vm->id, $allocation->id);
        $job->handle($this->manager);

        $vm->refresh();
        $this->assertFalse($createCalled);
        $this->assertTrue($vm->status->equals(Failed::class));
        $this->assertSame(AccessStatus::Failed, $vm->access_status);
        $this->assertSame('ACCESS_MATERIAL_EXPIRED', $vm->access_error);
        $this->assertSame('Unknown', $this->driver->getInstanceStatus($vm));
    }
}
