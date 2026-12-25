<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Audit\AuditAction;
use App\Audit\AuditOutcome;
use App\Enums\IpAllocationStatus;
use App\Enums\Network\NetworkMode;
use App\Models\AuditLog;
use App\Models\DriftReport;
use App\Models\Host;
use App\Models\IpAllocation;
use App\Models\IpPool;
use App\Models\User;
use App\Models\VirtualMachine;
use App\Services\Hypervisor\Drivers\FakeHypervisorDriver;
use App\Services\Hypervisor\HypervisorManager;
use App\ValueObjects\Hypervisor\InstanceProbeResult;
use App\ValueObjects\Hypervisor\InstanceResourceSpec;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

final class AdminDriftManagementTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $customer;

    private Host $host;

    private FakeHypervisorDriver $fakeDriver;

    protected function setUp(): void
    {
        parent::setUp();

        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        Role::firstOrCreate(['name' => 'customer', 'guard_name' => 'web']);

        $this->admin = User::factory()->create([
            'email' => 'drift-admin@test.local',
            'status' => 'active',
        ]);
        $this->admin->assignRole('admin');

        $this->customer = User::factory()->create([
            'email' => 'drift-customer@test.local',
            'status' => 'active',
        ]);
        $this->customer->assignRole('customer');

        $this->host = Host::create([
            'name' => 'drift-node-1',
            'region' => 'eu-1',
            'endpoint_url' => 'https://drift-node-1.local:8443',
            'driver' => 'fake',
            'status' => 'ok',
            'is_active' => true,
            'total_cpu_cores' => 16,
            'total_ram_mb' => 32768,
        ]);

        $this->fakeDriver = new FakeHypervisorDriver;
        HypervisorManager::fake($this->fakeDriver);
    }

    private function createVm(array $overrides = []): VirtualMachine
    {
        return VirtualMachine::create(array_merge([
            'user_id' => $this->customer->id,
            'host_id' => $this->host->id,
            'host_storage_pool_id' => ensureDefaultPoolId($this->host->id),
            'name' => 'vm-'.uniqid(),
            'incus_project' => 'default',
            'os_image' => 'ubuntu:24.04',
            'cpu_cores' => 2,
            'ram_mb' => 2048,
            'disk_gb' => 20,
            'status' => 'running',
            'resources_held' => false,
        ], $overrides));
    }

    private function createDrift(array $overrides = []): DriftReport
    {
        return DriftReport::create(array_merge([
            'host_id' => $this->host->id,
            'virtual_machine_id' => null,
            'instance_name' => 'inst-'.uniqid(),
            'incus_project' => 'default',
            'kind' => 'missing_in_db',
            'expected_state' => null,
            'actual_state' => 'Running',
            'resolved_at' => null,
        ], $overrides));
    }

    public function test_index_sorts_critical_first_and_supports_filters(): void
    {
        $vm = $this->createVm(['resources_held' => true, 'status' => 'failed']);
        $infoDrift = $this->createDrift(['kind' => 'state_mismatch', 'virtual_machine_id' => $vm->id, 'instance_name' => $vm->name]);
        $warningDrift = $this->createDrift(['kind' => 'missing_on_host', 'instance_name' => 'warn-vm']);
        $criticalDrift = $this->createDrift(['kind' => 'orphan_instance', 'virtual_machine_id' => $vm->id, 'instance_name' => $vm->name]);
        $this->createDrift(['kind' => 'missing_in_db', 'resolved_at' => now()]);

        $res = $this->actingAs($this->admin)->getJson('/api/v1/admin/drift');
        $res->assertOk()
            ->assertJsonPath('meta.unresolved_count', 3)
            ->assertJsonPath('meta.critical_count', 1)
            ->assertJsonPath('data.0.id', $criticalDrift->id)
            ->assertJsonPath('data.0.severity', 'critical')
            ->assertJsonPath('data.0.can_manual_resolve', false)
            ->assertJsonPath('data.0.virtual_machine.resources_held', true)
            ->assertJsonPath('data.0.host.status', 'ok')
            ->assertJsonPath('data.1.id', $warningDrift->id)
            ->assertJsonPath('data.1.severity', 'warning')
            ->assertJsonPath('data.2.id', $infoDrift->id)
            ->assertJsonPath('data.2.severity', 'info');

        $this->actingAs($this->admin)->getJson('/api/v1/admin/drift?severity=critical')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $criticalDrift->id);

        $this->actingAs($this->admin)->getJson('/api/v1/admin/drift?vm_id='.$vm->id)
            ->assertOk()
            ->assertJsonCount(2, 'data');

        $this->actingAs($this->admin)->getJson('/api/v1/admin/drift?status=resolved')
            ->assertOk()
            ->assertJsonCount(1, 'data');

        $this->actingAs($this->admin)->getJson('/api/v1/admin/drift/badge')
            ->assertOk()
            ->assertJson([
                'count' => 3,
                'critical_count' => 1,
            ]);
    }

    public function test_recheck_leaves_resources_held_when_host_unreachable_or_error(): void
    {
        $vm = $this->createVm(['status' => 'failed', 'resources_held' => true]);
        $drift = $this->createDrift([
            'kind' => 'orphan_instance',
            'virtual_machine_id' => $vm->id,
            'instance_name' => $vm->name,
        ]);

        $this->fakeDriver->setProbeResult('default', $vm->name, InstanceProbeResult::unreachable('Connection timeout'));
        $this->actingAs($this->admin)->postJson("/api/v1/admin/drift/{$drift->id}/recheck")
            ->assertOk()
            ->assertJsonPath('outcome', 'host_unreachable');

        $this->assertTrue($vm->fresh()->resources_held);
        $this->assertNull($drift->fresh()->resolved_at);

        $this->fakeDriver->setProbeResult('default', $vm->name, InstanceProbeResult::error('HTTP 502', 502));
        $this->actingAs($this->admin)->postJson("/api/v1/admin/drift/{$drift->id}/recheck")
            ->assertOk()
            ->assertJsonPath('outcome', 'hypervisor_error');

        $this->assertTrue($vm->fresh()->resources_held);
        $this->assertNull($drift->fresh()->resolved_at);
    }

    public function test_recheck_orphan_confirmed_404_releases_ip_and_marks_deleted(): void
    {
        $pool = IpPool::create([
            'host_id' => $this->host->id,
            'name' => 'public-v4',
            'network_mode' => NetworkMode::Routed,
            'ip_version' => 4,
            'cidr' => '192.0.2.0/24',
            'gateway' => '192.0.2.1',
            'start_ip' => '192.0.2.10',
            'end_ip' => '192.0.2.20',
            'parent_interface' => 'eth0',
            'active' => true,
        ]);

        $vm = $this->createVm(['status' => 'failed', 'resources_held' => true, 'ipv4_address' => '192.0.2.10']);
        $allocation = IpAllocation::create([
            'pool_id' => $pool->id,
            'virtual_machine_id' => $vm->id,
            'user_id' => $this->customer->id,
            'address' => (string) inet_pton('192.0.2.10'),
            'ip_string' => '192.0.2.10',
            'ip_version' => 4,
            'status' => IpAllocationStatus::Allocated,
            'allocated_at' => now(),
        ]);

        $drift = $this->createDrift([
            'kind' => 'orphan_instance',
            'virtual_machine_id' => $vm->id,
            'instance_name' => $vm->name,
        ]);

        $this->fakeDriver->setProbeResult('default', $vm->name, InstanceProbeResult::notFound());

        $this->actingAs($this->admin)->postJson("/api/v1/admin/drift/{$drift->id}/recheck")
            ->assertOk()
            ->assertJsonPath('outcome', 'deletion_confirmed');

        $this->assertSame('deleted', $vm->fresh()->status->getValue());
        $this->assertFalse($vm->fresh()->resources_held);
        $this->assertNotNull($drift->fresh()->resolved_at);
        $this->assertSame(IpAllocationStatus::Cooling, $allocation->fresh()->status);
    }

    public function test_recheck_handles_still_present_missing_in_db_missing_on_host_and_state_mismatch(): void
    {
        $vm = $this->createVm(['status' => 'running']);

        $missingInDb = $this->createDrift(['kind' => 'missing_in_db', 'instance_name' => 'unmanaged-1']);
        $this->fakeDriver->setProbeResult('default', 'unmanaged-1', InstanceProbeResult::found('Running'));
        $this->actingAs($this->admin)->postJson("/api/v1/admin/drift/{$missingInDb->id}/recheck")
            ->assertOk()->assertJsonPath('outcome', 'still_present');
        $this->fakeDriver->setProbeResult('default', 'unmanaged-1', InstanceProbeResult::notFound());
        $this->actingAs($this->admin)->postJson("/api/v1/admin/drift/{$missingInDb->id}/recheck")
            ->assertOk()->assertJsonPath('outcome', 'resolved');

        $missingOnHost = $this->createDrift(['kind' => 'missing_on_host', 'virtual_machine_id' => $vm->id, 'instance_name' => $vm->name]);
        $this->fakeDriver->setProbeResult('default', $vm->name, InstanceProbeResult::found('Running'));
        $this->actingAs($this->admin)->postJson("/api/v1/admin/drift/{$missingOnHost->id}/recheck")
            ->assertOk()->assertJsonPath('outcome', 'resolved');

        $stateMismatch = $this->createDrift(['kind' => 'state_mismatch', 'virtual_machine_id' => $vm->id, 'instance_name' => $vm->name]);
        $this->fakeDriver->setProbeResult('default', $vm->name, InstanceProbeResult::found('Running'));
        $this->actingAs($this->admin)->postJson("/api/v1/admin/drift/{$stateMismatch->id}/recheck")
            ->assertOk()->assertJsonPath('outcome', 'resolved');

        $resourceMismatch = $this->createDrift(['kind' => 'resource_mismatch', 'virtual_machine_id' => $vm->id, 'instance_name' => $vm->name]);
        $this->fakeDriver->setProbeResult('default', $vm->name, InstanceProbeResult::found('Running'));
        $this->fakeDriver->setInstanceResourceSpec($vm->name, new InstanceResourceSpec(cpuCores: 2, ramMb: 2048, diskGb: 20, instanceType: 'container'));
        $this->actingAs($this->admin)->postJson("/api/v1/admin/drift/{$resourceMismatch->id}/recheck")
            ->assertOk()->assertJsonPath('outcome', 'resolved');
    }

    public function test_sync_state_updates_vm_and_audits_and_rejects_non_state_mismatch(): void
    {
        $vm = $this->createVm(['status' => 'running']);
        $stateDrift = $this->createDrift([
            'kind' => 'state_mismatch',
            'virtual_machine_id' => $vm->id,
            'instance_name' => $vm->name,
            'expected_state' => 'running',
            'actual_state' => 'Stopped',
        ]);
        $otherDrift = $this->createDrift(['kind' => 'missing_in_db', 'instance_name' => 'other-vm']);

        $this->actingAs($this->admin)->postJson("/api/v1/admin/drift/{$otherDrift->id}/sync-state")
            ->assertStatus(409);

        $this->fakeDriver->setProbeResult('default', $vm->name, InstanceProbeResult::found('Stopped'));
        $this->actingAs($this->admin)->postJson("/api/v1/admin/drift/{$stateDrift->id}/sync-state")
            ->assertOk()
            ->assertJsonPath('outcome', 'state_synced');

        $this->assertSame('stopped', $vm->fresh()->status->getValue());
        $this->assertNotNull($stateDrift->fresh()->resolved_at);
        $this->assertTrue(AuditLog::query()
            ->where('action', AuditAction::DriftStateSynced->value)
            ->where('outcome', AuditOutcome::Success->value)
            ->exists());
    }

    public function test_resolve_requires_reason_blocks_held_orphan_and_audits_valid_dismiss(): void
    {
        $vm = $this->createVm(['status' => 'failed', 'resources_held' => true]);
        $orphan = $this->createDrift(['kind' => 'orphan_instance', 'virtual_machine_id' => $vm->id, 'instance_name' => $vm->name]);
        $missing = $this->createDrift(['kind' => 'missing_in_db', 'instance_name' => 'cleanup-me']);

        $this->actingAs($this->admin)->postJson("/api/v1/admin/drift/{$missing->id}/resolve", [])
            ->assertStatus(422);
        $this->actingAs($this->admin)->postJson("/api/v1/admin/drift/{$missing->id}/resolve", ['reason' => 'no'])
            ->assertStatus(422);

        $this->actingAs($this->admin)->postJson("/api/v1/admin/drift/{$orphan->id}/resolve", ['reason' => 'Trying to dismiss held orphan'])
            ->assertStatus(409);

        $this->actingAs($this->admin)->postJson("/api/v1/admin/drift/{$missing->id}/resolve", ['reason' => 'Removed manually via incus CLI'])
            ->assertOk()
            ->assertJsonPath('drift.details.resolution_action', 'manual_dismiss');

        $this->assertNotNull($missing->fresh()->resolved_at);
        $this->assertTrue(AuditLog::query()
            ->where('action', AuditAction::DriftResolved->value)
            ->where('outcome', AuditOutcome::Success->value)
            ->exists());
    }

    public function test_confirmed_deletion_resolves_all_open_drifts_for_vm_and_keeps_missing_in_db(): void
    {
        $vm = $this->createVm(['status' => 'failed', 'resources_held' => true]);
        $orphan = $this->createDrift(['kind' => 'orphan_instance', 'virtual_machine_id' => $vm->id, 'instance_name' => $vm->name]);
        $missingOnHost = $this->createDrift(['kind' => 'missing_on_host', 'virtual_machine_id' => $vm->id, 'instance_name' => $vm->name]);
        $stateMismatch = $this->createDrift(['kind' => 'state_mismatch', 'virtual_machine_id' => $vm->id, 'instance_name' => $vm->name]);
        $resourceMismatch = $this->createDrift(['kind' => 'resource_mismatch', 'virtual_machine_id' => $vm->id, 'instance_name' => $vm->name]);
        $missingInDb = $this->createDrift(['kind' => 'missing_in_db', 'virtual_machine_id' => null, 'instance_name' => 'unmanaged-other']);

        $this->fakeDriver->setProbeResult('default', $vm->name, InstanceProbeResult::notFound());

        $this->actingAs($this->admin)->postJson("/api/v1/admin/drift/{$orphan->id}/recheck")
            ->assertOk()
            ->assertJsonPath('outcome', 'deletion_confirmed');

        $this->assertSame('deleted', $vm->fresh()->status->getValue());
        $this->assertNotNull($orphan->fresh()->resolved_at);
        $this->assertNotNull($missingOnHost->fresh()->resolved_at);
        $this->assertNotNull($stateMismatch->fresh()->resolved_at);
        $this->assertNotNull($resourceMismatch->fresh()->resolved_at);
        $this->assertNull($missingInDb->fresh()->resolved_at);
    }

    public function test_recheck_resolves_stale_drift_when_vm_already_deleted_and_absent(): void
    {
        $vm = $this->createVm(['status' => 'deleted', 'resources_held' => false]);
        $missingOnHost = $this->createDrift(['kind' => 'missing_on_host', 'virtual_machine_id' => $vm->id, 'instance_name' => $vm->name]);
        $stateMismatch = $this->createDrift(['kind' => 'state_mismatch', 'virtual_machine_id' => $vm->id, 'instance_name' => $vm->name]);
        $resourceMismatch = $this->createDrift(['kind' => 'resource_mismatch', 'virtual_machine_id' => $vm->id, 'instance_name' => $vm->name]);

        $this->fakeDriver->setProbeResult('default', $vm->name, InstanceProbeResult::notFound());

        $this->actingAs($this->admin)->postJson("/api/v1/admin/drift/{$missingOnHost->id}/recheck")
            ->assertOk()->assertJsonPath('outcome', 'resolved');
        $this->actingAs($this->admin)->postJson("/api/v1/admin/drift/{$stateMismatch->id}/recheck")
            ->assertOk()->assertJsonPath('outcome', 'resolved');
        $this->actingAs($this->admin)->postJson("/api/v1/admin/drift/{$resourceMismatch->id}/recheck")
            ->assertOk()->assertJsonPath('outcome', 'resolved');

        $this->assertNotNull($missingOnHost->fresh()->resolved_at);
        $this->assertNotNull($stateMismatch->fresh()->resolved_at);
        $this->assertNotNull($resourceMismatch->fresh()->resolved_at);
    }

    public function test_non_admin_and_impersonation_are_forbidden_and_tenant_vm_hides_drift_count(): void
    {
        $vm = $this->createVm();
        $drift = $this->createDrift(['kind' => 'state_mismatch', 'virtual_machine_id' => $vm->id, 'instance_name' => $vm->name]);

        $this->actingAs($this->customer)->postJson("/api/v1/admin/drift/{$drift->id}/recheck")->assertForbidden();
        $this->actingAs($this->customer)->postJson("/api/v1/admin/drift/{$drift->id}/sync-state")->assertForbidden();
        $this->actingAs($this->customer)->postJson("/api/v1/admin/drift/{$drift->id}/resolve", ['reason' => 'valid reason'])->assertForbidden();

        // Tenant VM resource must never expose unresolved_drifts_count
        $tenantVmRes = $this->actingAs($this->customer)->getJson('/api/v1/vms')->assertOk();
        $this->assertArrayNotHasKey('unresolved_drifts_count', $tenantVmRes->json('data.0'));

        // Admin VM resource exposes unresolved_drifts_count
        $adminVmRes = $this->actingAs($this->admin)->getJson('/api/v1/vms')->assertOk();
        $this->assertSame(1, $adminVmRes->json('data.0.unresolved_drifts_count'));

        // Impersonation barrier blocks all 3 mutating drift endpoints using a real stateful SPA session
        $this->app['auth']->forgetGuards();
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
        $this->withCredentials()->withUnencryptedCookies($cookies)
            ->withHeaders(['Origin' => 'http://localhost', 'X-XSRF-TOKEN' => $xsrf])
            ->postJson("/api/v1/admin/drift/{$drift->id}/recheck")->assertForbidden();
        $this->withCredentials()->withUnencryptedCookies($cookies)
            ->withHeaders(['Origin' => 'http://localhost', 'X-XSRF-TOKEN' => $xsrf])
            ->postJson("/api/v1/admin/drift/{$drift->id}/sync-state")->assertForbidden();
        $this->withCredentials()->withUnencryptedCookies($cookies)
            ->withHeaders(['Origin' => 'http://localhost', 'X-XSRF-TOKEN' => $xsrf])
            ->postJson("/api/v1/admin/drift/{$drift->id}/resolve", ['reason' => 'valid reason'])->assertForbidden();
    }
}
