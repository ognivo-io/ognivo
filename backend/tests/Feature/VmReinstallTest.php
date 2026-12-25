<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\Image\CapabilitiesSource;
use App\Enums\Image\SshServerMode;
use App\Enums\IpAllocationStatus;
use App\Enums\NetworkStatus;
use App\Enums\Vm\AccessMethod;
use App\Enums\Vm\AccessStatus;
use App\Jobs\AccessProvisionJob;
use App\Jobs\ReinstallVmJob;
use App\Models\AccessProvision;
use App\Models\Host;
use App\Models\Image;
use App\Models\ImageTypeProfile;
use App\Models\IpAllocation;
use App\Models\IpPool;
use App\Models\SshKey;
use App\Models\SystemSetting;
use App\Models\User;
use App\Models\UserQuota;
use App\Models\VirtualMachine;
use App\Services\Access\GuestPasswordHasher;
use App\Services\Hypervisor\Contracts\HypervisorDriverInterface;
use App\Services\Hypervisor\Drivers\AbstractIncusLxdDriver;
use App\Services\Hypervisor\Drivers\FakeHypervisorDriver;
use App\Services\Hypervisor\HypervisorManager;
use App\Services\Hypervisor\InstanceSpecBuilder;
use App\States\Vm\Deleted;
use App\States\Vm\Deleting;
use App\States\Vm\Failed;
use App\States\Vm\Provisioning;
use App\States\Vm\Running;
use App\States\Vm\Stopped;
use App\States\Vm\Suspended;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Mockery;
use RuntimeException;
use Spatie\Permission\Models\Role;
use Tests\Support\SecretLeakHarness;
use Tests\TestCase;

final class VmReinstallTest extends TestCase
{
    use RefreshDatabase;

    private SecretLeakHarness $harness;

    private User $tenant;

    private User $otherTenant;

    private User $admin;

    private Host $host;

    private IpPool $pool;

    private Image $linuxImage;

    private Image $otherLinuxImage;

    private Image $windowsImage;

    private Image $disabledImage;

    private FakeHypervisorDriver $driver;

    protected function setUp(): void
    {
        parent::setUp();

        $this->harness = SecretLeakHarness::capture();

        config(['app.allow_fake_driver' => true]);
        $this->driver = new FakeHypervisorDriver;
        HypervisorManager::fake($this->driver);

        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        Role::firstOrCreate(['name' => 'customer', 'guard_name' => 'web']);

        $this->tenant = User::factory()->create(['status' => 'active']);
        $this->tenant->assignRole('customer');

        $this->otherTenant = User::factory()->create(['status' => 'active']);
        $this->otherTenant->assignRole('customer');

        $this->admin = User::factory()->create(['status' => 'active']);
        $this->admin->assignRole('admin');

        UserQuota::create([
            'user_id' => $this->tenant->id,
            'max_vms' => 10,
            'max_cpu_cores' => 32,
            'max_ram_mb' => 65536,
            'max_storage_gb' => 1000,
            'max_ips' => 10,
            'max_snapshots' => 5,
        ]);

        $this->host = Host::create([
            'name' => 'compute-node-'.uniqid(),
            'endpoint_url' => 'https://127.0.0.1:8443',
            'driver' => 'fake',
            'status' => 'ok',
            'is_active' => true,
            'total_cpu_cores' => 32,
            'total_ram_mb' => 65536,
            'capacity_source' => 'discovered',
            'capacity_synced_at' => now(),
        ]);

        $this->pool = IpPool::create([
            'host_id' => $this->host->id,
            'name' => 'Pool-'.uniqid(),
            'cidr' => '10.60.0.0/24',
            'first_usable' => '10.60.0.10',
            'last_usable' => '10.60.0.50',
            'network_mode' => 'routed',
            'parent_interface' => 'eth0',
            'is_public' => true,
        ]);

        $this->linuxImage = Image::firstOrCreate(
            ['name' => 'ubuntu/24.04'],
            [
                'source' => 'https://images.linuxcontainers.org',
                'protocol' => 'simplestreams',
                'os_type' => 'linux',
                'enabled' => true,
            ]
        );
        $this->linuxImage->hosts()->syncWithoutDetaching([$this->host->id]);
        $this->ensureDefaultProfiles($this->linuxImage, defaultVmUser: 'ubuntu');

        $this->otherLinuxImage = Image::firstOrCreate(
            ['name' => 'debian/12'],
            [
                'source' => 'https://images.linuxcontainers.org',
                'protocol' => 'simplestreams',
                'os_type' => 'linux',
                'enabled' => true,
            ]
        );
        $this->otherLinuxImage->hosts()->syncWithoutDetaching([$this->host->id]);
        $this->ensureDefaultProfiles($this->otherLinuxImage, defaultVmUser: 'debian');

        $this->windowsImage = Image::firstOrCreate(
            ['name' => 'windows/server-2022'],
            [
                'source' => 'https://images.linuxcontainers.org',
                'protocol' => 'simplestreams',
                'os_type' => 'windows',
                'enabled' => true,
            ]
        );
        $this->windowsImage->hosts()->syncWithoutDetaching([$this->host->id]);
        ImageTypeProfile::updateOrCreate(
            ['image_id' => $this->windowsImage->id, 'instance_type' => 'virtual-machine'],
            [
                'has_cloud_init' => false,
                'has_agent' => true,
                'ssh_server' => SshServerMode::Absent,
                'default_user' => 'Administrator',
                'capabilities_source' => CapabilitiesSource::Declared,
            ],
        );

        $this->disabledImage = Image::firstOrCreate(
            ['name' => 'archlinux/current'],
            [
                'source' => 'https://images.linuxcontainers.org',
                'protocol' => 'simplestreams',
                'os_type' => 'linux',
                'enabled' => false,
            ]
        );
        $this->disabledImage->hosts()->syncWithoutDetaching([$this->host->id]);

        $this->clearRateLimit($this->tenant);
        $this->clearRateLimit($this->otherTenant);
        $this->clearRateLimit($this->admin);
    }

    protected function tearDown(): void
    {
        HypervisorManager::resetFake();
        $this->harness->cleanup();

        parent::tearDown();
    }

