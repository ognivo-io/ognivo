<?php

declare(strict_types=1);

use App\Audit\AuditRedactor;
use App\Mail\TwoFactorCodeMail;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use PragmaRX\Google2FA\Google2FA;
use Tests\Support\SecretLeakHarness;

uses(RefreshDatabase::class);

test('totp secrets, otpauth URIs, QR data URIs, email codes, and recovery codes never leak to logs or audit', function () {
    config(['mail.default' => 'smtp', 'mail.mailers.smtp.host' => 'smtp.example.test', 'mail.mailers.smtp.port' => 587]);
    Mail::fake();

    $harness = SecretLeakHarness::capture();

    try {
        $user = User::factory()->create();
        $this->actingAs($user, 'sanctum');

        $setup = $this->postJson('/api/v1/me/two-factor/totp/setup', [
            'current_password' => 'password',
        ])->assertOk();

        $totpSecret = (string) $setup->json('manual_key');
        $otpauthUri = (string) $setup->json('otpauth_uri');
        $qrSvgDataUri = (string) $setup->json('qr_svg_data_uri');
        $totpCode = app(Google2FA::class)->getCurrentOtp($totpSecret);

        $confirm = $this->postJson('/api/v1/me/two-factor/totp/confirm', [
            'code' => $totpCode,
        ])->assertOk();

        /** @var list<string> $recoveryCodes */
        $recoveryCodes = $confirm->json('recovery_codes');

        // Trigger switch to email and capture the 6-digit email code
        $this->postJson('/api/v1/me/two-factor/switch/start', [
            'target_method' => 'email',
            'current_password' => 'password',
            'recovery_code' => $recoveryCodes[0],
        ])->assertOk();

        $emailCode = '';
        Mail::assertSent(TwoFactorCodeMail::class, function (TwoFactorCodeMail $mail) use (&$emailCode): bool {
            $emailCode = $mail->code;

            return true;
        });

        $this->postJson('/api/v1/me/two-factor/switch/confirm', [
            'code' => $emailCode,
        ])->assertOk();

        // Also assert AuditRedactor scrubs all 2FA keys cleanly
        $redacted = AuditRedactor::clean([
            'totp_secret' => $totpSecret,
            'otpauth_uri' => $otpauthUri,
            'qr_svg_data_uri' => $qrSvgDataUri,
            'recovery_codes' => $recoveryCodes,
            'recovery_code' => $recoveryCodes[1],
            'two_factor_code' => $emailCode,
            'manual_key' => $totpSecret,
            'current_password' => 'password',
            'safe_method' => 'totp',
        ]);

        expect($redacted)->toBe(['safe_method' => 'totp']);

        $harness->assertNoSecretLeaks([
            $totpSecret,
            $otpauthUri,
            $qrSvgDataUri,
            ...$recoveryCodes,
        ]);

        // Verify 6-digit OTPs never appear in audit_logs context or queued jobs
        $auditDump = (string) json_encode(DB::table('audit_logs')->pluck('context')->all());
        expect($auditDump)->not->toContain($totpCode)->not->toContain($emailCode);

        $jobsDump = (string) json_encode(DB::table('jobs')->pluck('payload')->all());
        expect($jobsDump)->not->toContain($emailCode);
    } finally {
        $harness->tearDown();
    }
});
