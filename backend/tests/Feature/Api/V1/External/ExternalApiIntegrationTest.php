<?php

declare(strict_types=1);

use App\Enums\Auth\TokenAbility;
use App\Models\Host;
use App\Models\IpPool;
use App\Models\ServiceToken;
use App\Models\User;
use App\Models\VirtualMachine;
use App\Models\VmSnapshot;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
    Role::firstOrCreate(['name' => 'customer', 'guard_name' => 'web']);

    Http::fake([
        '*/api/v1/query_range*' => Http::response(['status' => 'success', 'data' => ['resultType' => 'matrix', 'result' => []]], 200),
        '*/api/v1/query*' => Http::response(['status' => 'success', 'data' => ['resultType' => 'vector', 'result' => []]], 200),
    ]);
});

test('external endpoints require a valid ServiceToken and enforce TokenAbility scopes', function (): void {
    $this->getJson('/api/v1/external/plans')->assertUnauthorized();

    $readOnly = ServiceToken::generate(
        name: 'FOSSBilling ReadOnly',
        abilities: [TokenAbility::PlansRead->value],
    );

    $this->withToken($readOnly['plain_text_token'])
        ->getJson('/api/v1/external/plans')
        ->assertOk();

    $this->withToken($readOnly['plain_text_token'])
        ->getJson('/api/v1/external/users')
        ->assertForbidden();
});

test('external users endpoint can create tenant users but forbids creating or modifying admins', function (): void {
    $admin = User::factory()->create(['status' => 'active']);
    $admin->assignRole('admin');

    $generated = ServiceToken::generate(
        name: 'WHMCS Billing',
        abilities: [TokenAbility::UsersRead->value, TokenAbility::UsersWrite->value],
    );

    $this->withToken($generated['plain_text_token'])
        ->postJson('/api/v1/external/users', [
            'name' => 'Billing Customer',
            'email' => 'billing-customer@example.test',
        ])
        ->assertCreated()
        ->assertJsonPath('data.email', 'billing-customer@example.test');

    $this->withToken($generated['plain_text_token'])
        ->postJson('/api/v1/external/users', [
            'name' => 'Rogue Admin',
            'email' => 'rogue-admin@example.test',
            'role' => 'admin',
        ])
        ->assertForbidden();

    $this->withToken($generated['plain_text_token'])
        ->putJson("/api/v1/external/users/{$admin->id}", [
            'name' => 'Hijacked',
        ])
        ->assertForbidden();
});

test('per-token rate limiting isolates limits between two external service tokens', function (): void {
    $tokenA = ServiceToken::generate(
        name: 'FOSSBilling Limited',
        abilities: [TokenAbility::PlansRead->value],
        rateLimitPerMinute: 2,
    );

    $tokenB = ServiceToken::generate(
        name: 'WHMCS Standard',
        abilities: [TokenAbility::PlansRead->value],
        rateLimitPerMinute: 10,
    );

    $this->withToken($tokenA['plain_text_token'])->getJson('/api/v1/external/plans')->assertOk();
    $this->withToken($tokenA['plain_text_token'])->getJson('/api/v1/external/plans')->assertOk();

    $this->withToken($tokenA['plain_text_token'])
        ->getJson('/api/v1/external/plans')
        ->assertTooManyRequests()
        ->assertHeader('Retry-After');

    // Second integration token remains unaffected
    $this->withToken($tokenB['plain_text_token'])
        ->getJson('/api/v1/external/plans')
        ->assertOk();
});

test('external catalog ips endpoint returns ip pools with ip_version', function (): void {
    $host = Host::factory()->create();
    $pool = IpPool::factory()->create([
        'host_id' => $host->id,
        'ip_version' => 4,
    ]);

    $generated = ServiceToken::generate(
        name: 'Catalog Reader',
        abilities: [TokenAbility::IpsRead->value, TokenAbility::HostsRead->value, TokenAbility::ImagesRead->value],
    );

    $this->withToken($generated['plain_text_token'])
        ->getJson('/api/v1/external/ips')
        ->assertOk()
        ->assertJsonPath('data.0.id', $pool->id)
        ->assertJsonPath('data.0.ip_version', 4);

    $this->withToken($generated['plain_text_token'])
        ->getJson('/api/v1/external/hosts')
        ->assertOk();

    $this->withToken($generated['plain_text_token'])
        ->getJson('/api/v1/external/images')
        ->assertOk();
});

test('external users endpoint updates tenant status and forbids modifying admin status', function (): void {
    $admin = User::factory()->create(['status' => 'active']);
    $admin->assignRole('admin');

    $customer = User::factory()->create(['status' => 'active']);
    $customer->assignRole('customer');

    $generated = ServiceToken::generate(
        name: 'User Manager',
        abilities: [TokenAbility::UsersRead->value, TokenAbility::UsersWrite->value],
    );

    $this->withToken($generated['plain_text_token'])
        ->postJson("/api/v1/external/users/{$customer->id}/status", [
            'status' => 'suspended',
        ])
        ->assertOk()
        ->assertJsonPath('data.status', 'suspended');

    $this->withToken($generated['plain_text_token'])
        ->postJson("/api/v1/external/users/{$admin->id}/status", [
            'status' => 'suspended',
        ])
        ->assertForbidden();
});

test('external vms, snapshots, and metrics endpoints preserve routes and ownership checks', function (): void {
    $customer = User::factory()->create(['status' => 'active']);
    $customer->assignRole('customer');
    $host = Host::factory()->create();

    $vmA = VirtualMachine::factory()->create(['user_id' => $customer->id, 'host_id' => $host->id]);
    $vmB = VirtualMachine::factory()->create(['user_id' => $customer->id, 'host_id' => $host->id]);
    $snapshotB = VmSnapshot::factory()->create(['virtual_machine_id' => $vmB->id]);

    $generated = ServiceToken::generate(
        name: 'VM Orchestrator',
        abilities: [
            TokenAbility::VmsRead->value,
            TokenAbility::SnapshotsRead->value,
            TokenAbility::SnapshotsWrite->value,
            TokenAbility::MetricsRead->value,
        ],
    );

    $this->withToken($generated['plain_text_token'])
        ->getJson('/api/v1/external/vms')
        ->assertOk()
        ->assertJsonPath('meta.total', 2);

    $this->withToken($generated['plain_text_token'])
        ->getJson("/api/v1/external/vms/{$vmA->id}")
        ->assertOk()
        ->assertJsonPath('data.id', $vmA->id);

    $this->withToken($generated['plain_text_token'])
        ->getJson("/api/v1/external/vms/{$vmB->id}/snapshots")
        ->assertOk()
        ->assertJsonPath('data.0.id', $snapshotB->id);

    $this->withToken($generated['plain_text_token'])
        ->deleteJson("/api/v1/external/vms/{$vmA->id}/snapshots/{$snapshotB->id}")
        ->assertNotFound();

    $this->withToken($generated['plain_text_token'])
        ->getJson("/api/v1/external/vms/{$vmA->id}/metrics")
        ->assertOk();
});