    private function ensureDefaultProfiles(Image $image, string $defaultVmUser): void
    {
        ImageTypeProfile::updateOrCreate(
            ['image_id' => $image->id, 'instance_type' => 'container'],
            [
                'has_cloud_init' => false,
                'has_agent' => false,
                'ssh_server' => SshServerMode::Install,
                'default_user' => 'root',
                'capabilities_source' => CapabilitiesSource::Declared,
            ],
        );

        ImageTypeProfile::updateOrCreate(
            ['image_id' => $image->id, 'instance_type' => 'virtual-machine'],
            [
                'has_cloud_init' => true,
                'has_agent' => true,
                'ssh_server' => SshServerMode::Install,
                'default_user' => $defaultVmUser,
                'capabilities_source' => CapabilitiesSource::Declared,
            ],
        );
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function createVm(array $attributes = []): VirtualMachine
    {
        /** @var array<model-property<VirtualMachine>, mixed> $data */
        $data = array_merge([
            'user_id' => $this->tenant->id,
            'host_id' => $this->host->id,
            'host_storage_pool_id' => ensureDefaultPoolId($this->host->id),
            'name' => 'vm-'.uniqid(),
            'incus_project' => 'user-'.$this->tenant->id,
            'instance_type' => 'virtual-machine',
            'status' => Running::class,
            'cpu_cores' => 1,
            'ram_mb' => 1024,
            'disk_gb' => 10,
            'os_image' => $this->linuxImage->name,
            'ipv4_address' => '10.60.0.15',
            'network_status' => NetworkStatus::Observed,
        ], $attributes);

        return VirtualMachine::create($data);
    }

    private function assignIp(VirtualMachine $vm, string $ipString = '10.60.0.15'): IpAllocation
    {
        /** @var IpAllocation $allocation */
        $allocation = IpAllocation::create([
            'pool_id' => $this->pool->id,
            'address' => inet_pton($ipString),
            'ip_string' => $ipString,
            'status' => 'allocated',
            'user_id' => $vm->user_id,
            'virtual_machine_id' => $vm->id,
            'allocated_at' => now(),
        ]);

        $vm->update(['ipv4_address' => $ipString]);

        return $allocation;
    }

    private function clearRateLimit(User $user): void
    {
        RateLimiter::clear('vm-actions:user:'.$user->id);
        RateLimiter::clear('vm-actions:'.$user->id);
    }

    /**
     * @return array<string, mixed>
     */
    private function assertAuditLogEntry(
        string $action,
        string $outcome,
        ?int $tenantUserId = null,
        string $visibility = 'tenant',
        ?int $subjectId = null,
    ): array {
        $query = DB::table('audit_logs')
            ->where('action', $action)
            ->where('outcome', $outcome)
            ->where('visibility', $visibility);

        if ($tenantUserId !== null) {
            $query->where('tenant_user_id', $tenantUserId);
        } else {
            $query->whereNull('tenant_user_id');
        }

        if ($subjectId !== null) {
            $query->where('subject_id', $subjectId);
        }

        /** @var \stdClass|null $row */
        $row = $query->latest('id')->first();
        $this->assertNotNull($row, "Failed asserting audit_log row exists for [{$action}] with outcome [{$outcome}].");

        $this->assertNotEmpty($row->request_id, "Audit log row for [{$action}] has empty request_id.");

        $contextData = [];
        if (isset($row->context) && is_string($row->context)) {
            /** @var mixed $decoded */
            $decoded = json_decode($row->context, true);
            $this->assertIsArray($decoded);
            /** @var array<string, mixed> $contextData */
            $contextData = $decoded;
        }

        return $contextData;
    }

    public function test_unauthorized_user_cannot_reinstall_foreign_vm(): void
    {
        Queue::fake([ReinstallVmJob::class]);

        $vm = $this->createVm();
        $this->clearRateLimit($this->otherTenant);

        $response = $this->actingAs($this->otherTenant)
            ->postJson("/api/v1/vms/{$vm->id}/action", [
                'action' => 'reinstall',
            ]);

        $response->assertStatus(403);

        $this->assertAuditLogEntry(
            action: 'vm.action.denied',
            outcome: 'denied',
            tenantUserId: $this->tenant->id,
            subjectId: $vm->id,
        );

        Queue::assertNotPushed(ReinstallVmJob::class);

        $vm->refresh();
        $this->assertTrue($vm->status->equals(Running::class));
    }

    public function test_tenant_can_initiate_reinstall_on_own_vm(): void
    {
        Queue::fake([ReinstallVmJob::class]);

        $vm = $this->createVm();
        $this->clearRateLimit($this->tenant);

        $response = $this->actingAs($this->tenant)
            ->postJson("/api/v1/vms/{$vm->id}/action", [
                'action' => 'reinstall',
            ]);

        $response->assertStatus(200);
        $response->assertJsonPath('virtual_machine.status', 'provisioning');

        $vm->refresh();
        $this->assertTrue($vm->status->equals(Provisioning::class));

        Queue::assertPushed(ReinstallVmJob::class, function (ReinstallVmJob $job) use ($vm): bool {
            return $job->vmId === $vm->id;
        });

        $context = $this->assertAuditLogEntry(
            action: 'vm.reinstall.requested',
            outcome: 'success',
            tenantUserId: $this->tenant->id,
            subjectId: $vm->id,
        );
        $this->assertSame($vm->os_image, $context['os_image'] ?? null);
    }

    public function test_admin_can_reinstall_any_vm(): void
    {
        Queue::fake([ReinstallVmJob::class]);

        $vm = $this->createVm();
        $this->clearRateLimit($this->admin);

        $response = $this->actingAs($this->admin)
            ->postJson("/api/v1/vms/{$vm->id}/action", [
                'action' => 'reinstall',
            ]);

        $response->assertStatus(200);
        $response->assertJsonPath('virtual_machine.status', 'provisioning');

        $vm->refresh();
        $this->assertTrue($vm->status->equals(Provisioning::class));

        Queue::assertPushed(ReinstallVmJob::class);
    }

    public function test_reinstall_rejected_in_invalid_states(): void
    {
        Queue::fake([ReinstallVmJob::class]);

        $invalidStates = [
            Provisioning::class,
            Deleting::class,
            Deleted::class,
        ];

        foreach ($invalidStates as $stateClass) {
            $vm = $this->createVm(['status' => $stateClass]);
            $this->clearRateLimit($this->tenant);

            $response = $this->actingAs($this->tenant)
                ->postJson("/api/v1/vms/{$vm->id}/action", [
                    'action' => 'reinstall',
                ]);

            $response->assertStatus(409);

            $context = $this->assertAuditLogEntry(
                action: 'vm.action.denied',
                outcome: 'denied',
                tenantUserId: $this->tenant->id,
                subjectId: $vm->id,
            );
            $this->assertSame('reinstall', $context['action'] ?? null);
            $this->assertSame('invalid_state_transition', $context['reason'] ?? null);
        }

        Queue::assertNotPushed(ReinstallVmJob::class);
    }

    public function test_reinstall_allowed_in_valid_states(): void
    {
        Queue::fake([ReinstallVmJob::class]);

        $validStates = [
            Running::class,
            Stopped::class,
            Suspended::class,
            Failed::class,
        ];

        foreach ($validStates as $stateClass) {
            $vm = $this->createVm(['status' => $stateClass]);
            $this->clearRateLimit($this->tenant);

            $response = $this->actingAs($this->tenant)
                ->postJson("/api/v1/vms/{$vm->id}/action", [
                    'action' => 'reinstall',
                ]);

            $response->assertStatus(200);
            $response->assertJsonPath('virtual_machine.status', 'provisioning');

            $vm->refresh();
            $this->assertTrue($vm->status->equals(Provisioning::class));
        }

        Queue::assertPushed(ReinstallVmJob::class, count($validStates));
    }

    public function test_reinstall_with_disabled_image_returns_422(): void
    {
        Queue::fake([ReinstallVmJob::class]);

        $vm = $this->createVm();
        $this->clearRateLimit($this->tenant);

        $response = $this->actingAs($this->tenant)
            ->postJson("/api/v1/vms/{$vm->id}/action", [
                'action' => 'reinstall',
                'os_image' => $this->disabledImage->name,
            ]);

        $response->assertStatus(422);
        $response->assertJsonValidationErrors(['os_image']);
        Queue::assertNotPushed(ReinstallVmJob::class);
    }

    public function test_reinstall_with_unknown_image_returns_422(): void
    {
        Queue::fake([ReinstallVmJob::class]);

        $vm = $this->createVm();
        $this->clearRateLimit($this->tenant);

        $response = $this->actingAs($this->tenant)
            ->postJson("/api/v1/vms/{$vm->id}/action", [
                'action' => 'reinstall',
                'os_image' => 'unknown/image-does-not-exist',
            ]);

        $response->assertStatus(422);
        $response->assertJsonValidationErrors(['os_image']);
        Queue::assertNotPushed(ReinstallVmJob::class);
    }

    public function test_reinstall_container_with_non_linux_image_returns_422(): void
    {
        Queue::fake([ReinstallVmJob::class]);

        $vm = $this->createVm(['instance_type' => 'container']);
        $this->clearRateLimit($this->tenant);

        $response = $this->actingAs($this->tenant)
            ->postJson("/api/v1/vms/{$vm->id}/action", [
                'action' => 'reinstall',
                'os_image' => $this->windowsImage->name,
            ]);

        $response->assertStatus(422);
        $response->assertJsonValidationErrors(['os_image']);
        $response->assertJsonFragment([
            'os_image' => ['Containers (LXC) can only run Linux operating system images.'],
        ]);
        Queue::assertNotPushed(ReinstallVmJob::class);
    }

    public function test_reinstall_container_with_linux_image_succeeds(): void
    {
        Queue::fake([ReinstallVmJob::class]);

        $vm = $this->createVm(['instance_type' => 'container']);
        $this->clearRateLimit($this->tenant);

        $response = $this->actingAs($this->tenant)
            ->postJson("/api/v1/vms/{$vm->id}/action", [
                'action' => 'reinstall',
                'os_image' => $this->otherLinuxImage->name,
            ]);

        $response->assertStatus(200);
        $vm->refresh();
        $this->assertTrue($vm->status->equals(Provisioning::class));
        Queue::assertPushed(ReinstallVmJob::class);
    }

    public function test_reinstall_vm_with_non_linux_image_succeeds(): void
    {
        Queue::fake([ReinstallVmJob::class]);

        $vm = $this->createVm(['instance_type' => 'virtual-machine']);
        $this->clearRateLimit($this->tenant);

        $response = $this->actingAs($this->tenant)
            ->postJson("/api/v1/vms/{$vm->id}/action", [
                'action' => 'reinstall',
                'os_image' => $this->windowsImage->name,
            ]);

        $response->assertStatus(200);
        $vm->refresh();
        $this->assertTrue($vm->status->equals(Provisioning::class));
        Queue::assertPushed(ReinstallVmJob::class);
    }

    public function test_reinstall_fails_when_host_is_inactive(): void
    {
        Queue::fake([ReinstallVmJob::class]);

        $inactiveHost = Host::create([
            'name' => 'inactive-node-'.uniqid(),
            'endpoint_url' => 'https://127.0.0.1:8444',
            'driver' => 'fake',
            'status' => 'error',
            'is_active' => false,
            'total_cpu_cores' => 32,
            'total_ram_mb' => 65536,
            'capacity_source' => 'discovered',
            'capacity_synced_at' => now(),
        ]);
        ensureDefaultPoolId($inactiveHost);

        $vm = $this->createVm(['host_id' => $inactiveHost->id]);
        $this->clearRateLimit($this->tenant);

        $response = $this->actingAs($this->tenant)
            ->postJson("/api/v1/vms/{$vm->id}/action", [
                'action' => 'reinstall',
            ]);

        $response->assertStatus(422);
        $response->assertJsonValidationErrors(['host_id']);
        Queue::assertNotPushed(ReinstallVmJob::class);
    }

    public function test_reinstall_preserves_ip_allocation_and_address(): void
    {
        Queue::fake([ReinstallVmJob::class]);

        $vm = $this->createVm();
        $allocation = $this->assignIp($vm, '10.60.0.22');
        $this->clearRateLimit($this->tenant);

        $response = $this->actingAs($this->tenant)
            ->postJson("/api/v1/vms/{$vm->id}/action", [
                'action' => 'reinstall',
            ]);

        $response->assertStatus(200);

        // Before job executes, IP remains assigned to VM
        $vm->refresh();
        $allocation->refresh();
        $this->assertSame('10.60.0.22', $vm->ipv4_address);
        $this->assertSame(IpAllocationStatus::Allocated, $allocation->status);
        $this->assertSame($vm->id, $allocation->virtual_machine_id);

        // Execute ReinstallVmJob directly
        $manager = app(HypervisorManager::class);
        $job = new ReinstallVmJob($vm->id);
        $job->handle($manager);

        // After job completes, IP is still preserved
        $vm->refresh();
        $allocation->refresh();
        $this->assertSame('10.60.0.22', $vm->ipv4_address);
        $this->assertSame(IpAllocationStatus::Allocated, $allocation->status);
        $this->assertSame($vm->id, $allocation->virtual_machine_id);
    }

    public function test_end_to_end_reinstall_transitions_vm_to_running_and_updates_configuration(): void
    {
        $vm = $this->createVm([
            'status' => Running::class,
            'os_image' => $this->linuxImage->name,
            'cloud_init' => ['user-data' => '#old-cloud-config'],
        ]);
        $allocation = $this->assignIp($vm, '10.60.0.25');

        $this->driver->setInstanceStatus($vm, 'Unknown');
        $this->driver->setActionCallback('createInstance', function (VirtualMachine $createdVm): bool {
            $this->driver->setInstanceStatus($createdVm, 'Stopped');

            return true;
        });
        $this->driver->setActionCallback('startInstance', function (VirtualMachine $startedVm): bool {
            $this->driver->setInstanceStatus($startedVm, 'Running');

            return true;
        });

        $newImage = $this->otherLinuxImage->name;
        $newCloudInit = ['user-data' => '#new-cloud-config'];
        $vm->update(['cloud_init' => $newCloudInit]);

        $job = new ReinstallVmJob($vm->id, $newImage);
        $job->handle(app(HypervisorManager::class));

        $this->assertTrue($this->driver->wasInstanceDeleted($vm));

        $vm->refresh();
        $this->assertTrue($vm->status->equals(Running::class));
        $this->assertSame($newImage, $vm->os_image);
        $this->assertSame($newCloudInit, $vm->cloud_init);
        $this->assertSame(NetworkStatus::Observed, $vm->network_status);
        $this->assertSame('10.60.0.25', $vm->ipv4_address);

        $allocation->refresh();
        $this->assertSame(IpAllocationStatus::Allocated, $allocation->status);
        $this->assertSame($vm->id, $allocation->virtual_machine_id);
    }

    public function test_reinstall_vm_job_can_be_dispatched_sync(): void
    {
        $vm = $this->createVm([
            'status' => Stopped::class,
            'os_image' => $this->linuxImage->name,
        ]);
        $this->assignIp($vm, '10.60.0.30');

        $newImage = $this->otherLinuxImage->name;
        $newCloudInit = ['user-data' => '#sync-dispatched-config'];
        $vm->update(['cloud_init' => $newCloudInit]);

        ReinstallVmJob::dispatchSync($vm->id, $newImage);

        $this->assertTrue($this->driver->wasInstanceDeleted($vm));

        $vm->refresh();
        $this->assertTrue($vm->status->equals(Running::class));
        $this->assertSame($newImage, $vm->os_image);
        $this->assertSame($newCloudInit, $vm->cloud_init);
        $this->assertSame(NetworkStatus::Observed, $vm->network_status);
    }

    public function test_audit_log_records_reinstall_requested_with_image_context(): void
    {
        Queue::fake();

        $vm1 = $this->createVm(['os_image' => $this->linuxImage->name]);
        $this->clearRateLimit($this->tenant);

        // 1. Reinstall with explicitly provided image
        $this->actingAs($this->tenant)
            ->postJson("/api/v1/vms/{$vm1->id}/action", [
                'action' => 'reinstall',
                'os_image' => $this->otherLinuxImage->name,
            ])
            ->assertStatus(200);

        $contextWithImage = $this->assertAuditLogEntry(
            action: 'vm.reinstall.requested',
            outcome: 'success',
            tenantUserId: $this->tenant->id,
            subjectId: $vm1->id,
        );
        $this->assertSame($this->otherLinuxImage->name, $contextWithImage['os_image'] ?? null);

        // 2. Reinstall with no image specified keeps existing vm image in audit log
        $vm2 = $this->createVm(['os_image' => $this->linuxImage->name]);
        $this->clearRateLimit($this->tenant);

        $this->actingAs($this->tenant)
            ->postJson("/api/v1/vms/{$vm2->id}/action", [
                'action' => 'reinstall',
            ])
            ->assertStatus(200);

        $contextWithoutImage = $this->assertAuditLogEntry(
            action: 'vm.reinstall.requested',
            outcome: 'success',
            tenantUserId: $this->tenant->id,
            subjectId: $vm2->id,
        );
        $this->assertSame($this->linuxImage->name, $contextWithoutImage['os_image'] ?? null);
    }

    public function test_reinstall_polling_preserves_instance_across_multiple_releases_until_network_observed(): void
    {
        $vm = $this->createVm([
            'status' => Running::class,
            'os_image' => $this->linuxImage->name,
            'cloud_init' => ['user-data' => '#old-config'],
        ]);
        $allocation = $this->assignIp($vm, '10.60.0.35');

        $this->driver->setInstanceStatus($vm, 'Unknown');
        $this->driver->setActionCallback('createInstance', function (VirtualMachine $createdVm): bool {
            $this->driver->setInstanceStatus($createdVm, 'Stopped');

            return true;
        });
        $this->driver->setActionCallback('startInstance', function (VirtualMachine $startedVm): bool {
            $this->driver->setInstanceStatus($startedVm, 'Running');

            return true;
        });
        // First execution: VM boots without an observed IP yet
        $this->driver->setInstanceState($vm, [
            'status' => 'Running',
            'network' => [],
        ]);

        $newImage = $this->otherLinuxImage->name;
        $newCloudInit = ['user-data' => '#new-config'];
        $vm->update(['cloud_init' => $newCloudInit]);
        $manager = app(HypervisorManager::class);

        $job = new ReinstallVmJob($vm->id, $newImage);
        // Simulate Redis queue payload serialization before first execution
        $serializedJob = serialize($job);

        $job->handle($manager);

        $this->assertTrue($this->driver->wasInstanceDeleted($vm));
        $deleteCount = count(array_filter(
            $this->driver->deletedInstances,
            static fn (string $name): bool => $name === $vm->name
        ));
        $this->assertSame(1, $deleteCount);

        $vm->refresh();
        $this->assertTrue($vm->status->equals(Provisioning::class));
        $this->assertSame(NetworkStatus::Assigned, $vm->network_status);
        $this->assertSame($newImage, $vm->os_image);
        $this->assertSame($newCloudInit, $vm->cloud_init);
        $this->assertIsArray($vm->metadata);
        $this->assertTrue($vm->metadata['reinstall_in_progress'] ?? false);
        $this->assertNotNull($vm->network_wait_started_at);
        $initialWaitStartedAt = $vm->network_wait_started_at->getTimestamp();

        // Second execution (still no observed IP): unserialize original payload so $instanceDeleted === false
        $this->travel(15)->seconds();
        $secondPollJob = unserialize($serializedJob);
        $this->assertInstanceOf(ReinstallVmJob::class, $secondPollJob);
        $secondPollJob->handle($manager);

        $deleteCountAfterSecondPoll = count(array_filter(
            $this->driver->deletedInstances,
            static fn (string $name): bool => $name === $vm->name
        ));
        $this->assertSame(1, $deleteCountAfterSecondPoll);

        $vm->refresh();
        $this->assertTrue($vm->status->equals(Provisioning::class));
        $this->assertNotNull($vm->network_wait_started_at);
        $this->assertSame($initialWaitStartedAt, $vm->network_wait_started_at->getTimestamp());
        $this->assertIsArray($vm->metadata);
        $this->assertTrue($vm->metadata['reinstall_in_progress'] ?? false);

        // Third execution: hypervisor now reports the expected IPv4 address
        $this->driver->setInstanceState($vm, [
            'status' => 'Running',
            'network' => [
                'eth0' => [
                    'addresses' => [
                        [
                            'family' => 'inet',
                            'address' => '10.60.0.35',
                            'netmask' => '32',
                            'scope' => 'global',
                        ],
                    ],
                ],
            ],
        ]);

        $thirdPollJob = unserialize($serializedJob);
        $this->assertInstanceOf(ReinstallVmJob::class, $thirdPollJob);
        $thirdPollJob->handle($manager);

        $deleteCountAfterThirdPoll = count(array_filter(
            $this->driver->deletedInstances,
            static fn (string $name): bool => $name === $vm->name
        ));
        $this->assertSame(1, $deleteCountAfterThirdPoll);

        $vm->refresh();
        $this->assertTrue($vm->status->equals(Running::class));
        $this->assertSame(NetworkStatus::Observed, $vm->network_status);
        $this->assertIsArray($vm->metadata);
        $this->assertArrayNotHasKey('reinstall_in_progress', $vm->metadata);

        $allocation->refresh();
        $this->assertSame(IpAllocationStatus::Allocated, $allocation->status);
        $this->assertSame($vm->id, $allocation->virtual_machine_id);

        $this->travelBack();
    }

    public function test_reinstall_polling_completes_as_unverified_after_wait_limit(): void
    {
        config(['provisioning.network_wait_seconds' => 30]);

        $vm = $this->createVm(['status' => Running::class]);
        $allocation = $this->assignIp($vm, '10.60.0.36');

        $this->driver->setInstanceStatus($vm, 'Unknown');
        $this->driver->setActionCallback('createInstance', function (VirtualMachine $createdVm): bool {
            $this->driver->setInstanceStatus($createdVm, 'Stopped');

            return true;
        });
        $this->driver->setActionCallback('startInstance', function (VirtualMachine $startedVm): bool {
            $this->driver->setInstanceStatus($startedVm, 'Running');

            return true;
        });
        $this->driver->setInstanceState($vm, [
            'status' => 'Running',
            'network' => [],
        ]);

        $manager = app(HypervisorManager::class);
        $job = new ReinstallVmJob($vm->id);
        $serializedJob = serialize($job);

        $job->handle($manager);

        $this->travel(35)->seconds();
        $requeuedJob = unserialize($serializedJob);
        $this->assertInstanceOf(ReinstallVmJob::class, $requeuedJob);
        $requeuedJob->handle($manager);

        $deleteCount = count(array_filter(
            $this->driver->deletedInstances,
            static fn (string $name): bool => $name === $vm->name
        ));
        $this->assertSame(1, $deleteCount);

        $vm->refresh();
        $this->assertTrue($vm->status->equals(Running::class));
        $this->assertSame(NetworkStatus::Unverified, $vm->network_status);
        $this->assertIsArray($vm->metadata);
        $this->assertArrayNotHasKey('reinstall_in_progress', $vm->metadata);

        $this->travelBack();
    }

    public function test_reinstall_failure_cleans_up_reinstall_flag_and_preserves_ip(): void
    {
        $vm = $this->createVm(['status' => Running::class]);
        $allocation = $this->assignIp($vm, '10.60.0.37');

        $this->driver->setInstanceStatus($vm, 'Unknown');
        $this->driver->shouldFail['createInstance'] = true;

        $job = new ReinstallVmJob($vm->id);
        $job->handle(app(HypervisorManager::class));

        $vm->refresh();
        $this->assertTrue($vm->status->equals(Failed::class));
        $this->assertIsArray($vm->metadata);
        $this->assertArrayNotHasKey('reinstall_in_progress', $vm->metadata);
        $this->assertArrayHasKey('failure_reason', $vm->metadata);
        $this->assertArrayHasKey('failed_at', $vm->metadata);

        $allocation->refresh();
        $this->assertSame(IpAllocationStatus::Allocated, $allocation->status);
        $this->assertSame($vm->id, $allocation->virtual_machine_id);
        $this->assertSame('10.60.0.37', $vm->ipv4_address);
    }

    public function test_serialized_reinstall_job_payload_contains_vm_id_without_eloquent_model(): void
    {
        $vm = $this->createVm(['status' => Running::class]);

        $serialized = serialize(new ReinstallVmJob($vm->id));

        $this->assertStringContainsString('vmId', $serialized);
        $this->assertStringNotContainsString('VirtualMachine', $serialized);
    }

    public function test_reinstall_handle_returns_cleanly_when_vm_does_not_exist(): void
    {
        /** @var list<MessageLogged> $loggedEvents */
        $loggedEvents = [];
        Log::listen(function (MessageLogged $event) use (&$loggedEvents): void {
            $loggedEvents[] = $event;
        });

        (new ReinstallVmJob(999999))->handle(app(HypervisorManager::class));

        $this->assertNotEmpty($loggedEvents);
        $this->assertTrue(
            collect($loggedEvents)->contains(
                static fn (MessageLogged $event): bool => $event->level === 'info'
                    && str_contains($event->message, 'Skipping ReinstallVmJob for missing VM #999999')
            )
        );
    }

    public function test_reinstall_failed_handler_sanitizes_exception_message(): void
    {
        $vm = $this->createVm(['status' => Running::class]);

        /** @var list<MessageLogged> $loggedEvents */
        $loggedEvents = [];
        Log::listen(function (MessageLogged $event) use (&$loggedEvents): void {
            $loggedEvents[] = $event;
        });

        $job = new ReinstallVmJob($vm->id);
        $job->failed(new RuntimeException('SensitiveSecretInReinstall_98765'));

        $freshVm = $vm->fresh();
        $this->assertNotNull($freshVm);
        $this->assertTrue($freshVm->status->equals(Failed::class));
        $this->assertStringNotContainsString(
            'SensitiveSecretInReinstall_98765',
            (string) json_encode($freshVm->metadata),
        );

        $this->assertTrue(
            collect($loggedEvents)->contains(
                static fn (MessageLogged $event): bool => $event->level === 'error'
                    && str_contains($event->message, 'code=reinstall_job_failed')
                    && str_contains($event->message, 'exception=RuntimeException')
                    && ! array_key_exists('exception', $event->context)
            )
        );

        foreach ($loggedEvents as $event) {
            $this->assertStringNotContainsString('SensitiveSecretInReinstall_98765', $event->message);
            $this->assertStringNotContainsString(
                'SensitiveSecretInReinstall_98765',
                (string) json_encode($event->context),
            );
        }
    }

    public function test_reinstall_generate_password_mode_returns_no_store_creates_provision_and_redacts_replay(): void
    {
        Queue::fake([ReinstallVmJob::class]);

        $vm = $this->createVm([
            'access_method' => AccessMethod::Exec,
            'access_status' => AccessStatus::Failed,
            'access_progress' => ['password' => false, 'keys' => true],
            'access_error' => 'agent_unavailable',
            'access_applied_at' => now()->subHour(),
            'credential_revision' => 2,
        ]);
        $this->assignIp($vm, '10.60.0.41');

        $response = $this->actingAs($this->tenant)
            ->withHeader('Idempotency-Key', 'p71-reinstall-gen-001')
            ->postJson("/api/v1/vms/{$vm->id}/action", [
                'action' => 'reinstall',
                'os_image' => $this->otherLinuxImage->name,
                'password_mode' => 'generate',
            ]);

        $response->assertStatus(200)
            ->assertJsonPath('virtual_machine.status', 'provisioning')
            ->assertJsonPath('virtual_machine.access_method', AccessMethod::Exec->value)
            ->assertJsonPath('virtual_machine.access_status', AccessStatus::Pending->value)
            ->assertJsonPath('virtual_machine.default_user', 'debian')
            ->assertJsonPath('virtual_machine.credential_revision', 3);

        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));

