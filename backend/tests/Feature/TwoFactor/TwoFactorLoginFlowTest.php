<?php

declare(strict_types=1);

use App\Audit\AuditAction;
use App\Enums\TwoFactor\TwoFactorMethod;
use App\Enums\TwoFactor\TwoFactorMethodStatus;
use App\Mail\TwoFactorCodeMail;
use App\Models\AuditLog;
use App\Models\User;
use App\Models\UserTwoFactorMethod;
use App\Services\TwoFactor\RecoveryCodeManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;
use PragmaRX\Google2FA\Google2FA;

uses(RefreshDatabase::class);

function statefulHeaders(): array
{
    return ['Origin' => 'http://localhost'];
}

function attachTotp(User $user): string
{
    $secret = app(Google2FA::class)->generateSecretKey(32);
    UserTwoFactorMethod::create([
        'user_id' => $user->id,
        'method' => TwoFactorMethod::Totp,
        'status' => TwoFactorMethodStatus::Active,
        'secret' => $secret,
        'confirmed_at' => now(),
    ]);

    return $secret;
}

test('non-2fa login establishes session and returns two_factor_required false', function () {
    $user = User::factory()->create();

    $response = $this->withHeaders(statefulHeaders())->postJson('/api/v1/login', [
        'email' => $user->email,
        'password' => 'password',
    ]);

    $response->assertOk()
        ->assertJsonPath('two_factor_required', false)
        ->assertJsonPath('user.id', $user->id);

    $this->withHeaders(statefulHeaders())->getJson('/api/v1/me')->assertOk();
});

test('totp login enters pending state, isolates protected routes, and completes on valid code', function () {
    $user = User::factory()->create();
    $secret = attachTotp($user);
    app(RecoveryCodeManager::class)->regenerateBatch($user);

    $loginResponse = $this->withHeaders(statefulHeaders())->postJson('/api/v1/login', [
        'email' => $user->email,
        'password' => 'password',
    ]);

    $loginResponse->assertOk()
        ->assertJsonPath('two_factor_required', true)
        ->assertJsonPath('method', 'totp')
        ->assertJsonPath('recovery_code_allowed', true);

    expect(Auth::guard('web')->check())->toBeFalse();

    // auth.login.success must NOT be recorded yet
    expect(AuditLog::query()->where('action', AuditAction::AuthLoginSuccess->value)->count())->toBe(0);

    // Protected endpoints must return 401 during pending state
    $this->withHeaders(statefulHeaders())->getJson('/api/v1/me')->assertStatus(401);
    $this->withHeaders(statefulHeaders())->postJson('/api/v1/broadcasting/auth', [
        'socket_id' => '1234.5678',
        'channel_name' => "private-users.{$user->id}",
    ])->assertStatus(401);

    // Complete login with valid TOTP code
    $code = app(Google2FA::class)->getCurrentOtp($secret);
    $verifyResponse = $this->withHeaders(statefulHeaders())->postJson('/api/v1/login/two-factor', [
        'code' => $code,
    ]);

    $verifyResponse->assertOk()
        ->assertJsonPath('two_factor_required', false)
        ->assertJsonPath('user.id', $user->id)
        ->assertJsonPath('recovery_codes_remaining', 8);

    expect(AuditLog::query()->where('action', AuditAction::AuthLoginSuccess->value)->count())->toBe(1);

    // Replaying the completed challenge returns 401
    $this->withHeaders(statefulHeaders())->postJson('/api/v1/login/two-factor', [
        'code' => $code,
    ])->assertStatus(401);
});

test('email 2fa login sends code synchronously, supports resend cooldown, and handles smtp failure with 503', function () {
    config([
        'mail.default' => 'smtp',
        'mail.mailers.smtp.host' => 'smtp.example.test',
        'mail.mailers.smtp.port' => 587,
    ]);
    Mail::fake();

    $user = User::factory()->create();
    UserTwoFactorMethod::create([
        'user_id' => $user->id,
        'method' => TwoFactorMethod::Email,
        'status' => TwoFactorMethodStatus::Active,
        'confirmed_at' => now(),
    ]);
    $recoveryBatch = app(RecoveryCodeManager::class)->regenerateBatch($user);

    $this->withHeaders(statefulHeaders())->postJson('/api/v1/login', [
        'email' => $user->email,
        'password' => 'password',
    ])->assertOk()
        ->assertJsonPath('two_factor_required', true)
        ->assertJsonPath('method', 'email');

    Mail::assertSent(TwoFactorCodeMail::class);

    // Immediate resend hits cooldown (429)
    $this->withHeaders(statefulHeaders())->postJson('/api/v1/login/two-factor/resend')
        ->assertStatus(429)
        ->assertJsonPath('code', 'two_factor_resend_cooldown');

    // Recovery code still completes login cleanly
    $this->withHeaders(statefulHeaders())->postJson('/api/v1/login/two-factor', [
        'recovery_code' => $recoveryBatch->codes[0],
    ])->assertOk()
        ->assertJsonPath('recovery_codes_remaining', 7);

    // Now simulate disabled SMTP on next login — must return 503 and NEVER bypass 2FA
    config(['mail.default' => 'log', 'mail.mailers.smtp.host' => '']);
    Auth::guard('web')->logout();

    $this->withHeaders(statefulHeaders())->postJson('/api/v1/login', [
        'email' => $user->email,
        'password' => 'password',
    ])->assertStatus(503)
        ->assertJsonPath('code', 'two_factor_email_send_failed')
        ->assertJsonPath('two_factor_required', true)
        ->assertJsonPath('recovery_code_allowed', true);

    expect(Auth::guard('web')->check())->toBeFalse();
});

test('password reset never disables or bypasses 2fa', function () {
    $user = User::factory()->create();
    attachTotp($user);

    $token = Password::broker()->createToken($user);

    $this->postJson('/api/v1/reset-password', [
        'token' => $token,
        'email' => $user->email,
        'password' => 'NewStrongPassword!123',
        'password_confirmation' => 'NewStrongPassword!123',
    ])->assertOk();

    // 2FA method must still be active
    expect($user->fresh()?->hasTwoFactorEnabled())->toBeTrue();

    // Subsequent login with the new password still requires 2FA
    $this->withHeaders(statefulHeaders())->postJson('/api/v1/login', [
        'email' => $user->email,
        'password' => 'NewStrongPassword!123',
    ])->assertOk()
        ->assertJsonPath('two_factor_required', true)
        ->assertJsonPath('method', 'totp');
});

test('cancelling pending 2fa challenge clears session state', function () {
    $user = User::factory()->create();
    attachTotp($user);

    $this->withHeaders(statefulHeaders())->postJson('/api/v1/login', [
        'email' => $user->email,
        'password' => 'password',
    ])->assertOk()->assertJsonPath('two_factor_required', true);

    $this->withHeaders(statefulHeaders())->postJson('/api/v1/login/two-factor/cancel')->assertOk();

    $this->withHeaders(statefulHeaders())->postJson('/api/v1/login/two-factor', [
        'code' => '123456',
    ])->assertStatus(401)->assertJsonPath('code', 'two_factor_challenge_expired');
});
