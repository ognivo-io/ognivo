<?php

declare(strict_types=1);

use App\Enums\TwoFactor\EmailCodePurpose;
use App\Enums\TwoFactor\TwoFactorMethod;
use App\Enums\TwoFactor\TwoFactorMethodStatus;
use App\Models\SystemSetting;
use App\Models\TwoFactorEmailCode;
use App\Models\User;
use App\Models\UserTwoFactorMethod;
use App\Services\TwoFactor\RecoveryCodeManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Role::findOrCreate('admin');
    Role::findOrCreate('customer');
});

test('changing email or password via PUT /api/v1/me requires second factor when 2fa is active', function () {
    $user = User::factory()->create();
    UserTwoFactorMethod::create([
        'user_id' => $user->id,
        'method' => TwoFactorMethod::Totp,
        'status' => TwoFactorMethodStatus::Active,
        'secret' => 'JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP',
        'confirmed_at' => now(),
    ]);
    $codes = app(RecoveryCodeManager::class)->regenerateBatch($user);

    // Pending email code that must be invalidated on email change
    $pendingEmailCode = TwoFactorEmailCode::create([
        'user_id' => $user->id,
        'purpose' => EmailCodePurpose::SensitiveAction,
        'target_email' => $user->email,
        'code_hash' => str_repeat('a', 64),
        'code_salt' => str_repeat('b', 64),
        'attempts' => 0,
        'expires_at' => now()->addMinutes(10),
        'created_at' => now(),
    ]);

    $this->actingAs($user, 'sanctum');

    // Password change without 2FA fails
    $this->putJson('/api/v1/me', [
        'name' => $user->name,
        'email' => $user->email,
        'current_password' => 'password',
        'password' => 'NewPassword!123',
        'password_confirmation' => 'NewPassword!123',
    ])->assertStatus(422)->assertJsonValidationErrors(['two_factor_code']);

    // Email change without 2FA fails
    $this->putJson('/api/v1/me', [
        'name' => $user->name,
        'email' => 'new-email@example.test',
        'current_password' => 'password',
    ])->assertStatus(422)->assertJsonValidationErrors(['two_factor_code']);

    // Email change with valid recovery code succeeds and invalidates pending email codes
    $this->putJson('/api/v1/me', [
        'name' => $user->name,
        'email' => 'new-email@example.test',
        'current_password' => 'password',
        'recovery_code' => $codes->codes[0],
    ])->assertOk();

    expect($pendingEmailCode->fresh()?->invalidated_at)->not->toBeNull();
});

test('disabling smtp with active email 2fa users requires explicit confirmation (409 guard)', function () {
    $admin = User::factory()->create();
    $admin->assignRole('admin');
    $tenant = User::factory()->create();
    UserTwoFactorMethod::create([
        'user_id' => $tenant->id,
        'method' => TwoFactorMethod::Email,
        'status' => TwoFactorMethodStatus::Active,
        'confirmed_at' => now(),
    ]);

    SystemSetting::updateOrCreate(
        ['key' => 'smtp_settings'],
        ['value' => ['enabled' => true, 'host' => 'smtp.example.test', 'port' => 587]],
    );

    $this->actingAs($admin, 'sanctum');

    $this->getJson('/api/v1/admin/settings')
        ->assertOk()
        ->assertJsonPath('settings.email_two_factor_users_count', 1);

    // Without confirmation flag -> 409 Conflict
    $this->putJson('/api/v1/admin/settings', [
        'smtp' => ['enabled' => false, 'host' => 'smtp.example.test', 'port' => 587],
    ])->assertStatus(409)
        ->assertJsonPath('code', 'smtp_disable_requires_confirmation')
        ->assertJsonPath('affected_users_count', 1);

    // With explicit confirmation flag -> 200 OK
    $this->putJson('/api/v1/admin/settings', [
        'smtp' => ['enabled' => false, 'host' => 'smtp.example.test', 'port' => 587],
        'confirm_disable_smtp_with_email_2fa' => true,
    ])->assertOk();
});

test('impersonation blocks all /api/v1/me/two-factor reads and writes and hides 2fa status in /me', function () {
    $admin = User::factory()->create();
    $admin->assignRole('admin');
    $tenant = User::factory()->create();
    UserTwoFactorMethod::create([
        'user_id' => $tenant->id,
        'method' => TwoFactorMethod::Totp,
        'status' => TwoFactorMethodStatus::Active,
        'secret' => 'JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP',
        'confirmed_at' => now(),
    ]);

    $stateful = ['Origin' => 'http://localhost'];
    $this->withHeaders($stateful)->postJson('/api/v1/login', [
        'email' => $admin->email,
        'password' => 'password',
    ])->assertOk();

    $this->withHeaders($stateful)->postJson("/api/v1/admin/users/{$tenant->id}/impersonate")->assertOk();

    // /api/v1/me must hide 2FA status while impersonating
    $this->withHeaders($stateful)->getJson('/api/v1/me')
        ->assertOk()
        ->assertJsonPath('user.two_factor_enabled', null)
        ->assertJsonPath('user.two_factor_method', null);

    // Every /api/v1/me/two-factor* endpoint must return 403
    $this->withHeaders($stateful)->getJson('/api/v1/me/two-factor')->assertStatus(403);
    $this->withHeaders($stateful)->postJson('/api/v1/me/two-factor/disable', [
        'current_password' => 'password',
        'code' => '123456',
    ])->assertStatus(403);
});

test('admin reset works for another user, rejects self-reset, and artisan auth:reset-2fa recovers locked-out admin', function () {
    $admin = User::factory()->create();
    $admin->assignRole('admin');
    UserTwoFactorMethod::create([
        'user_id' => $admin->id,
        'method' => TwoFactorMethod::Totp,
        'status' => TwoFactorMethodStatus::Active,
        'secret' => 'JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP',
        'confirmed_at' => now(),
    ]);

    $tenant = User::factory()->create();
    UserTwoFactorMethod::create([
        'user_id' => $tenant->id,
        'method' => TwoFactorMethod::Totp,
        'status' => TwoFactorMethodStatus::Active,
        'secret' => 'JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP',
        'confirmed_at' => now(),
    ]);

    $this->actingAs($admin, 'sanctum');

    // Self-reset forbidden
    $this->postJson("/api/v1/admin/users/{$admin->id}/two-factor/reset")->assertStatus(422);

    // Resetting another user succeeds and bumps session_version
    $this->postJson("/api/v1/admin/users/{$tenant->id}/two-factor/reset")
        ->assertOk()
        ->assertJsonPath('previous_method', 'totp');

    expect($tenant->fresh()?->hasTwoFactorEnabled())->toBeFalse();
    expect($tenant->fresh()?->session_version)->toBeGreaterThan(1);

    // Artisan CLI recovery resets locked-out admin
    expect(Artisan::call('auth:reset-2fa', ['email' => $admin->email, '--force' => true]))->toBe(0);
    expect($admin->fresh()?->hasTwoFactorEnabled())->toBeFalse();
    expect($admin->fresh()?->session_version)->toBeGreaterThan(1);
});
