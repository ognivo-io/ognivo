<?php

declare(strict_types=1);

use App\Enums\Auth\TokenAbility;
use App\Models\ServiceToken;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

test('service token generation creates hashed token with prefix and metadata', function (): void {
    $admin = User::factory()->create();

    $result = ServiceToken::generate(
        name: 'FOSSBilling Production',
        abilities: [TokenAbility::VmsRead->value, TokenAbility::VmsProvision->value],
        expiresAt: now()->addDays(30),
        creator: $admin,
        description: 'Primary billing integration',
        rateLimitPerMinute: 120,
    );

    $token = $result['token'];
    $plainText = $result['plain_text_token'];

    expect($plainText)->toStartWith('srv_')
        ->and($token->token_prefix)->toBe(substr($plainText, 0, 12))
        ->and($token->description)->toBe('Primary billing integration')
        ->and($token->rate_limit_per_minute)->toBe(120)
        ->and($token->isValid())->toBeTrue()
        ->and($token->isRevoked())->toBeFalse()
        ->and($token->isExpired())->toBeFalse()
        ->and(ServiceToken::findByPlainText($plainText)?->id)->toBe($token->id);
});

test('revoked or expired service tokens fail lookup and validity checks', function (): void {
    $admin = User::factory()->create();

    $generated = ServiceToken::generate(
        name: 'WHMCS Staging',
        abilities: [TokenAbility::VmsRead->value],
        creator: $admin,
    );

    $token = $generated['token'];
    $plainText = $generated['plain_text_token'];

    $token->revoke($admin);

    expect($token->isRevoked())->toBeTrue()
        ->and($token->isValid())->toBeFalse()
        ->and($token->revoked_by_user_id)->toBe($admin->id)
        ->and(ServiceToken::findByPlainText($plainText))->toBeNull();

    $expired = ServiceToken::generate(
        name: 'Expired Integration',
        abilities: [TokenAbility::PlansRead->value],
        expiresAt: now()->subMinute(),
    );

    expect($expired['token']->isExpired())->toBeTrue()
        ->and($expired['token']->isValid())->toBeFalse()
        ->and(ServiceToken::findByPlainText($expired['plain_text_token']))->toBeNull();
});

test('token ability enum exposes expected external integration scopes', function (): void {
    $values = TokenAbility::values();

    expect($values)->toContain(
        'users:read',
        'users:write',
        'plans:read',
        'vms:read',
        'vms:provision',
        'vms:lifecycle',
        'vms:plan_change',
        'vms:access',
        'snapshots:read',
        'snapshots:write',
        'metrics:read',
    )->not->toContain('*');
});
