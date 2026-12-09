<?php

declare(strict_types=1);

use App\Enums\Auth\TokenAbility;
use App\Models\ServiceToken;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
    Role::firstOrCreate(['name' => 'customer', 'guard_name' => 'web']);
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
