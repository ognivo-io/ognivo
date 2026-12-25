<?php

declare(strict_types=1);

use App\Enums\Storage\StorageDriver;
use App\Enums\Storage\StoragePoolUsage;
use App\Models\Host;
use App\Models\HostStoragePool;
use App\Models\User;
use App\Models\VirtualMachine;
use Spatie\Permission\Models\Role;

it('denies non-admin access to all admin storage pool endpoints', function (): void {
    Role::findOrCreate('customer', 'web');
    $customer = User::factory()->create();
    $customer->assignRole('customer');

    $host = Host::factory()->create();
    $pool = $host->storagePools()->firstOrFail();

    $this->actingAs($customer)->getJson("/api/v1/admin/hosts/{$host->id}/storage-pools")->assertForbidden();
    $this->actingAs($customer)->patchJson("/api/v1/admin/hosts/{$host->id}/storage-pools/{$pool->id}", ['is_active' => false])->assertForbidden();
    $this->actingAs($customer)->postJson("/api/v1/admin/hosts/{$host->id}/storage-pools/{$pool->id}/set-default")->assertForbidden();
});

it('supports edit-only pool management and per-pool host capacity', function (): void {
    Role::findOrCreate('admin', 'web');
    $admin = User::factory()->create();
    $admin->assignRole('admin');

    $host = Host::factory()->create(['total_cpu_cores' => 32, 'total_ram_mb' => 65536, 'server_version' => '6.0.3']);
    $default = $host->storagePools()->firstOrFail();
    $default->update([
        'total_gb' => 1000,
        'used_gb' => 250,
    ]);

    $extra = HostStoragePool::factory()->create([
        'host_id' => $host->id,
        'name' => 'extra-pool',
        'driver' => StorageDriver::Zfs,
        'usage' => StoragePoolUsage::InstancesAndVolumes,
        'is_active' => false,
        'needs_review' => true,
        'total_gb' => 1000,
        'used_gb' => 250,
    ]);

    // List pools returns both pools with per-pool metrics
    $list = $this->actingAs($admin)->getJson("/api/v1/admin/hosts/{$host->id}/storage-pools");
    $list->assertOk();
    expect($list->json('data'))->toHaveCount(2);
    expect($list->json('data.0.is_default'))->toBeTrue();

    // HostNodeResource exposes pending_storage_pools_count before review
    $hostsBefore = $this->actingAs($admin)->getJson('/api/v1/admin/hosts')->assertOk();
    expect($hostsBefore->json('data.0.pending_storage_pools_count'))->toBe(1);

    // Update policy activates extra pool and clears needs_review
    $this->actingAs($admin)->patchJson("/api/v1/admin/hosts/{$host->id}/storage-pools/{$extra->id}", [
        'is_active' => true,
    ])->assertOk()
        ->assertJsonPath('storage_pool.is_active', true)
        ->assertJsonPath('storage_pool.needs_review', false);

    // PATCH with is_active: false also clears needs_review (dismiss flow)
    $dismissed = HostStoragePool::factory()->create([
        'host_id' => $host->id,
        'name' => 'dismiss-pool',
        'driver' => StorageDriver::Dir,
        'usage' => StoragePoolUsage::InstancesAndVolumes,
        'is_active' => false,
        'needs_review' => true,
        'total_gb' => 500,
        'used_gb' => 0,
    ]);
    $this->actingAs($admin)->patchJson("/api/v1/admin/hosts/{$host->id}/storage-pools/{$dismissed->id}", [
        'is_active' => false,
    ])->assertOk()
        ->assertJsonPath('storage_pool.is_active', false)
        ->assertJsonPath('storage_pool.needs_review', false);

    // Promote extra to default
    $this->actingAs($admin)->postJson("/api/v1/admin/hosts/{$host->id}/storage-pools/{$extra->id}/set-default")
        ->assertOk()
        ->assertJsonPath('storage_pool.is_default', true);

    // No POST create endpoint exists
    $this->actingAs($admin)->postJson("/api/v1/admin/hosts/{$host->id}/storage-pools", ['name' => 'manual'])
        ->assertStatus(405);

    // HostNodeResource drops total_storage_gb and disk_overcommit, exposes per-pool summed capacity.disk and 0 pending pools
    $hostsRes = $this->actingAs($admin)->getJson('/api/v1/admin/hosts');
    $hostsRes->assertOk();
    $firstHost = $hostsRes->json('data.0');
    expect($firstHost)->not->toHaveKey('total_storage_gb');
    expect($firstHost)->not->toHaveKey('disk_overcommit');
    expect($firstHost['server_version'])->toBe('6.0.3');
    expect($firstHost['pending_storage_pools_count'])->toBe(0);
    expect($firstHost['capacity']['disk']['total'])->toBe(2500);

    // SystemOverviewController stats no longer exposes pending_storage_pools_count
    $statsRes = $this->actingAs($admin)->getJson('/api/v1/admin/stats')->assertOk();
    expect($statsRes->json('overview'))->not->toHaveKey('pending_storage_pools_count');
});

it('never leaks pool names or drivers in tenant host and VM resources', function (): void {
    Role::findOrCreate('customer', 'web');
    Role::findOrCreate('admin', 'web');
    $customer = User::factory()->create();
    $customer->assignRole('customer');
    $admin = User::factory()->create();
    $admin->assignRole('admin');

    $host = Host::factory()->create();
    $pool = $host->storagePools()->firstOrFail();
    $vm = VirtualMachine::factory()->create([
        'user_id' => $customer->id,
        'host_id' => $host->id,
        'host_storage_pool_id' => $pool->id,
    ]);

    $tenantHosts = $this->actingAs($customer)->getJson('/api/v1/hosts');
    $tenantHosts->assertOk();
    $tenantHost = $tenantHosts->json('data.0');
    expect($tenantHost)->not->toHaveKey('storage_pools');

    $tenantVm = $this->actingAs($customer)->getJson("/api/v1/vms/{$vm->id}");
    $tenantVm->assertOk();
    expect($tenantVm->json())->not->toHaveKey('storage_pool');

    $adminVm = $this->actingAs($admin)->getJson("/api/v1/vms/{$vm->id}");
    $adminVm->assertOk();
    expect($adminVm->json('storage_pool.name'))->toBe($pool->name);
});