        $generatedPassword = $response->json('generated_password');
        $this->assertIsString($generatedPassword);
        $this->assertSame(20, strlen($generatedPassword));

        $vm->refresh();
        $this->assertSame(3, $vm->credential_revision);
        $this->assertSame(AccessStatus::Pending, $vm->access_status);
        $this->assertNull($vm->access_progress);
        $this->assertNull($vm->access_error);
        $this->assertNull($vm->access_applied_at);
        $this->assertSame('debian', $vm->default_user);

        /** @var AccessProvision $provision */
        $provision = AccessProvision::query()
            ->where('vm_id', $vm->id)
            ->where('credential_revision', 3)
            ->firstOrFail();
        $this->assertNotNull($provision->hashed_password);
        $this->assertTrue(app(GuestPasswordHasher::class)->verify($generatedPassword, (string) $provision->hashed_password));

        $replay = $this->actingAs($this->tenant)
            ->withHeader('Idempotency-Key', 'p71-reinstall-gen-001')
            ->postJson("/api/v1/vms/{$vm->id}/action", [
                'action' => 'reinstall',
                'os_image' => $this->otherLinuxImage->name,
                'password_mode' => 'generate',
            ]);

        $replay->assertStatus(200)
            ->assertHeader('X-Idempotent-Replay', 'true');
        $this->assertNull($replay->json('generated_password'));
        $this->assertTrue((bool) $replay->json('password_already_revealed'));

