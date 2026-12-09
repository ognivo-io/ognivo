<?php

declare(strict_types=1);

use App\Audit\AuditAction;
use App\Audit\AuditRedactor;
use App\Logging\RedactSensitiveContextProcessor;
use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Monolog\Level;
use Monolog\LogRecord;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

test('audit redactor and log processor scrub srv_ tokens and sensitive credential keys', function (): void {
    $cleaned = AuditRedactor::clean([
        'plain_text_token' => 'srv_secretvalue123456',
        'bearer_token' => 'Bearer srv_abc123',
        'signing_secret' => 'whsec_12345',
        'webhook_secret' => 'whsec_67890',
        'token_hash' => str_repeat('a', 64),
        'message' => 'Failed auth with srv_deadbeef0123456789',
    ]);

    expect($cleaned)->not->toHaveKeys([
        'plain_text_token',
        'bearer_token',
        'signing_secret',
        'webhook_secret',
        'token_hash',
    ])->and($cleaned['message'])->toBe('Failed auth with [REDACTED]');

    $processor = new RedactSensitiveContextProcessor;
    $record = new LogRecord(
        datetime: new DateTimeImmutable,
        channel: 'testing',
        level: Level::Warning,
        message: 'Auth error',
        context: [
            'plain_text_token' => 'srv_should_be_redacted',
            'header' => 'Authorization: Bearer srv_inline_secret_123',
        ],
    );

    $processed = $processor($record);
    expect($processed->context['plain_text_token'])->toBe('[REDACTED]')
        ->and($processed->context['header'])->toBe('Authorization: Bearer [REDACTED]');
});

test('audit pseudonymise only affects actor_type user rows and preserves system token rows with matching actor_id', function (): void {
    $user = User::factory()->create();

    $userAudit = AuditLog::query()->create([
        'occurred_at' => now(),
        'actor_type' => 'user',
        'actor_id' => $user->id,
        'actor_label' => $user->email,
        'action' => AuditAction::AuthLoginSuccess->value,
        'outcome' => 'success',
        'visibility' => 'admin',
    ]);

    $systemAudit = AuditLog::query()->create([
        'occurred_at' => now(),
        'actor_type' => 'system',
        'actor_id' => $user->id,
        'actor_label' => 'FOSSBilling Production',
        'action' => AuditAction::VmCreateRequested->value,
        'outcome' => 'success',
        'visibility' => 'admin',
    ]);

    $this->artisan('audit:pseudonymise', ['userId' => $user->id])
        ->assertSuccessful();

    $userAudit->refresh();
    $systemAudit->refresh();

    expect($userAudit->actor_label)->toStartWith('user-')
        ->and($systemAudit->actor_label)->toBe('FOSSBilling Production');
});

test('admin audit logs endpoint filters by actor_type and actor_id', function (): void {
    Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
    $admin = User::factory()->create(['status' => 'active']);
    $admin->assignRole('admin');

    AuditLog::query()->create([
        'occurred_at' => now(),
        'actor_type' => 'user',
        'actor_id' => 99,
        'actor_label' => 'tenant@example.com',
        'action' => AuditAction::AuthLoginSuccess->value,
        'outcome' => 'success',
        'visibility' => 'admin',
    ]);

    AuditLog::query()->create([
        'occurred_at' => now(),
        'actor_type' => 'system',
        'actor_id' => 99,
        'actor_label' => 'WHMCS Billing',
        'action' => AuditAction::ServiceTokenAuthFailed->value,
        'outcome' => 'denied',
        'visibility' => 'admin',
    ]);

    $response = $this->actingAs($admin)
        ->getJson('/api/v1/admin/audit?actor_type=system&actor_id=99');

    $response->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.actor_type', 'system')
        ->assertJsonPath('data.0.actor_label', 'WHMCS Billing');
});
