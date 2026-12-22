<?php

declare(strict_types=1);

use App\Enums\TwoFactor\TwoFactorMethod;
use App\Mail\TwoFactorCodeMail;
use App\Models\User;
use App\Services\TwoFactor\RecoveryCodeManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use PragmaRX\Google2FA\Google2FA;

uses(RefreshDatabase::class);

test('user can setup and confirm TOTP with no-store headers and receive 8 recovery codes once', function () {
    $user = User::factory()->create();
    $this->actingAs($user, 'sanctum');

    // Status initially off
    $this->getJson('/api/v1/me/two-factor')
        ->assertOk()
        ->assertJsonPath('enabled', false)
        ->assertJsonPath('method', null)
        ->assertJsonPath('available_methods.0.method', 'totp')
        ->assertJsonPath('available_methods.0.recommended', true);

    // Wrong password rejected
    $this->postJson('/api/v1/me/two-factor/totp/setup', [
        'current_password' => 'wrong-password',
    ])->assertStatus(422);

    // Start setup
    $setupResponse = $this->postJson('/api/v1/me/two-factor/totp/setup', [
        'current_password' => 'password',
    ])->assertOk();

    expect((string) $setupResponse->headers->get('Cache-Control'))->toContain('no-store');
    $secret = (string) $setupResponse->json('manual_key');
    expect(strlen($secret))->toBe(32);
    expect((string) $setupResponse->json('qr_svg_data_uri'))->toStartWith('data:image/svg+xml;base64,');

    // Confirm with valid code
    $code = app(Google2FA::class)->getCurrentOtp($secret);
    $confirmResponse = $this->postJson('/api/v1/me/two-factor/totp/confirm', [
        'code' => $code,
    ])->assertOk()
        ->assertJsonPath('enabled', true)
        ->assertJsonPath('method', 'totp')
        ->assertJsonPath('recovery_codes_remaining', 8);

    expect((string) $confirmResponse->headers->get('Cache-Control'))->toContain('no-store');
    expect($confirmResponse->json('recovery_codes'))->toHaveCount(8);
});

test('email 2fa setup is rejected when smtp is unconfigured and works when configured', function () {
    $user = User::factory()->create();
    $this->actingAs($user, 'sanctum');

    config(['mail.default' => 'log', 'mail.mailers.smtp.host' => '']);

    $this->postJson('/api/v1/me/two-factor/email/setup', [
        'current_password' => 'password',
    ])->assertStatus(422)
        ->assertJsonPath('code', 'smtp_not_configured');

    config(['mail.default' => 'smtp', 'mail.mailers.smtp.host' => 'smtp.example.test', 'mail.mailers.smtp.port' => 587]);
    Mail::fake();

    $this->postJson('/api/v1/me/two-factor/email/setup', [
        'current_password' => 'password',
    ])->assertOk()->assertJsonPath('method', 'email');

    $sentCode = null;
    Mail::assertSent(TwoFactorCodeMail::class, function (TwoFactorCodeMail $mail) use (&$sentCode): bool {
        $sentCode = $mail->code;

        return true;
    });

    $this->postJson('/api/v1/me/two-factor/email/confirm', [
        'code' => (string) $sentCode,
    ])->assertOk()
        ->assertJsonPath('enabled', true)
        ->assertJsonPath('method', 'email')
        ->assertJsonPath('recovery_codes_remaining', 8);
});

test('switching from totp to email preserves existing recovery codes (Google 2SV model)', function () {
    config(['mail.default' => 'smtp', 'mail.mailers.smtp.host' => 'smtp.example.test', 'mail.mailers.smtp.port' => 587]);
    Mail::fake();

    $user = User::factory()->create();
    $this->actingAs($user, 'sanctum');

    // Enable TOTP
    $setup = $this->postJson('/api/v1/me/two-factor/totp/setup', ['current_password' => 'password'])->assertOk();
    $secret = (string) $setup->json('manual_key');
    $confirm = $this->postJson('/api/v1/me/two-factor/totp/confirm', [
        'code' => app(Google2FA::class)->getCurrentOtp($secret),
    ])->assertOk();
    /** @var list<string> $originalRecoveryCodes */
    $originalRecoveryCodes = $confirm->json('recovery_codes');

    // Start switch to Email using a recovery code
    $this->postJson('/api/v1/me/two-factor/switch/start', [
        'target_method' => TwoFactorMethod::Email->value,
        'current_password' => 'password',
        'recovery_code' => $originalRecoveryCodes[0],
    ])->assertOk()->assertJsonPath('target_method', 'email');

    // Old method (TOTP) must still be active until Step 2 completes
    $this->getJson('/api/v1/me/two-factor')
        ->assertOk()
        ->assertJsonPath('method', 'totp')
        ->assertJsonPath('pending_method', 'email');

    $sentCode = null;
    Mail::assertSent(TwoFactorCodeMail::class, function (TwoFactorCodeMail $mail) use (&$sentCode): bool {
        $sentCode = $mail->code;

        return true;
    });

    // Confirm switch
    $this->postJson('/api/v1/me/two-factor/switch/confirm', [
        'code' => (string) $sentCode,
    ])->assertOk()
        ->assertJsonPath('enabled', true)
        ->assertJsonPath('method', 'email');

    // Unused recovery codes from before the switch remain valid (7 left since 1 was used in switch/start)
    expect(app(RecoveryCodeManager::class)->remainingCount($user))->toBe(7);
    expect(app(RecoveryCodeManager::class)->consume($user, $originalRecoveryCodes[1]))->toBeTrue();
    expect(app(RecoveryCodeManager::class)->remainingCount($user))->toBe(6);
});

test('user can regenerate recovery codes and disable 2fa with password and valid factor', function () {
    $user = User::factory()->create();
    $this->actingAs($user, 'sanctum');

    $setup = $this->postJson('/api/v1/me/two-factor/totp/setup', ['current_password' => 'password'])->assertOk();
    $secret = (string) $setup->json('manual_key');
    $confirm = $this->postJson('/api/v1/me/two-factor/totp/confirm', [
        'code' => app(Google2FA::class)->getCurrentOtp($secret),
    ])->assertOk();
    /** @var list<string> $oldCodes */
    $oldCodes = $confirm->json('recovery_codes');

    // Regenerate using old recovery code #0
    $regen = $this->postJson('/api/v1/me/two-factor/recovery-codes/regenerate', [
        'current_password' => 'password',
        'recovery_code' => $oldCodes[0],
    ])->assertOk()->assertJsonPath('recovery_codes_remaining', 8);

    /** @var list<string> $newCodes */
    $newCodes = $regen->json('recovery_codes');
    expect($newCodes)->toHaveCount(8);

    // Disable using new recovery code #0
    $this->postJson('/api/v1/me/two-factor/disable', [
        'current_password' => 'password',
        'recovery_code' => $newCodes[0],
    ])->assertOk()
        ->assertJsonPath('enabled', false)
        ->assertJsonPath('method', null);

    expect($user->fresh()?->hasTwoFactorEnabled())->toBeFalse();
    expect(app(RecoveryCodeManager::class)->remainingCount($user))->toBe(0);
});
