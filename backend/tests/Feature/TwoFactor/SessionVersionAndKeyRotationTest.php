<?php

declare(strict_types=1);

use App\Enums\TwoFactor\TwoFactorMethod;
use App\Enums\TwoFactor\TwoFactorMethodStatus;
use App\Models\User;
use App\Models\UserTwoFactorMethod;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Encryption\Encrypter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

test('user_two_factor_methods enforces at most one active method per user', function () {
    $user = User::factory()->create();

    UserTwoFactorMethod::create([
        'user_id' => $user->id,
        'method' => TwoFactorMethod::Totp,
        'status' => TwoFactorMethodStatus::Active,
        'secret' => 'JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP',
        'confirmed_at' => now(),
    ]);

    expect(fn () => UserTwoFactorMethod::create([
        'user_id' => $user->id,
        'method' => TwoFactorMethod::Email,
        'status' => TwoFactorMethodStatus::Active,
        'confirmed_at' => now(),
    ]))->toThrow(QueryException::class);
});

test('user_two_factor_methods encrypts secret at rest and hides it from serialization', function () {
    $user = User::factory()->create();
    $plaintext = 'JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP';

    $method = UserTwoFactorMethod::create([
        'user_id' => $user->id,
        'method' => TwoFactorMethod::Totp,
        'status' => TwoFactorMethodStatus::Active,
        'secret' => $plaintext,
        'confirmed_at' => now(),
    ]);

    $raw = DB::table('user_two_factor_methods')->where('id', $method->id)->value('secret');

    expect($raw)->toBeString()->not->toBe($plaintext);
    expect($method->fresh()?->secret)->toBe($plaintext);
    expect($method->toArray())->not->toHaveKey('secret');
});

test('incrementing session_version invalidates older sessions while keeping stamped session valid', function () {
    $user = User::factory()->create();
    $stateful = ['Origin' => 'http://localhost'];

    $loginResponse = $this->withHeaders($stateful)->postJson('/api/v1/login', [
        'email' => $user->email,
        'password' => 'password',
    ]);
    $loginResponse->assertOk();

    // Verify stamped session works
    $this->withHeaders($stateful)->getJson('/api/v1/me')->assertOk();

    // Bump session_version to simulate 2FA state change on another device
    $newVersion = $user->bumpSessionVersion();
    expect($newVersion)->toBe(2);

    // Simulate a fresh HTTP request (Laravel reloads the user from the DB per request)
    Auth::forgetGuards();

    // Old session must now be rejected with 401
    $this->withHeaders($stateful)->getJson('/api/v1/me')->assertStatus(401);

    // A fresh login stamps the new version and works
    $this->withHeaders($stateful)->postJson('/api/v1/login', [
        'email' => $user->email,
        'password' => 'password',
    ])->assertOk();

    $this->withHeaders($stateful)->getJson('/api/v1/me')->assertOk();
});

test('app:reencrypt-secrets detects and re-encrypts UserTwoFactorMethod secret on APP_KEY rotation', function () {
    $user = User::factory()->create();
    $plaintext = 'JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP';

    $oldKey = Encrypter::generateKey('AES-256-CBC');
    $newKey = Encrypter::generateKey('AES-256-CBC');

    $oldEncrypter = new Encrypter($oldKey, 'AES-256-CBC');
    $newEncrypter = new Encrypter($newKey, 'AES-256-CBC');
    $newEncrypter->previousKeys([$oldKey]);

    $method = UserTwoFactorMethod::create([
        'user_id' => $user->id,
        'method' => TwoFactorMethod::Totp,
        'status' => TwoFactorMethodStatus::Active,
        'secret' => null,
        'confirmed_at' => now(),
    ]);

    $oldCiphertext = $oldEncrypter->encryptString($plaintext);
    DB::table('user_two_factor_methods')->where('id', $method->id)->update(['secret' => $oldCiphertext]);

    // Swap active encrypter to newKey with oldKey in previousKeys
    $originalEncrypter = Crypt::getFacadeRoot();
    Crypt::swap($newEncrypter);
    Model::encryptUsing($newEncrypter);

    try {
        // Status reports failure while secret is still on previous key
        expect(Artisan::call('app:reencrypt-secrets', ['--status' => true]))->toBe(1);
        expect(Artisan::output())->toContain('UserTwoFactorMethod::secret');

        // Dry run succeeds without mutating database
        expect(Artisan::call('app:reencrypt-secrets', ['--dry-run' => true]))->toBe(0);
        expect(DB::table('user_two_factor_methods')->where('id', $method->id)->value('secret'))->toBe($oldCiphertext);

        // Live rotation re-encrypts the secret
        expect(Artisan::call('app:reencrypt-secrets'))->toBe(0);
        $updatedCiphertext = DB::table('user_two_factor_methods')->where('id', $method->id)->value('secret');
        expect($updatedCiphertext)->not->toBe($oldCiphertext);

        // Status now passes with 0 secrets on previous key
        expect(Artisan::call('app:reencrypt-secrets', ['--status' => true]))->toBe(0);

        // Plaintext matches using only new key (no previous keys)
        $strictNewEncrypter = new Encrypter($newKey, 'AES-256-CBC');
        expect($strictNewEncrypter->decryptString((string) $updatedCiphertext))->toBe($plaintext);
    } finally {
        if ($originalEncrypter !== null) {
            Crypt::swap($originalEncrypter);
        }
        Model::encryptUsing(null);
    }
});
