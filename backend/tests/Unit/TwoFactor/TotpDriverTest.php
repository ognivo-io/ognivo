<?php

declare(strict_types=1);

use App\DTO\TwoFactor\TwoFactorAssertionDTO;
use App\Enums\TwoFactor\EmailCodePurpose;
use App\Enums\TwoFactor\TwoFactorMethod;
use App\Enums\TwoFactor\TwoFactorMethodStatus;
use App\Models\User;
use App\Models\UserTwoFactorMethod;
use App\Services\TwoFactor\Drivers\TotpDriver;
use App\ValueObjects\TwoFactor\TwoFactorChallengeContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PragmaRX\Google2FA\Google2FA;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

test('totp driver generates 32-char base32 secret and local SVG data URI QR code', function () {
    $user = User::factory()->create();
    $driver = app(TotpDriver::class);

    $setup = $driver->generateSetupData($user);

    expect(strlen($setup->secret))->toBe(32);
    expect($setup->manualKey)->toBe($setup->secret);
    expect($setup->otpauthUri)->toStartWith('otpauth://totp/');
    expect($setup->qrSvgDataUri)->toStartWith('data:image/svg+xml;base64,');
    expect(var_export($setup->__debugInfo(), true))->not->toContain($setup->secret);
});

test('totp driver verifies valid code, rejects invalid code, and prevents replay in same time slice', function () {
    $user = User::factory()->create();
    $driver = app(TotpDriver::class);
    $google2fa = app(Google2FA::class);

    $setup = $driver->generateSetupData($user);
    UserTwoFactorMethod::create([
        'user_id' => $user->id,
        'method' => TwoFactorMethod::Totp,
        'status' => TwoFactorMethodStatus::Active,
        'secret' => $setup->secret,
        'confirmed_at' => now(),
    ]);

    $validCode = $google2fa->getCurrentOtp($setup->secret);
    $context = new TwoFactorChallengeContext(EmailCodePurpose::Login, TwoFactorMethodStatus::Active);

    // Invalid code rejected
    expect($driver->verifyAssertion($user, new TwoFactorAssertionDTO(code: '000000'), $context))->toBeFalse();

    // Valid code accepted once
    expect($driver->verifyAssertion($user, new TwoFactorAssertionDTO(code: $validCode), $context))->toBeTrue();

    // Replaying the same code in the same time slice must be rejected
    expect($driver->verifyAssertion($user, new TwoFactorAssertionDTO(code: $validCode), $context))->toBeFalse();
});