        $this->harness->assertNoSecretLeaks([$generatedPassword, (string) $provision->hashed_password]);
    }

    public function test_reinstall_with_ssh_keys_and_password_mode_none_syncs_keys_and_skips_access_provision(): void
    {
        Queue::fake([ReinstallVmJob::class]);

        $oldKey = SshKey::factory()->create(['user_id' => $this->tenant->id]);
        $newKey = SshKey::factory()->create(['user_id' => $this->tenant->id]);

        $vm = $this->createVm([
            'credential_revision' => 1,
        ]);
        $vm->sshKeys()->sync([$oldKey->id]);

        $invalidNone = $this->actingAs($this->tenant)
            ->postJson("/api/v1/vms/{$vm->id}/action", [
                'action' => 'reinstall',
                'password_mode' => 'none',
                'ssh_key_ids' => [],
            ]);
        $invalidNone->assertStatus(422)->assertJsonValidationErrors(['password_mode']);

        $response = $this->actingAs($this->tenant)
            ->postJson("/api/v1/vms/{$vm->id}/action", [
                'action' => 'reinstall',
                'password_mode' => 'none',
                'ssh_key_ids' => [$newKey->id],
            ]);

        $response->assertStatus(200)
            ->assertJsonPath('virtual_machine.access_status', AccessStatus::Pending->value)
            ->assertJsonPath('virtual_machine.credential_revision', 2)
            ->assertJsonCount(1, 'virtual_machine.ssh_keys')
            ->assertJsonPath('virtual_machine.ssh_keys.0.id', $newKey->id);

        $this->assertNull($response->json('generated_password'));
        $this->assertDatabaseMissing('ssh_key_vm', [
            'virtual_machine_id' => $vm->id,
            'ssh_key_id' => $oldKey->id,
        ]);
        $this->assertDatabaseHas('ssh_key_vm', [
            'virtual_machine_id' => $vm->id,
            'ssh_key_id' => $newKey->id,
        ]);
        $this->assertSame(0, AccessProvision::query()->where('vm_id', $vm->id)->count());
    }

    public function test_admin_reinstall_validates_ssh_key_ids_against_vm_owner(): void
    {
        Queue::fake([ReinstallVmJob::class]);

        $ownerKey = SshKey::factory()->create(['user_id' => $this->tenant->id]);
        $adminKey = SshKey::factory()->create(['user_id' => $this->admin->id]);
        $vm = $this->createVm();

        $foreignKeyResponse = $this->actingAs($this->admin)
            ->postJson("/api/v1/vms/{$vm->id}/action", [
                'action' => 'reinstall',
                'password_mode' => 'none',
                'ssh_key_ids' => [$adminKey->id],
            ]);
        $foreignKeyResponse->assertStatus(422)->assertJsonValidationErrors(['ssh_key_ids.0']);

        $ownerKeyResponse = $this->actingAs($this->admin)
            ->postJson("/api/v1/vms/{$vm->id}/action", [
                'action' => 'reinstall',
                'password_mode' => 'none',
                'ssh_key_ids' => [$ownerKey->id],
            ]);
        $ownerKeyResponse->assertStatus(200)
            ->assertJsonPath('virtual_machine.ssh_keys.0.id', $ownerKey->id);
    }

    public function test_reinstall_job_payload_excludes_cloud_init_and_dispatches_access_provision_job_on_completion(): void
    {
        Queue::fake([ReinstallVmJob::class, AccessProvisionJob::class]);
        SystemSetting::updateOrCreate(['key' => 'allow_tenant_cloud_init'], ['value' => true]);

        $vm = $this->createVm(['credential_revision' => 1]);
        $this->assignIp($vm, '10.60.0.42');

        $userDataMarker = "#cloud-config\nhostname: p71-secret-check";

        $response = $this->actingAs($this->tenant)
            ->postJson("/api/v1/vms/{$vm->id}/action", [
                'action' => 'reinstall',
                'os_image' => $this->otherLinuxImage->name,
                'password_mode' => 'generate',
                'cloud_init' => [
                    'user-data' => $userDataMarker,
                ],
            ]);

        $response->assertStatus(200);
        $generatedPassword = $response->json('generated_password');
        $this->assertIsString($generatedPassword);

        $vm->refresh();
        $this->assertSame(['user-data' => $userDataMarker], $vm->cloud_init);
        $this->assertSame(2, $vm->credential_revision);

        /** @var AccessProvision $provision */
        $provision = AccessProvision::query()
            ->where('vm_id', $vm->id)
            ->where('credential_revision', 2)
            ->firstOrFail();

        Queue::assertPushed(ReinstallVmJob::class, function (ReinstallVmJob $job) use ($vm, $userDataMarker, $generatedPassword, $provision): bool {
            $serialized = serialize($job);

            return $job->vmId === $vm->id
                && $job->osImage === $this->otherLinuxImage->name
                && ! str_contains($serialized, 'cloudInit')
                && ! str_contains($serialized, $userDataMarker)
                && ! str_contains($serialized, $generatedPassword)
                && ! str_contains($serialized, (string) $provision->hashed_password);
        });

        $this->driver->setInstanceStatus($vm, 'Unknown');
        $this->driver->setActionCallback('createInstance', function (VirtualMachine $createdVm): bool {
            $this->driver->setInstanceStatus($createdVm, 'Stopped');

            return true;
        });
        $this->driver->setActionCallback('startInstance', function (VirtualMachine $startedVm): bool {
            $this->driver->setInstanceStatus($startedVm, 'Running');

            return true;
        });
        $this->driver->setInstanceState($vm, [
            'status' => 'Running',
            'network' => [
                'eth0' => [
                    'addresses' => [
                        [
                            'family' => 'inet',
                            'address' => '10.60.0.42',
                            'netmask' => '32',
                            'scope' => 'global',
                        ],
                    ],
                ],
            ],
        ]);

        $job = new ReinstallVmJob($vm->id, $this->otherLinuxImage->name);
        $job->handle(app(HypervisorManager::class));

        $vm->refresh();
        $this->assertTrue($vm->status->equals(Running::class));
        $this->assertSame(AccessStatus::Pending, $vm->access_status);

        Queue::assertPushed(AccessProvisionJob::class, function (AccessProvisionJob $accessJob) use ($vm, $provision): bool {
            return $accessJob->vmId === $vm->id
                && $accessJob->accessProvisionId === $provision->id
                && $accessJob->credentialRevision === 2;
        });

        $this->harness->assertNoSecretLeaks([$generatedPassword, (string) $provision->hashed_password]);
    }

    public function test_reinstall_cloud_init_access_conflict_returns_422_before_mutating_state(): void
    {
        Queue::fake([ReinstallVmJob::class]);
        SystemSetting::updateOrCreate(['key' => 'allow_tenant_cloud_init'], ['value' => true]);

        $fallbackImage = Image::firstOrCreate(
            ['name' => 'ubuntu/24.04-fallback-reinstall'],
            [
                'source' => 'https://images.linuxcontainers.org',
                'protocol' => 'simplestreams',
                'os_type' => 'linux',
                'enabled' => true,
            ],
        );
        $fallbackImage->hosts()->syncWithoutDetaching([$this->host->id]);

        ImageTypeProfile::updateOrCreate(
            ['image_id' => $fallbackImage->id, 'instance_type' => 'virtual-machine'],
            [
                'has_cloud_init' => true,
                'has_agent' => false,
                'ssh_server' => SshServerMode::Present,
                'default_user' => 'ubuntu',
                'capabilities_source' => CapabilitiesSource::Declared,
            ],
        );

        $sshKey = SshKey::factory()->create(['user_id' => $this->tenant->id]);
        $vm = $this->createVm([
            'status' => Running::class,
            'os_image' => $this->linuxImage->name,
            'access_method' => AccessMethod::Exec,
            'access_status' => AccessStatus::Applied,
            'credential_revision' => 3,
            'cloud_init' => ['user-data' => "#cloud-config\nhostname: original\n"],
        ]);

        $response = $this->actingAs($this->tenant)
            ->postJson("/api/v1/vms/{$vm->id}/action", [
                'action' => 'reinstall',
                'os_image' => $fallbackImage->name,
                'password_mode' => 'generate',
                'ssh_key_ids' => [$sshKey->id],
                'cloud_init' => [
                    'user-data' => "#cloud-config\nssh_pwauth: false\n",
                ],
            ]);

        $response->assertStatus(422)
            ->assertJsonPath('code', 'ACCESS_CONFLICT');

        Queue::assertNotPushed(ReinstallVmJob::class);

        $vm->refresh();
        $this->assertTrue($vm->status->equals(Running::class));
        $this->assertSame(AccessMethod::Exec, $vm->access_method);
        $this->assertSame(AccessStatus::Applied, $vm->access_status);
        $this->assertSame(3, $vm->credential_revision);
        $this->assertSame(['user-data' => "#cloud-config\nhostname: original\n"], $vm->cloud_init);
        $this->assertDatabaseMissing('ssh_key_vm', [
            'virtual_machine_id' => $vm->id,
            'ssh_key_id' => $sshKey->id,
        ]);
        $this->assertSame(0, AccessProvision::query()->where('vm_id', $vm->id)->count());
    }

    public function test_reinstall_custom_password_has_no_secret_leaks_and_creates_verified_provision(): void
    {
        Queue::fake([ReinstallVmJob::class]);

        $customSecret = 'ReinstallCustomSecret!#91aZ';
        $vm = $this->createVm(['credential_revision' => 1]);
        $this->assignIp($vm, '10.60.0.43');

        $response = $this->actingAs($this->tenant)
            ->withHeader('Idempotency-Key', 'p71-reinstall-custom-001')
            ->postJson("/api/v1/vms/{$vm->id}/action", [
                'action' => 'reinstall',
                'password_mode' => 'custom',
                'password' => $customSecret,
            ]);

        $response->assertStatus(200)
            ->assertJsonPath('virtual_machine.credential_revision', 2)
            ->assertJsonPath('virtual_machine.access_status', AccessStatus::Pending->value);
        $this->assertNull($response->json('generated_password'));

        /** @var AccessProvision $provision */
        $provision = AccessProvision::query()
            ->where('vm_id', $vm->id)
            ->where('credential_revision', 2)
            ->firstOrFail();
        $this->assertTrue(app(GuestPasswordHasher::class)->verify($customSecret, (string) $provision->hashed_password));

        $replay = $this->actingAs($this->tenant)
            ->withHeader('Idempotency-Key', 'p71-reinstall-custom-001')
            ->postJson("/api/v1/vms/{$vm->id}/action", [
                'action' => 'reinstall',
                'password_mode' => 'custom',
                'password' => $customSecret,
            ]);

        $replay->assertStatus(200)
            ->assertHeader('X-Idempotent-Replay', 'true');

        $this->harness->assertNoSecretLeaks([$customSecret, (string) $provision->hashed_password]);
    }

    public function test_ssh_password_auth_derivation_matrix_on_reinstall(): void
    {
        $sshKey = SshKey::factory()->create(['user_id' => $this->tenant->id]);
        $absentImage = Image::create([
            'name' => 'alpine/3.20-no-ssh-reinstall',
            'source' => 'https://images.linuxcontainers.org',
            'protocol' => 'simplestreams',
            'os_type' => 'linux',
            'enabled' => true,
        ]);
        $absentImage->hosts()->syncWithoutDetaching([$this->host->id]);
        ImageTypeProfile::factory()->forVirtualMachine(hasAgent: true, hasCloudInit: false)->create([
            'image_id' => $absentImage->id,
            'ssh_server' => SshServerMode::Absent,
            'default_user' => 'root',
            'capabilities_source' => CapabilitiesSource::Declared,
        ]);

        // 1. Password + no keys + ssh_server != absent -> true
        $vm = $this->createVm(['status' => Stopped::class]);
        $r1 = $this->actingAs($this->tenant)->postJson("/api/v1/vms/{$vm->id}/action", [
            'action' => 'reinstall',
            'password_mode' => 'generate',
        ])->assertStatus(200);
        $r1->assertJsonPath('virtual_machine.ssh_password_auth', true);
        $vm->refresh();
        $this->assertTrue($vm->guest_password_set);
        $this->assertTrue($vm->ssh_password_auth);

        // 2. Password + keys -> false
        $vm2 = $this->createVm(['status' => Stopped::class]);
        $r2 = $this->actingAs($this->tenant)->postJson("/api/v1/vms/{$vm2->id}/action", [
            'action' => 'reinstall',
            'password_mode' => 'generate',
            'ssh_key_ids' => [$sshKey->id],
        ])->assertStatus(200);
        $r2->assertJsonPath('virtual_machine.ssh_password_auth', false);
        $vm2->refresh();
        $this->assertTrue($vm2->guest_password_set);
        $this->assertFalse($vm2->ssh_password_auth);

        // 3. No password + keys -> false
        $vm3 = $this->createVm(['status' => Stopped::class]);
        $r3 = $this->actingAs($this->tenant)->postJson("/api/v1/vms/{$vm3->id}/action", [
            'action' => 'reinstall',
            'password_mode' => 'none',
            'ssh_key_ids' => [$sshKey->id],
        ])->assertStatus(200);
        $r3->assertJsonPath('virtual_machine.ssh_password_auth', false);
        $vm3->refresh();
        $this->assertFalse($vm3->guest_password_set);
        $this->assertFalse($vm3->ssh_password_auth);

        // 4. Password + no keys + ssh_server == absent -> false
        $vm4 = $this->createVm(['status' => Stopped::class]);
        $r4 = $this->actingAs($this->tenant)->postJson("/api/v1/vms/{$vm4->id}/action", [
            'action' => 'reinstall',
            'os_image' => $absentImage->name,
            'password_mode' => 'generate',
        ])->assertStatus(200);
        $r4->assertJsonPath('virtual_machine.ssh_password_auth', false);
        $vm4->refresh();
        $this->assertTrue($vm4->guest_password_set);
        $this->assertFalse($vm4->ssh_password_auth);
    }

    public function test_delayed_cloud_init_reinstall_extends_ttl_and_keeps_password(): void
    {
        $hash = '$6$rounds=5000$reinstallttlsalt$DelayedReinstallHash12345';
        $vm = $this->createVm([
            'status' => Provisioning::class,
            'access_method' => AccessMethod::CloudInit,
            'access_status' => AccessStatus::Pending,
            'default_user' => 'ubuntu',
            'credential_revision' => 2,
            'guest_password_set' => true,
            'ssh_password_auth' => true,
        ]);
        $allocation = $this->assignIp($vm, '10.60.0.88');
        $allocation->update(['mac_address' => '02:54:cb:00:60:88']);
        $this->driver->setInstanceStatus($vm, 'Unknown');

        AccessProvision::query()->create([
            'vm_id' => $vm->id,
            'credential_revision' => 2,
            'hashed_password' => $hash,
            'expires_at' => now()->subMinute(),
        ]);

        $capturedSpec = null;
        $this->driver->setActionCallback('createInstance', function (VirtualMachine $createdVm) use ($allocation, &$capturedSpec): bool {
            $capturedSpec = app(InstanceSpecBuilder::class)->build($createdVm, $allocation, 'default');
            $this->driver->setInstanceStatus($createdVm, 'Stopped');

            return true;
        });

        (new ReinstallVmJob($vm->id))->handle(app(HypervisorManager::class));

        $this->assertIsArray($capturedSpec);
        $config = $capturedSpec['config'] ?? null;
        $this->assertIsArray($config);
        $userData = $config['cloud-init.user-data'] ?? null;
        $this->assertIsString($userData);
        $this->assertStringContainsString($hash, $userData);
    }

    public function test_cloud_init_reinstall_fails_early_when_material_missing_and_creates_no_instance(): void
    {
        $vm = $this->createVm([
            'status' => Provisioning::class,
            'access_method' => AccessMethod::CloudInit,
            'access_status' => AccessStatus::Pending,
            'default_user' => 'ubuntu',
            'credential_revision' => 2,
            'guest_password_set' => true,
            'ssh_password_auth' => true,
        ]);
        $this->assignIp($vm, '10.60.0.89');
        $this->driver->setInstanceStatus($vm, 'Unknown');

        AccessProvision::query()->create([
            'vm_id' => $vm->id,
            'credential_revision' => 2,
            'hashed_password' => null,
            'expires_at' => now()->subMinute(),
        ]);

        (new ReinstallVmJob($vm->id))->handle(app(HypervisorManager::class));

        $vm->refresh();
        $this->assertTrue($vm->status->equals(Failed::class));
        $this->assertSame(AccessStatus::Failed, $vm->access_status);
        $this->assertSame('ACCESS_MATERIAL_EXPIRED', $vm->access_error);
        $this->assertSame('Unknown', $this->driver->getInstanceStatus($vm));
    }

    public function test_reinstall_fails_when_delete_instance_returns_false_without_mutating_state(): void
    {
        $vm = $this->createVm([
            'status' => Running::class,
            'os_image' => $this->linuxImage->name,
        ]);
        $allocation = $this->assignIp($vm, '10.60.0.90');
        $this->driver->setInstanceStatus($vm, 'Running');
        $this->driver->shouldFail['deleteInstance'] = true;

        $createCalled = false;
        $this->driver->setActionCallback('createInstance', function () use (&$createCalled): bool {
            $createCalled = true;

            return true;
        });

        (new ReinstallVmJob($vm->id, $this->otherLinuxImage->name))->handle(app(HypervisorManager::class));

        $vm->refresh();
        $allocation->refresh();

        $this->assertTrue($vm->status->equals(Failed::class));
        $this->assertSame($this->linuxImage->name, $vm->os_image);
        $this->assertArrayNotHasKey('reinstall_in_progress', $vm->metadata ?? []);
        $this->assertSame(
            'Hypervisor rejected instance deletion during reinstall.',
            $vm->metadata['failure_reason'] ?? null,
        );
        $this->assertSame(IpAllocationStatus::Allocated, $allocation->status);
        $this->assertSame($vm->id, $allocation->virtual_machine_id);
        $this->assertFalse($createCalled);
        $this->assertSame('Running', $this->driver->getInstanceStatus($vm));
    }

    public function test_reinstall_retries_when_delete_instance_returns_false_with_transient_error(): void
    {
        $vm = $this->createVm([
            'status' => Running::class,
            'os_image' => $this->linuxImage->name,
        ]);
        $this->assignIp($vm, '10.60.0.91');

        /** @var AbstractIncusLxdDriver&Mockery\MockInterface $mockDriver */
        $mockDriver = Mockery::mock(AbstractIncusLxdDriver::class);
        $mockDriver->shouldReceive('deleteInstance')->once()->with(Mockery::on(fn (VirtualMachine $arg): bool => $arg->id === $vm->id))->andReturn(false);
        $mockDriver->shouldReceive('getLastError')->once()->andReturn('503 Service Unavailable');
        $mockDriver->shouldNotReceive('createInstance');

        HypervisorManager::fake($mockDriver);

        try {
            (new ReinstallVmJob($vm->id, $this->otherLinuxImage->name))->handle(app(HypervisorManager::class));
            $this->fail('Expected transient RuntimeException to be thrown for retry.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('503 Service Unavailable', $e->getMessage());
        }

        $vm->refresh();
        $this->assertTrue($vm->status->equals(Running::class));
        $this->assertSame($this->linuxImage->name, $vm->os_image);
        $this->assertArrayNotHasKey('reinstall_in_progress', $vm->metadata ?? []);
    }

    public function test_reinstall_fails_with_driver_reason_when_delete_instance_returns_false_with_permanent_error(): void
    {
        $vm = $this->createVm([
            'status' => Running::class,
            'os_image' => $this->linuxImage->name,
        ]);
        $this->assignIp($vm, '10.60.0.92');

        /** @var AbstractIncusLxdDriver&Mockery\MockInterface $mockDriver */
        $mockDriver = Mockery::mock(AbstractIncusLxdDriver::class);
        $mockDriver->shouldReceive('deleteInstance')->once()->with(Mockery::on(fn (VirtualMachine $arg): bool => $arg->id === $vm->id))->andReturn(false);
        $mockDriver->shouldReceive('getLastError')->once()->andReturn('Permission denied');
        $mockDriver->shouldNotReceive('createInstance');

        HypervisorManager::fake($mockDriver);

        (new ReinstallVmJob($vm->id, $this->otherLinuxImage->name))->handle(app(HypervisorManager::class));

        $vm->refresh();
        $this->assertTrue($vm->status->equals(Failed::class));
        $this->assertSame($this->linuxImage->name, $vm->os_image);
        $this->assertArrayNotHasKey('reinstall_in_progress', $vm->metadata ?? []);
        $this->assertSame(
            'Hypervisor rejected instance deletion during reinstall: Permission denied',
            $vm->metadata['failure_reason'] ?? null,
        );
    }

    public function test_reinstall_fails_when_delete_instance_throws_non_transient_exception(): void
    {
        $vm = $this->createVm([
            'status' => Running::class,
            'os_image' => $this->linuxImage->name,
        ]);
        $this->assignIp($vm, '10.60.0.93');

        /** @var HypervisorDriverInterface&Mockery\MockInterface $mockDriver */
        $mockDriver = Mockery::mock(HypervisorDriverInterface::class);
        $mockDriver->shouldReceive('deleteInstance')
            ->once()
            ->with(Mockery::on(fn (VirtualMachine $arg): bool => $arg->id === $vm->id))
            ->andThrow(new RuntimeException('Delete rejected by policy'));
        $mockDriver->shouldNotReceive('createInstance');

        HypervisorManager::fake($mockDriver);

        (new ReinstallVmJob($vm->id, $this->otherLinuxImage->name))->handle(app(HypervisorManager::class));

        $vm->refresh();
        $this->assertTrue($vm->status->equals(Failed::class));
        $this->assertSame($this->linuxImage->name, $vm->os_image);
        $this->assertArrayNotHasKey('reinstall_in_progress', $vm->metadata ?? []);
        $this->assertSame('Delete rejected by policy', $vm->metadata['failure_reason'] ?? null);
    }

    public function test_reinstall_retries_when_delete_instance_throws_transient_exception(): void
    {
        $vm = $this->createVm([
            'status' => Running::class,
            'os_image' => $this->linuxImage->name,
        ]);
        $this->assignIp($vm, '10.60.0.94');

        /** @var HypervisorDriverInterface&Mockery\MockInterface $mockDriver */
        $mockDriver = Mockery::mock(HypervisorDriverInterface::class);
        $mockDriver->shouldReceive('deleteInstance')
            ->once()
            ->with(Mockery::on(fn (VirtualMachine $arg): bool => $arg->id === $vm->id))
            ->andThrow(new RuntimeException('Connection timed out'));
        $mockDriver->shouldNotReceive('createInstance');

        HypervisorManager::fake($mockDriver);

        try {
            (new ReinstallVmJob($vm->id, $this->otherLinuxImage->name))->handle(app(HypervisorManager::class));
            $this->fail('Expected transient RuntimeException to be thrown for retry.');
        } catch (RuntimeException $e) {
            $this->assertSame('Connection timed out', $e->getMessage());
        }

        $vm->refresh();
        $this->assertTrue($vm->status->equals(Running::class));
        $this->assertSame($this->linuxImage->name, $vm->os_image);
        $this->assertArrayNotHasKey('reinstall_in_progress', $vm->metadata ?? []);
    }
}
