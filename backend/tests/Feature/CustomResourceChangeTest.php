<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\ApplyVpsPlanChangeJob;
use App\Models\Host;
use App\Models\SystemSetting;
use App\Models\User;
use App\Models\UserQuota;
use App\Models\VirtualMachine;
use App\Models\VpsPlanChange;
use App\Services\Hypervisor\Drivers\FakeHypervisorDriver;
use App\Services\Hypervisor\HypervisorManager;
use App\Services\Vps\VpsPlanChangeService;
use App\States\Vm\Running;
use App\States\VpsPlanChange\Completed;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

final class CustomResourceChangeTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $customer;

    private Host $host;

    private FakeHypervisorDriver $driver;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'app.allow_fake_driver' => true,
            'provisioning.host_cpu_reserve_cores' => 0,
            'provisioning.host_ram_reserve_mb' => 0,
            'provisioning.host_disk_reserve_gb' => 0,
        ]);

        $this->driver = new FakeHypervisorDriver;
        HypervisorManager::fake($this->driver);

        $perm = Permission::firstOrCreate(['name' => 'vps.plan_change.request', 'guard_name' => 'web']);
        $adminRole = Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        $customerRole = Role::firstOrCreate(['name' => 'customer', 'guard_name' => 'web']);
        $adminRole->givePermissionTo($perm);
        $customerRole->givePermissionTo($perm);

        $this->admin = User::factory()->create(['status' => 'active']);
        $this->admin->assignRole($adminRole);

        $this->customer = User::factory()->create(['status' => 'active']);
        $this->customer->assignRole($customerRole);

        UserQuota::create([
            'user_id' => $this->customer->id,
            'max_vms' => 10,
            'max_cpu_cores' => 8,
            'max_ram_mb' => 8192,
            'max_storage_gb' => 100,
            'max_ips' => 10,
        ]);

        $this->host = Host::factory()->create([
            'driver' => 'fake',
            'status' => 'ok',
            'is_active' => true,
            'total_cpu_cores' => 16,
            'total_ram_mb' => 32768,
            'capacity_source' => 'discovered',
            'capacity_synced_at' => now(),
        ]);
    }

    protected function tearDown(): void
    {
        HypervisorManager::resetFake();

        parent::tearDown();
    }

    public function test_custom_to_custom_preview_submit_and_apply_keep_vps_plan_version_id_null(): void
    {
        Queue::fake([ApplyVpsPlanChangeJob::class]);
        SystemSetting::updateOrCreate(['key' => 'allow_tenant_custom_resources'], ['value' => true]);

        $vm = VirtualMachine::factory()->create([
            'user_id' => $this->customer->id,
            'host_id' => $this->host->id,
            'vps_plan_version_id' => null,
            'instance_type' => 'container',
            'status' => Running::class,
            'cpu_cores' => 2,
            'ram_mb' => 2048,
            'disk_gb' => 20,
        ]);

        $preview = $this->actingAs($this->customer)
            ->postJson("/api/v1/vms/{$vm->id}/plan-change/preview", [
                'custom_resources' => [
                    'cpu_cores' => 4,
                    'ram_mb' => 4096,
                    'disk_gb' => 30,
                ],
            ])
            ->assertOk();

        $preview->assertJsonPath('data.can_submit', true)
            ->assertJsonPath('data.to.vps_plan_id', null)
            ->assertJsonPath('data.to.vps_plan_version_id', null)
            ->assertJsonPath('data.to.cpu_cores', 4)
            ->assertJsonPath('data.to.ram_mb', 4096)
            ->assertJsonPath('data.to.disk_gb', 30)
            ->assertJsonPath('data.changes.cpu', 'increase')
            ->assertJsonPath('data.changes.ram', 'increase')
            ->assertJsonPath('data.changes.disk', 'increase');

        $store = $this->actingAs($this->customer)
            ->postJson("/api/v1/vms/{$vm->id}/plan-change", [
                'custom_resources' => [
                    'cpu_cores' => 4,
                    'ram_mb' => 4096,
                    'disk_gb' => 30,
                ],
            ])
            ->assertStatus(202);

        $store->assertJsonPath('data.from_version_id', null)
            ->assertJsonPath('data.to_version_id', null)
            ->assertJsonPath('data.to', null)
            ->assertJsonPath('data.new_resources.cpu_cores', 4);

        $publicId = $store->json('data.public_id');
        /** @var VpsPlanChange $change */
        $change = VpsPlanChange::query()->where('public_id', $publicId)->firstOrFail();

        $service = app(VpsPlanChangeService::class);
        $manager = app(HypervisorManager::class);
        (new ApplyVpsPlanChangeJob($change->id, $vm->id))->handle($service, $manager);

        $freshChange = $change->fresh();
        $freshVm = $vm->fresh();
        $this->assertInstanceOf(Completed::class, $freshChange?->status);
        $this->assertNull($freshVm?->vps_plan_version_id);
        $this->assertSame(4, $freshVm?->cpu_cores);
        $this->assertSame(4096, $freshVm?->ram_mb);
        $this->assertSame(30, $freshVm?->disk_gb);

        // History and admin endpoints handle to_version_id = null cleanly
        $this->actingAs($this->customer)
            ->getJson("/api/v1/vms/{$vm->id}/plan-changes")
            ->assertOk()
            ->assertJsonPath('data.0.to_version_id', null);

        $this->actingAs($this->admin)
            ->getJson('/api/v1/admin/vps/plan-changes')
            ->assertOk()
            ->assertJsonPath('data.0.to_version_id', null);
    }

    public function test_custom_resize_enforces_setting_disk_shrink_no_change_and_quota(): void
    {
        Queue::fake([ApplyVpsPlanChangeJob::class]);

        $vm = VirtualMachine::factory()->create([
            'user_id' => $this->customer->id,
            'host_id' => $this->host->id,
            'vps_plan_version_id' => null,
            'instance_type' => 'container',
            'status' => Running::class,
            'cpu_cores' => 2,
            'ram_mb' => 2048,
            'disk_gb' => 20,
        ]);

        // Tenant blocked when setting is off -> CUSTOM_RESOURCES_NOT_ALLOWED
        $this->actingAs($this->customer)
            ->postJson("/api/v1/vms/{$vm->id}/plan-change/preview", [
                'custom_resources' => ['cpu_cores' => 4, 'ram_mb' => 4096, 'disk_gb' => 20],
            ])
            ->assertOk()
            ->assertJsonPath('data.can_submit', false)
            ->assertJsonPath('data.blocking_reasons.0.code', 'CUSTOM_RESOURCES_NOT_ALLOWED');

        // Admin is still allowed even when tenant setting is off
        $this->actingAs($this->admin)
            ->postJson("/api/v1/vms/{$vm->id}/plan-change/preview", [
                'custom_resources' => ['cpu_cores' => 4, 'ram_mb' => 4096, 'disk_gb' => 20],
            ])
            ->assertOk()
            ->assertJsonPath('data.can_submit', true);

        SystemSetting::updateOrCreate(['key' => 'allow_tenant_custom_resources'], ['value' => true]);

        // Disk shrink blocked
        $this->actingAs($this->customer)
            ->postJson("/api/v1/vms/{$vm->id}/plan-change/preview", [
                'custom_resources' => ['cpu_cores' => 2, 'ram_mb' => 2048, 'disk_gb' => 10],
            ])
            ->assertOk()
            ->assertJsonPath('data.can_submit', false)
            ->assertJsonPath('data.blocking_reasons.0.code', 'DISK_SHRINK_NOT_SUPPORTED');

        // No change blocked
        $this->actingAs($this->customer)
            ->postJson("/api/v1/vms/{$vm->id}/plan-change/preview", [
                'custom_resources' => ['cpu_cores' => 2, 'ram_mb' => 2048, 'disk_gb' => 20],
            ])
            ->assertOk()
            ->assertJsonPath('data.can_submit', false)
            ->assertJsonPath('data.blocking_reasons.0.code', 'NO_CHANGE');

        // Quota exceeded (customer max_cpu_cores = 8)
        $this->actingAs($this->customer)
            ->postJson("/api/v1/vms/{$vm->id}/plan-change/preview", [
                'custom_resources' => ['cpu_cores' => 12, 'ram_mb' => 4096, 'disk_gb' => 20],
            ])
            ->assertOk()
            ->assertJsonPath('data.can_submit', false)
            ->assertJsonPath('data.blocking_reasons.0.code', 'QUOTA_EXCEEDED');
    }
}
