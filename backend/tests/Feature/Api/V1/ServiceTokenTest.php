<?php

declare(strict_types=1);

use App\Audit\AuditAction;
use App\Audit\AuditOutcome;
use App\Enums\Auth\TokenAbility;
use App\Events\Access\ServiceTokenCreated;
use App\Events\Access\ServiceTokenRevoked;
use App\Models\ServiceToken;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Tests\Feature\AuditAssertionTrait;

uses(AuditAssertionTrait::class);

beforeEach(function (): void {
    Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
    Role::firstOrCreate(['name' => 'customer', 'guard_name' => 'web']);

    $this->admin = User::factory()->create([
        'name' => 'Root Admin',
        'email' => 'admin@ognivo.test',
        'status' => 'active',
    ]);
    $this->admin->assignRole('admin');

    $this->customer = User::factory()->create([
        'name' => 'Regular Customer',
        'email' => 'customer@ognivo.test',
        'status' => 'active',
    ]);
    $this->customer->assignRole('customer');
});

test('unauthenticated users receive 401 for service token endpoints', function (): void {
    $token = ServiceToken::factory()->create();

    $this->getJson('/api/v1/service-tokens')->assertUnauthorized();
    $this->postJson('/api/v1/service-tokens', [
        'name' => 'ci-runner',
        'abilities' => ['vms:read'],
    ])->assertUnauthorized();
    $this->deleteJson("/api/v1/service-tokens/{$token->id}")->assertUnauthorized();
});

test('non-admin users receive 403 for service token endpoints', function (): void {
    $token = ServiceToken::factory()->create();

    Sanctum::actingAs($this->customer);

    $this->getJson('/api/v1/service-tokens')->assertForbidden();
    $this->postJson('/api/v1/service-tokens', [
        'name' => 'ci-runner',
        'abilities' => ['vms:read'],
    ])->assertForbidden();
    $this->deleteJson("/api/v1/service-tokens/{$token->id}")->assertForbidden();
});

test('admin can list service tokens without exposing token_hash', function (): void {
    $first = ServiceToken::factory()->create([
        'name' => 'backup-daemon',
        'abilities' => [TokenAbility::VmsRead->value, TokenAbility::SnapshotsWrite->value],
        'created_by_user_id' => $this->admin->id,
    ]);
    $second = ServiceToken::factory()->create([
        'name' => 'metrics-scraper',
        'abilities' => [TokenAbility::MetricsRead->value],
        'expires_at' => Carbon::now()->addDays(7),
        'created_by_user_id' => $this->admin->id,
    ]);

    Sanctum::actingAs($this->admin);

    $response = $this->getJson('/api/v1/service-tokens');

    $response->assertOk()
        ->assertJsonCount(2, 'data')
        ->assertJsonStructure([
            'data' => [
                '*' => [
                    'id',
                    'name',
                    'token_prefix',
                    'description',
                    'abilities',
                    'rate_limit_per_minute',
                    'status',
                    'last_used_at',
                    'expires_at',
                    'revoked_at',
                    'created_at',
                    'created_by_user_id',
                    'revoked_by_user_id',
                ],
            ],
        ]);

    /** @var array<int, array<string, mixed>> $items */
    $items = $response->json('data');
    expect($items[0])->not->toHaveKey('token_hash')
        ->and($items[1])->not->toHaveKey('token_hash')
        ->and(collect($items)->pluck('id')->all())->toBe([$second->id, $first->id]);
});

