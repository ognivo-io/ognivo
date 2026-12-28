<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Actions\Vm\RequestExternalVmPlanChangeAction;
use App\Models\Host;
use App\Models\User;
use App\Models\UserQuota;
use App\Models\VirtualMachine;
use App\Models\VpsPlan;
use App\Models\VpsPlanVersion;
use App\Services\Hypervisor\Drivers\FakeHypervisorDriver;
use App\Services\Hypervisor\HypervisorManager;
use App\States\Vm\Running;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

final class PlanChangeModeIsolationTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $customer;

    private Host $host;

    private VpsPlan $planA;

    private VpsPlanVersion $planAV1;

    private VpsPlan $planB;

    private VpsPlanVersion $planBV1;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.allow_fake_driver' => true]);
        HypervisorManager::fake(new FakeHypervisorDriver);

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
            'max_cpu_cores' => 32,
            'max_ram_mb' => 65536,
            'max_storage_gb' => 500,
            'max_ips' => 10,
        ]);

        $this->host = Host::factory()->create([
            'driver' => 'fake',
            'status' => 'ok',
            'is_active' => true,
            'total_cpu_cores' => 32,
            'total_ram_mb' => 65536,
        ]);

        $this->planA = VpsPlan::factory()->published()->create();
        $this->planAV1 = VpsPlanVersion::factory()->published()->create([
            'vps_plan_id' => $this->planA->id,
            'version' => 1,
            'instance_type' => 'virtual-machine',
            'cpu_cores' => 1,
            'ram_mb' => 1024,
            'disk_gb' => 10,
        ]);
        $this->planA->forceFill(['current_version_id' => $this->planAV1->id])->save();

        $this->planB = VpsPlan::factory()->published()->create();
        $this->planBV1 = VpsPlanVersion::factory()->published()->create([
            'vps_plan_id' => $this->planB->id,
            'version' => 1,
            'instance_type' => 'virtual-machine',
            'cpu_cores' => 2,
            'ram_mb' => 2048,
            'disk_gb' => 20,
        ]);
        $this->planB->forceFill(['current_version_id' => $this->planBV1->id])->save();
    }

    protected function tearDown(): void
    {
        HypervisorManager::resetFake();

        parent::tearDown();
    }

    public function test_custom_vm_cannot_switch_to_plan_for_customer_admin_or_external_api(): void
    {
        Queue::fake();

        $customVm = VirtualMachine::factory()->create([
            'user_id' => $this->customer->id,
            'host_id' => $this->host->id,
            'vps_plan_version_id' => null,
            'instance_type' => 'virtual-machine',
            'status' => Running::class,
            'cpu_cores' => 2,
            'ram_mb' => 2048,
            'disk_gb' => 20,
        ]);

        // Targets are empty for custom VMs
        $this->actingAs($this->customer)
            ->getJson("/api/v1/vms/{$customVm->id}/plan-change/targets")
            ->assertOk()
            ->assertExactJson(['data' => []]);

        // Customer blocked
        $this->actingAs($this->customer)
            ->postJson("/api/v1/vms/{$customVm->id}/plan-change", ['vps_plan_id' => $this->planB->id])
            ->assertStatus(422)
            ->assertJsonPath('code', 'CUSTOM_TO_PLAN_NOT_ALLOWED');

        // Admin also blocked
        $this->actingAs($this->admin)
            ->postJson("/api/v1/vms/{$customVm->id}/plan-change", ['vps_plan_id' => $this->planB->id])
            ->assertStatus(422)
            ->assertJsonPath('code', 'CUSTOM_TO_PLAN_NOT_ALLOWED');

        // External API action also blocked
        $action = app(RequestExternalVmPlanChangeAction::class);
        try {
            $action->handle($customVm, $this->planB->id);
            $this->fail('Expected ValidationException for custom-to-plan external request.');
        } catch (ValidationException $e) {
            $this->assertNotNull($e->response);
            $this->assertSame(422, $e->response->getStatusCode());
        }
    }

    public function test_plan_vm_rejects_custom_resources_payload(): void
    {
        $planVm = VirtualMachine::factory()->create([
            'user_id' => $this->customer->id,
            'host_id' => $this->host->id,
            'vps_plan_version_id' => $this->planAV1->id,
            'instance_type' => 'virtual-machine',
            'status' => Running::class,
            'cpu_cores' => 1,
            'ram_mb' => 1024,
            'disk_gb' => 10,
        ]);

        foreach ([$this->customer, $this->admin] as $actor) {
            $this->actingAs($actor)
                ->postJson("/api/v1/vms/{$planVm->id}/plan-change/preview", [
                    'custom_resources' => [
                        'cpu_cores' => 2,
                        'ram_mb' => 2048,
                        'disk_gb' => 20,
                    ],
                ])
                ->assertStatus(422)
                ->assertJsonPath('code', 'PLAN_MODE_MISMATCH');
        }
    }
}
