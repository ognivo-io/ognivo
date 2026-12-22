<?php

declare(strict_types=1);

use App\Models\User;
use App\Models\UserTwoFactorRecoveryCode;
use App\Services\TwoFactor\RecoveryCodeManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

test('recovery code manager generates 8 formatted hashed codes and hides plaintext in debug info', function () {
    $user = User::factory()->create();
    $manager = app(RecoveryCodeManager::class);

    $batch = $manager->regenerateBatch($user);

    expect($batch->count())->toBe(8);
    expect($manager->remainingCount($user))->toBe(8);

    foreach ($batch->codes as $code) {
        expect($code)->toMatch('/^[0-9A-HJKMNP-TV-Z]{4}-[0-9A-HJKMNP-TV-Z]{4}-[0-9A-HJKMNP-TV-Z]{4}$/');
    }

    $stored = UserTwoFactorRecoveryCode::query()->where('user_id', $user->id)->get();
    expect($stored)->toHaveCount(8);

    foreach ($stored as $idx => $row) {
        expect($row->code_hash)->not->toBe($batch->codes[$idx]);
        expect(Hash::check($manager->normalize($batch->codes[$idx]), $row->code_hash))->toBeTrue();
    }

    expect(var_export($batch->__debugInfo(), true))->toContain('REDACTED');
});

test('recovery code manager normalizes input, consumes atomically, and rejects reuse', function () {
    $user = User::factory()->create();
    $manager = app(RecoveryCodeManager::class);

    $batch = $manager->regenerateBatch($user);
    $code = $batch->codes[0];
    $messyInput = '  '.strtolower(str_replace('-', ' ', $code)).'  ';

    expect($manager->consume($user, $messyInput))->toBeTrue();
    expect($manager->remainingCount($user))->toBe(7);

    // Replay must fail
    expect($manager->consume($user, $code))->toBeFalse();
    expect($manager->remainingCount($user))->toBe(7);

    // Wrong code must fail
    expect($manager->consume($user, '0000-0000-0000'))->toBeFalse();
});

test('regenerating recovery codes replaces the previous batch', function () {
    $user = User::factory()->create();
    $manager = app(RecoveryCodeManager::class);

    $first = $manager->regenerateBatch($user);
    $second = $manager->regenerateBatch($user);

    expect($manager->consume($user, $first->codes[0]))->toBeFalse();
    expect($manager->consume($user, $second->codes[0]))->toBeTrue();
    expect($manager->remainingCount($user))->toBe(7);
});
