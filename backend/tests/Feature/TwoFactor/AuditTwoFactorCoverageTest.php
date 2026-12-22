<?php

declare(strict_types=1);

use App\Audit\AuditAction;
use App\Enums\TwoFactor\TwoFactorMethod;
use App\Enums\TwoFactor\TwoFactorMethodStatus;
use App\Mail\TwoFactorCodeMail;
use App\Models\AuditLog;
use App\Models\User;
use App\Models\UserTwoFactorMethod;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Mail;
use PragmaRX\Google2FA\Google2FA;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Role::findOrCreate('admin');
    Role::findOrCreate('customer');
});

test('all 2fa audit actions are recorded across setup, login, switch, regenerate, disable, and reset', function () {
    config(['mail.default' => 'smtp', 'mail.mailers.smtp.host' => 'smtp.example.test', 'mail.mailers.smtp.port' => 587]);
    Mail::fake();

    $admin = User::factory()->create();
    $admin->assignRole('admin');
    $user = User::factory()->create();
    $stateful = ['Origin' => 'http://localhost'];

    // Enable TOTP
    $this->actingAs($user, 'sanctum');
    $setup = $this->postJson('/api/v1/me/two-factor/totp/setup', ['current_password' => 'password'])->assertOk();
    $secret = (string) $setup->json('manual_key');
    $validCode = app(Google2FA::class)->getCurrentOtp($secret);

    // Failed setup confirm
    $this->postJson('/api/v1/me/two-factor/totp/confirm', ['code' => '000000'])->assertStatus(422);

    // Successful setup confirm
    $confirm = $this->postJson('/api/v1/me/two-factor/totp/confirm', ['code' => $validCode])->assertOk();
    /** @var list<string> $codes */
    $codes = $confirm->json('recovery_codes');

    // Switch TOTP -> Email
    $this->postJson('/api/v1/me/two-factor/switch/start', [
        'target_method' => 'email',
        'current_password' => 'password',
        'recovery_code' => $codes[0],
    ])->assertOk();

    $sentCode = null;
    Mail::assertSent(TwoFactorCodeMail::class, function (TwoFactorCodeMail $mail) use (&$sentCode): bool {
        $sentCode = $mail->code;

        return true;
    });

    $this->postJson('/api/v1/me/two-factor/switch/confirm', ['code' => (string) $sentCode])->assertOk();

    // Regenerate recovery codes
    $regen = $this->postJson('/api/v1/me/two-factor/recovery-codes/regenerate', [
        'current_password' => 'password',
        'recovery_code' => $codes[1],
    ])->assertOk();
    /** @var list<string> $newCodes */
    $newCodes = $regen->json('recovery_codes');

    // Verify our rate limiter works (6th verify attempt within 10 min triggers 429 + audit.two_factor.throttled),
    // then clear limiter to complete the disable flow.
    $this->postJson('/api/v1/me/two-factor/disable', [
        'current_password' => 'password',
        'recovery_code' => $newCodes[0],
    ])->assertStatus(429);

    $this->travel(11)->minutes();

    // Disable 2FA
    $this->postJson('/api/v1/me/two-factor/disable', [
        'current_password' => 'password',
        'recovery_code' => $newCodes[0],
    ])->assertOk();

    // Admin reset
    UserTwoFactorMethod::create([
        'user_id' => $user->id,
        'method' => TwoFactorMethod::Totp,
        'status' => TwoFactorMethodStatus::Active,
        'secret' => $secret,
        'confirmed_at' => now(),
    ]);
    $this->actingAs($admin, 'sanctum');
    $this->postJson("/api/v1/admin/users/{$user->id}/two-factor/reset")->assertOk();

    // Artisan reset
    UserTwoFactorMethod::create([
        'user_id' => $user->id,
        'method' => TwoFactorMethod::Totp,
        'status' => TwoFactorMethodStatus::Active,
        'secret' => $secret,
        'confirmed_at' => now(),
    ]);
    Artisan::call('auth:reset-2fa', ['email' => $user->email, '--force' => true]);

    // Denied while impersonating
    $this->withHeaders($stateful)->postJson('/api/v1/login', [
        'email' => $admin->email,
        'password' => 'password',
    ])->assertOk();
    $this->withHeaders($stateful)->postJson("/api/v1/admin/users/{$user->id}/impersonate")->assertOk();
    $this->withHeaders($stateful)->getJson('/api/v1/me/two-factor')->assertStatus(403);
    Auth::forgetGuards();

    $recordedActions = AuditLog::query()->pluck('action')->all();

    expect($recordedActions)->toContain(
        AuditAction::AuthTwoFactorEnabled->value,
        AuditAction::AuthTwoFactorDisabled->value,
        AuditAction::AuthTwoFactorMethodChanged->value,
        AuditAction::AuthTwoFactorChallengeSucceeded->value,
        AuditAction::AuthTwoFactorChallengeFailed->value,
        AuditAction::AuthTwoFactorThrottled->value,
        AuditAction::AuthTwoFactorEmailCodeSent->value,
        AuditAction::AuthTwoFactorRecoveryCodeUsed->value,
        AuditAction::AuthTwoFactorRecoveryCodesRegenerated->value,
        AuditAction::AuthTwoFactorAdminReset->value,
        AuditAction::AuthTwoFactorArtisanReset->value,
        AuditAction::AuthTwoFactorDenied->value,
    );
});

test('audit seal, verify, and pseudonymise succeed for user with 2fa audit entries', function () {
    $user = User::factory()->create();
    $this->actingAs($user, 'sanctum');

    $setup = $this->postJson('/api/v1/me/two-factor/totp/setup', ['current_password' => 'password'])->assertOk();
    $secret = (string) $setup->json('manual_key');
    $code = app(Google2FA::class)->getCurrentOtp($secret);
    $this->postJson('/api/v1/me/two-factor/totp/confirm', ['code' => $code])->assertOk();

    expect(Artisan::call('audit:seal'))->toBe(0);
    expect(Artisan::call('audit:verify'))->toBe(0);

    expect(Artisan::call('audit:pseudonymise', ['userId' => $user->id]))->toBe(0);
    expect(Artisan::call('audit:verify'))->toBe(0);
});