test('admin can create a service token and receives one-time srv_ plain text token, no-store header, event, and audit log', function (): void {
    Event::fake([ServiceTokenCreated::class]);
    $expiresAt = Carbon::now()->addDays(30)->startOfSecond();

    Sanctum::actingAs($this->admin);

    $response = $this->postJson('/api/v1/service-tokens', [
        'name' => 'automation-service',
        'description' => 'FOSSBilling integration',
        'abilities' => ['vms:read', 'hosts:read'],
        'rate_limit_per_minute' => 120,
        'expires_at' => $expiresAt->toIso8601String(),
    ]);

    $response->assertCreated()
        ->assertJsonStructure([
            'token' => [
                'id',
                'name',
                'token_prefix',
                'description',
                'abilities',
                'rate_limit_per_minute',
                'status',
                'expires_at',
                'created_at',
                'created_by_user_id',
            ],
            'plain_text_token',
        ]);

    /** @var string $plainTextToken */
    $plainTextToken = $response->json('plain_text_token');
    /** @var array<string, mixed> $tokenPayload */
    $tokenPayload = $response->json('token');

    expect((string) $response->headers->get('Cache-Control'))->toContain('no-store')
        ->and($plainTextToken)->toStartWith('srv_')
        ->and($tokenPayload)->not->toHaveKey('token_hash')
        ->and($tokenPayload['name'])->toBe('automation-service')
        ->and($tokenPayload['description'])->toBe('FOSSBilling integration')
        ->and($tokenPayload['abilities'])->toBe(['vms:read', 'hosts:read'])
        ->and($tokenPayload['rate_limit_per_minute'])->toBe(120)
        ->and($tokenPayload['status'])->toBe('active')
        ->and($tokenPayload['created_by_user_id'])->toBe($this->admin->id);

    Event::assertDispatched(ServiceTokenCreated::class);

    $createdToken = ServiceToken::query()->find($tokenPayload['id']);
    expect($createdToken)->not->toBeNull()
        ->and($createdToken?->token_hash)->toBe(hash('sha256', substr($plainTextToken, 4)));

    $auditRow = $this->assertAuditRow(
        action: 'service_token.created',
        outcome: AuditOutcome::Success->value,
        tenantUserId: null,
        visibility: 'admin',
    );

    expect($auditRow->subject_type)->toBe(ServiceToken::class)
        ->and($auditRow->subject_id)->toBe((string) $createdToken?->id)
        ->and($auditRow->subject_label)->toBe('automation-service')
        ->and($auditRow->actor_id)->toBe($this->admin->id);
});

test('service token creation validates required fields and constraints', function (): void {
    Sanctum::actingAs($this->admin);

    $this->postJson('/api/v1/service-tokens', [
        'name' => '',
        'abilities' => [],
        'expires_at' => Carbon::now()->subMinute()->toIso8601String(),
    ])->assertUnprocessable()
        ->assertJsonValidationErrors(['name', 'abilities', 'expires_at']);

    $this->postJson('/api/v1/service-tokens', [
        'name' => str_repeat('a', 101),
        'abilities' => ['*'],
    ])->assertUnprocessable()
        ->assertJsonValidationErrors(['name', 'abilities.0']);
});

test('admin can update an active service token and cannot update a revoked one', function (): void {
    $token = ServiceToken::factory()->create([
        'name' => 'whmcs-prod',
        'abilities' => [TokenAbility::VmsRead->value],
        'rate_limit_per_minute' => 60,
        'created_by_user_id' => $this->admin->id,
    ]);

    Sanctum::actingAs($this->admin);

    $response = $this->patchJson("/api/v1/service-tokens/{$token->id}", [
        'name' => 'whmcs-eu-1',
        'description' => 'Updated billing connector',
        'abilities' => [TokenAbility::VmsRead->value, TokenAbility::VmsProvision->value],
        'rate_limit_per_minute' => 240,
    ]);

    $response->assertOk()
        ->assertJsonPath('token.name', 'whmcs-eu-1')
        ->assertJsonPath('token.rate_limit_per_minute', 240);

    $this->assertAuditRow(
        action: AuditAction::ServiceTokenUpdated->value,
        outcome: AuditOutcome::Success->value,
        tenantUserId: null,
        visibility: 'admin',
    );

    $token->revoke($this->admin);

    $this->patchJson("/api/v1/service-tokens/{$token->id}", [
        'name' => 'should-fail',
    ])->assertConflict();
});

test('admin can soft-revoke a service token and records event and audit log', function (): void {
    Event::fake([ServiceTokenRevoked::class]);

    $token = ServiceToken::factory()->create([
        'name' => 'deprecated-runner',
        'created_by_user_id' => $this->admin->id,
    ]);

    Sanctum::actingAs($this->admin);

    $response = $this->deleteJson("/api/v1/service-tokens/{$token->id}");

    $response->assertOk()
        ->assertJsonPath('token.status', 'revoked');

    $token->refresh();
    expect($token->revoked_at)->not->toBeNull()
        ->and($token->revoked_by_user_id)->toBe($this->admin->id);

    Event::assertDispatched(ServiceTokenRevoked::class);

    $auditRow = $this->assertAuditRow(
        action: 'service_token.revoked',
        outcome: AuditOutcome::Success->value,
        tenantUserId: null,
        visibility: 'admin',
    );

    expect($auditRow->subject_type)->toBe(ServiceToken::class)
        ->and($auditRow->subject_id)->toBe((string) $token->id)
        ->and($auditRow->subject_label)->toBe('deprecated-runner')
        ->and($auditRow->actor_id)->toBe($this->admin->id);
});

test('revoking a non-existent service token returns 404', function (): void {
    Sanctum::actingAs($this->admin);

    $this->deleteJson('/api/v1/service-tokens/999999')->assertNotFound();
});
