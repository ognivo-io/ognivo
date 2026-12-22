<?php

declare(strict_types=1);

use App\DTO\TwoFactor\TwoFactorAssertionDTO;
use App\Enums\TwoFactor\EmailCodePurpose;
use App\Exceptions\TwoFactorMailDeliveryException;
use App\Mail\TwoFactorCodeMail;
use App\Models\TwoFactorEmailCode;
use App\Models\User;
use App\Services\TwoFactor\Drivers\EmailCodeDriver;
use App\ValueObjects\TwoFactor\TwoFactorChallengeContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

function enableEnvSmtpForTest(): void
{
    config([
        'mail.default' => 'smtp',
        'mail.mailers.smtp.host' => 'smtp.example.test',
        'mail.mailers.smtp.port' => 587,
    ]);
}

test('email code driver sends synchronously via smtp, verifies once, and binds purpose and email', function () {
    enableEnvSmtpForTest();
    Mail::fake();

    $user = User::factory()->create(['email' => 'alice@example.test']);
    $driver = app(EmailCodeDriver::class);
    $context = new TwoFactorChallengeContext(EmailCodePurpose::Login);

    $meta = $driver->prepareChallenge($user, $context);
    expect($meta->maskedEmail)->toBe('al***@example.test');

    $sentCode = null;
    Mail::assertSent(TwoFactorCodeMail::class, function (TwoFactorCodeMail $mail) use (&$sentCode, $user): bool {
        $sentCode = $mail->code;

        return $mail->hasTo($user->email) && $mail->purpose === EmailCodePurpose::Login;
    });
    expect($sentCode)->toBeString()->toMatch('/^\d{6}$/');

    // Wrong purpose rejected
    $wrongPurpose = new TwoFactorChallengeContext(EmailCodePurpose::SensitiveAction);
    expect($driver->verifyAssertion($user, new TwoFactorAssertionDTO(code: $sentCode), $wrongPurpose))->toBeFalse();

    // Correct purpose succeeds once
    expect($driver->verifyAssertion($user, new TwoFactorAssertionDTO(code: $sentCode), $context))->toBeTrue();

    // Replay fails
    expect($driver->verifyAssertion($user, new TwoFactorAssertionDTO(code: $sentCode), $context))->toBeFalse();
});

test('email code driver carries forward attempts on resend and invalidates old code', function () {
    enableEnvSmtpForTest();
    Mail::fake();

    $user = User::factory()->create();
    $driver = app(EmailCodeDriver::class);
    $context = new TwoFactorChallengeContext(EmailCodePurpose::Login);

    $driver->prepareChallenge($user, $context);
    $firstRecord = TwoFactorEmailCode::query()->where('user_id', $user->id)->latest('id')->firstOrFail();

    // 3 failed attempts
    for ($i = 0; $i < 3; $i++) {
        expect($driver->verifyAssertion($user, new TwoFactorAssertionDTO(code: '000000'), $context))->toBeFalse();
    }

    // Reissue new code — previous invalidated and attempts preserved
    $driver->prepareChallenge($user, $context);
    expect($firstRecord->fresh()?->invalidated_at)->not->toBeNull();

    $secondRecord = TwoFactorEmailCode::query()->where('user_id', $user->id)->latest('id')->firstOrFail();
    expect($secondRecord->id)->not->toBe($firstRecord->id);
    expect($secondRecord->attempts)->toBe(3);

    // 2 more failures exhaust the 5-attempt budget and invalidate the new code
    expect($driver->verifyAssertion($user, new TwoFactorAssertionDTO(code: '000000'), $context))->toBeFalse();
    expect($driver->verifyAssertion($user, new TwoFactorAssertionDTO(code: '000000'), $context))->toBeFalse();
    expect($secondRecord->fresh()?->invalidated_at)->not->toBeNull();
});

test('email code driver throws TwoFactorMailDeliveryException when smtp is not configured', function () {
    config([
        'mail.default' => 'log',
        'mail.mailers.smtp.host' => '',
    ]);

    $user = User::factory()->create();
    $driver = app(EmailCodeDriver::class);
    $context = new TwoFactorChallengeContext(EmailCodePurpose::Login);

    expect(fn () => $driver->prepareChallenge($user, $context))
        ->toThrow(TwoFactorMailDeliveryException::class);
});

test('auth:prune-two-factor-codes deletes old expired/consumed codes and keeps fresh ones', function () {
    $user = User::factory()->create();

    $old = TwoFactorEmailCode::create([
        'user_id' => $user->id,
        'purpose' => EmailCodePurpose::Login,
        'target_email' => $user->email,
        'code_hash' => str_repeat('a', 64),
        'code_salt' => str_repeat('b', 64),
        'attempts' => 0,
        'expires_at' => now()->subHours(26),
        'created_at' => now()->subHours(27),
    ]);

    $fresh = TwoFactorEmailCode::create([
        'user_id' => $user->id,
        'purpose' => EmailCodePurpose::Login,
        'target_email' => $user->email,
        'code_hash' => str_repeat('c', 64),
        'code_salt' => str_repeat('d', 64),
        'attempts' => 0,
        'expires_at' => now()->addMinutes(10),
        'created_at' => now(),
    ]);

    expect(Artisan::call('auth:prune-two-factor-codes'))->toBe(0);
    expect(TwoFactorEmailCode::find($old->id))->toBeNull();
    expect(TwoFactorEmailCode::find($fresh->id))->not->toBeNull();
});
