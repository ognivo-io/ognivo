<?php

declare(strict_types=1);

use App\DTO\TwoFactor\TwoFactorAssertionDTO;
use App\Enums\TwoFactor\EmailCodePurpose;
use App\Enums\TwoFactor\TwoFactorMethod;
use App\Enums\TwoFactor\TwoFactorMethodStatus;
use App\Models\User;
use App\Models\UserTwoFactorMethod;
use App\Services\TwoFactor\Drivers\TotpDriver;
use App\Services\TwoFactor\RecoveryCodeManager;
use App\ValueObjects\TwoFactor\TwoFactorChallengeContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use PragmaRX\Google2FA\Google2FA;

uses(RefreshDatabase::class)->group('integration');

test('mysql integration: totp and recovery code replay are rejected atomically', function () {
    $user = User::factory()->create();
    $secret = app(Google2FA::class)->generateSecretKey(32);

    UserTwoFactorMethod::create([
        'user_id' => $user->id,
        'method' => TwoFactorMethod::Totp,
        'status' => TwoFactorMethodStatus::Active,
        'secret' => $secret,
        'confirmed_at' => now(),
    ]);

    $totpDriver = app(TotpDriver::class);
    $code = app(Google2FA::class)->getCurrentOtp($secret);
    $ctx = new TwoFactorChallengeContext(EmailCodePurpose::Login, TwoFactorMethodStatus::Active);

    expect($totpDriver->verifyAssertion($user, new TwoFactorAssertionDTO(code: $code), $ctx))->toBeTrue();
    expect($totpDriver->verifyAssertion($user, new TwoFactorAssertionDTO(code: $code), $ctx))->toBeFalse();

    $manager = app(RecoveryCodeManager::class);
    $batch = $manager->regenerateBatch($user);

    expect($manager->consume($user, $batch->codes[0]))->toBeTrue();
    expect($manager->consume($user, $batch->codes[0]))->toBeFalse();
});

test('mysql integration: audit seal and verify pass on 2fa events', function () {
    $user = User::factory()->create();
    $this->actingAs($user, 'sanctum');

    $setup = $this->postJson('/api/v1/me/two-factor/totp/setup', ['current_password' => 'password'])->assertOk();
    $secret = (string) $setup->json('manual_key');
    $code = app(Google2FA::class)->getCurrentOtp($secret);
    $this->postJson('/api/v1/me/two-factor/totp/confirm', ['code' => $code])->assertOk();

    expect(Artisan::call('audit:seal'))->toBe(0);
    expect(Artisan::call('audit:verify'))->toBe(0);
});
