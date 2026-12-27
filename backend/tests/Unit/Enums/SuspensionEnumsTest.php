<?php

declare(strict_types=1);

use App\Enums\SuspensionSource;
use App\Enums\User\UserStatusReason;
use App\Enums\Vm\VmLockScope;
use App\Enums\Vm\VmSuspensionReason;

test('SuspensionSource exposes expected backed values', function (): void {
    expect(array_column(SuspensionSource::cases(), 'value'))->toBe([
        'admin',
        'external',
        'system',
    ]);
});

test('VmSuspensionReason exposes expected backed values and classification helpers', function (): void {
    expect(array_column(VmSuspensionReason::cases(), 'value'))->toBe([
        'unpaid',
        'abuse',
        'security',
        'manual',
        'account_suspended',
    ]);

    expect(VmSuspensionReason::assignableValues())->toBe([
        'unpaid',
        'abuse',
        'security',
        'manual',
    ]);
});

test('UserStatusReason exposes expected backed values and external reactivation restrictions', function (): void {
    expect(array_column(UserStatusReason::cases(), 'value'))->toBe([
        'unpaid',
        'abuse',
        'security',
        'manual',
    ]);

    expect(UserStatusReason::Unpaid->isRestrictedFromExternalReactivation())->toBeFalse()
        ->and(UserStatusReason::Manual->isRestrictedFromExternalReactivation())->toBeFalse()
        ->and(UserStatusReason::Abuse->isRestrictedFromExternalReactivation())->toBeTrue()
        ->and(UserStatusReason::Security->isRestrictedFromExternalReactivation())->toBeTrue();
});

test('VmLockScope exposes expected backed values, priorities, and admin removable values', function (): void {
    expect(array_column(VmLockScope::cases(), 'value'))->toBe([
        'admin',
        'external',
        'account',
    ])
        ->and(VmLockScope::Admin->priority())->toBeLessThan(VmLockScope::Account->priority())
        ->and(VmLockScope::Account->priority())->toBeLessThan(VmLockScope::External->priority())
        ->and(VmLockScope::adminRemovableValues())->toBe(['admin', 'external', 'all']);
});
