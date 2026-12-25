<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Actions\Ipam\AllocateIpAction;
use App\Audit\AuditAction;
use App\Audit\AuditOutcome;
use App\Enums\IpAllocationStatus;
use App\Events\Instance\InstanceTerminated;
use App\Models\DriftReport;
use App\Models\Host;
use App\Models\IpPool;
use App\Models\User;
use App\Models\VirtualMachine;
use App\Services\HostCapacityGuard;
use App\States\Vm\Deleted;
use App\States\Vm\Failed;
use App\States\Vm\Running;
use App\States\Vm\Stopped;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

final class AdminConfirmVmDeletionTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $customer;

    private Host $host;

    private IpPool $pool;

    protected function setUp(): void
    {
        parent::setUp();

        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        Role::firstOrCreate(['name' => 'customer', 'guard_name' => 'web']);

        $this->admin = User::factory()->create(['status' => 'active']);
        $this->admin->assignRole('admin');

        $this->customer = User::factory()->create(['status' => 'active']);
        $this->customer->assignRole('customer');

        $this->host = Host::create([
            'name' => 'confirm-del-host',
            'endpoint_url' => 'https://127.0.0.1:8443',
            'driver' => 'fake',
            'is_active' => true,
            'total_cpu_cores' => 16,
            'total_ram_mb' => 32768,
        ]);

        $this->pool = IpPool::create([
            'host_id' => $this->host->id,
            'name' => 'Confirm Pool',
            'cidr' => '10.70.0.0/24',
            'first_usable' => '10.70.0.10',
            'last_usable' => '10.70.0.20',
            'network_mode' => 'routed',
            'parent_interface' => 'eth0',
            'active' => true,
            'is_public' => true,
            'cooldown_seconds' => 300,
        ]);
    }

    public function test_admin_can_confirm_deletion_of_failed_vm_with_held_resources(): void
    {
        Event::fake([InstanceTerminated::class]);

        $vm = VirtualMachine::create([
            'user_id' => $this->customer->id,
            'host_id' => $this->host->id,
            'host_storage_pool_id' => ensureDefaultPoolId($this->host->id),
            'name' => 'vm-admin-confirm',
            'incus_project' => 'default',
            'instance_type' => 'virtual-machine',
            'status' => Failed::class,
            'resources_held' => true,
            'cpu_cores' => 2,
            'ram_mb' => 4096,
            'disk_gb' => 40,
            'os_image' => 'ubuntu:24.04',
            'metadata' => [
                'deletion_unconfirmed' => true,
                'deletion_last_error' => 'timeout',
            ],
        ]);

        $allocation = app(AllocateIpAction::class)->handle($this->pool, $vm, $this->customer);

        $drift = DriftReport::create([
            'host_id' => $this->host->id,
            'virtual_machine_id' => $vm->id,
            'instance_name' => $vm->name,
            'incus_project' => 'default',
            'kind' => 'orphan_instance',
            'expected_state' => 'deleted',
            'actual_state' => 'not_found',
            'details' => ['resources_held' => true],
            'resolved_at' => null,
        ]);

        $before = app(HostCapacityGuard::class)->getCommittedUsage($this->host);
        $this->assertSame(2, $before['cpu']);
        $this->assertSame(4096, $before['ram']);
        $this->assertSame(40, $before['disk']);

        $response = $this->actingAs($this->admin)
            ->postJson("/api/v1/admin/vms/{$vm->id}/confirm-deletion", [
                'confirm_instance_absent' => true,
                'reason' => 'Verified instance is absent via incus list on node.',
            ]);

        $response->assertOk()
            ->assertJsonPath('data.status', 'deleted')
            ->assertJsonPath('data.resources_held', false);

        $freshVm = $vm->fresh();
        $this->assertTrue($freshVm->status->equals(Deleted::class));
        $this->assertFalse($freshVm->resources_held);
        $this->assertArrayNotHasKey('deletion_unconfirmed', $freshVm->metadata ?? []);
        $this->assertSame($this->admin->id, $freshVm->metadata['admin_confirmed_deletion_by'] ?? null);

        $this->assertSame(IpAllocationStatus::Cooling, $allocation->fresh()->status);

        $after = app(HostCapacityGuard::class)->getCommittedUsage($this->host);
        $this->assertSame(0, $after['cpu']);
        $this->assertSame(0, $after['ram']);
        $this->assertSame(0, $after['disk']);

        $freshDrift = $drift->fresh();
        $this->assertNotNull($freshDrift->resolved_at);
        $this->assertSame($this->admin->id, $freshDrift->details['resolved_by_admin_id'] ?? null);
        $this->assertSame('admin_confirmed_deletion', $freshDrift->details['resolution_action'] ?? null);

        $this->assertDatabaseHas('audit_logs', [
            'action' => AuditAction::VmDeletionAdminConfirmed->value,
            'outcome' => AuditOutcome::Success->value,
            'subject_id' => (string) $vm->id,
        ]);

        Event::assertDispatched(InstanceTerminated::class, static fn (InstanceTerminated $event): bool => $event->instanceId === $vm->id);
    }

    public function test_non_admin_is_forbidden(): void
    {
        $vm = VirtualMachine::create([
            'user_id' => $this->customer->id,
            'host_id' => $this->host->id,
            'host_storage_pool_id' => ensureDefaultPoolId($this->host->id),
            'name' => 'vm-customer-confirm',
            'incus_project' => 'default',
            'instance_type' => 'virtual-machine',
            'status' => Failed::class,
            'resources_held' => true,
            'cpu_cores' => 1,
            'ram_mb' => 1024,
            'disk_gb' => 10,
            'os_image' => 'ubuntu:24.04',
        ]);

        $this->actingAs($this->customer)
            ->postJson("/api/v1/admin/vms/{$vm->id}/confirm-deletion", [
                'confirm_instance_absent' => true,
                'reason' => 'Trying to confirm as customer',
            ])
            ->assertForbidden();
    }

    public function test_forbidden_during_impersonation_and_audited_as_denied(): void
    {
        $vm = VirtualMachine::create([
            'user_id' => $this->customer->id,
            'host_id' => $this->host->id,
            'host_storage_pool_id' => ensureDefaultPoolId($this->host->id),
            'name' => 'vm-imp-confirm',
            'incus_project' => 'default',
            'instance_type' => 'virtual-machine',
            'status' => Failed::class,
            'resources_held' => true,
            'cpu_cores' => 1,
            'ram_mb' => 1024,
            'disk_gb' => 10,
            'os_image' => 'ubuntu:24.04',
        ]);

        // Log in as admin with a real stateful SPA session and start impersonating the customer
        $cookies = [];
        $captureCookies = function ($response) use (&$cookies): void {
            foreach ($response->headers->getCookies() as $cookie) {
                if ($cookie->getValue() !== null) {
                    $cookies[$cookie->getName()] = $cookie->getValue();
                }
            }
        };

        $csrf = $this->withHeader('Origin', 'http://localhost')->get('/sanctum/csrf-cookie');
        $csrf->assertNoContent();
        $captureCookies($csrf);
        $xsrf = (string) $csrf->getCookie('XSRF-TOKEN')?->getValue();

        $login = $this->withCredentials()
            ->withUnencryptedCookies($cookies)
            ->withHeaders(['Origin' => 'http://localhost', 'X-XSRF-TOKEN' => $xsrf])
            ->postJson('/api/v1/login', [
                'email' => $this->admin->email,
                'password' => 'password',
            ]);
        $login->assertOk();
        $captureCookies($login);
        $xsrf = (string) ($login->getCookie('XSRF-TOKEN')?->getValue() ?? $xsrf);

        $this->app['auth']->forgetGuards();
        $impersonate = $this->withCredentials()
            ->withUnencryptedCookies($cookies)
            ->withHeaders(['Origin' => 'http://localhost', 'X-XSRF-TOKEN' => $xsrf])
            ->postJson("/api/v1/admin/users/{$this->customer->id}/impersonate");
        $impersonate->assertOk();
        $captureCookies($impersonate);
        $xsrf = (string) ($impersonate->getCookie('XSRF-TOKEN')?->getValue() ?? $xsrf);

        $this->app['auth']->forgetGuards();
        $this->withCredentials()
            ->withUnencryptedCookies($cookies)
            ->withHeaders(['Origin' => 'http://localhost', 'X-XSRF-TOKEN' => $xsrf])
            ->postJson("/api/v1/admin/vms/{$vm->id}/confirm-deletion", [
                'confirm_instance_absent' => true,
                'reason' => 'Should be rejected during impersonation',
            ])
            ->assertForbidden();

        $this->assertDatabaseHas('audit_logs', [
            'action' => AuditAction::VmActionDenied->value,
            'outcome' => AuditOutcome::Denied->value,
            'subject_id' => (string) $vm->id,
        ]);
    }

    public function test_validation_errors_return_422(): void
    {
        $vm = VirtualMachine::create([
            'user_id' => $this->customer->id,
            'host_id' => $this->host->id,
            'host_storage_pool_id' => ensureDefaultPoolId($this->host->id),
            'name' => 'vm-val-confirm',
            'incus_project' => 'default',
            'instance_type' => 'virtual-machine',
            'status' => Failed::class,
            'resources_held' => true,
            'cpu_cores' => 1,
            'ram_mb' => 1024,
            'disk_gb' => 10,
            'os_image' => 'ubuntu:24.04',
        ]);

        $this->actingAs($this->admin)
            ->postJson("/api/v1/admin/vms/{$vm->id}/confirm-deletion", [])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['confirm_instance_absent', 'reason']);

        $this->actingAs($this->admin)
            ->postJson("/api/v1/admin/vms/{$vm->id}/confirm-deletion", [
                'confirm_instance_absent' => false,
                'reason' => 'ok',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['confirm_instance_absent', 'reason']);
    }

    public function test_returns_409_for_non_held_or_non_failed_vms(): void
    {
        $cases = [
            [Running::class, false],
            [Stopped::class, false],
            [Deleted::class, false],
            [Failed::class, false],
        ];

        foreach ($cases as [$statusClass, $resourcesHeld]) {
            $vm = VirtualMachine::create([
                'user_id' => $this->customer->id,
                'host_id' => $this->host->id,
                'host_storage_pool_id' => ensureDefaultPoolId($this->host->id),
                'name' => 'vm-409-'.strtolower(class_basename($statusClass)).'-'.uniqid(),
                'incus_project' => 'default',
                'instance_type' => 'virtual-machine',
                'status' => $statusClass,
                'resources_held' => $resourcesHeld,
                'cpu_cores' => 1,
                'ram_mb' => 1024,
                'disk_gb' => 10,
                'os_image' => 'ubuntu:24.04',
            ]);

            $this->actingAs($this->admin)
                ->postJson("/api/v1/admin/vms/{$vm->id}/confirm-deletion", [
                    'confirm_instance_absent' => true,
                    'reason' => 'Should conflict with current state',
                ])
                ->assertStatus(409);
        }
    }
}
