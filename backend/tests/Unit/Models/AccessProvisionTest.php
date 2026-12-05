<?php

declare(strict_types=1);

use App\Enums\Vm\AccessMethod;
use App\Enums\Vm\AccessStatus;
use App\Models\AccessProvision;
use App\Models\User;
use App\Models\VirtualMachine;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

it('encrypts hashed_password at rest, hides it from serialization, and resolves vm relation', function (): void {
    $user = User::factory()->create();
    $vm = VirtualMachine::factory()->create(['user_id' => $user->id]);

    $plaintextHash = '$6$rounds=5000$saltsalt$hashedpasswordpayloadvalue';
    $expiresAt = Carbon::now()->addMinutes(15)->startOfSecond();

    $provision = AccessProvision::query()->create([
        'vm_id' => $vm->id,
        'credential_revision' => 2,
        'hashed_password' => $plaintextHash,
        'expires_at' => $expiresAt,
    ]);

    $rawStoredValue = DB::table('access_provisions')
        ->where('id', $provision->id)
        ->value('hashed_password');

    expect($rawStoredValue)->toBeString()
        ->and($rawStoredValue)->not->toBe($plaintextHash);

    $fresh = $provision->fresh();
    expect($fresh)->not->toBeNull();
    assert($fresh instanceof AccessProvision);

    expect($fresh->vm_id)->toBe($vm->id)
        ->and($fresh->credential_revision)->toBe(2)
        ->and($fresh->hashed_password)->toBe($plaintextHash)
        ->and($fresh->expires_at)->toBeInstanceOf(Carbon::class)
        ->and($fresh->expires_at->equalTo($expiresAt))->toBeTrue()
        ->and($fresh->consumed_at)->toBeNull()
        ->and($fresh->vm->is($vm))->toBeTrue();

    $serialized = $fresh->toArray();
    expect($serialized)->not->toHaveKey('hashed_password')
        ->and($fresh->toJson())->not->toContain($plaintextHash);
});

it('checks expiration and consumption helpers and clears secret via clearSecret', function (): void {
    $vm = VirtualMachine::factory()->create();

    $active = AccessProvision::query()->create([
        'vm_id' => $vm->id,
        'credential_revision' => 1,
        'hashed_password' => '$6$saltsalt$activehash',
        'expires_at' => Carbon::now()->addMinutes(10),
        'consumed_at' => null,
    ]);

    $expired = AccessProvision::query()->create([
        'vm_id' => $vm->id,
        'credential_revision' => 2,
        'hashed_password' => '$6$saltsalt$expiredhash',
        'expires_at' => Carbon::now()->subMinute(),
        'consumed_at' => null,
    ]);

    expect($active->isExpired())->toBeFalse()
        ->and($active->isConsumed())->toBeFalse()
        ->and($expired->isExpired())->toBeTrue()
        ->and($expired->isConsumed())->toBeFalse();

    $active->clearSecret();
    $freshActive = $active->fresh();
    expect($freshActive)->not->toBeNull();
    assert($freshActive instanceof AccessProvision);

    expect($freshActive->hashed_password)->toBeNull()
        ->and($freshActive->consumed_at)->toBeInstanceOf(Carbon::class)
        ->and($freshActive->isConsumed())->toBeTrue()
        ->and(DB::table('access_provisions')->where('id', $active->id)->value('hashed_password'))->toBeNull();

    $presetConsumedAt = $freshActive->consumed_at->copy()->subMinutes(5)->startOfSecond();
    $freshActive->update([
        'hashed_password' => '$6$saltsalt$rehydrated',
        'consumed_at' => $presetConsumedAt,
    ]);

    $freshActive->clearSecret();
    $rechecked = $freshActive->fresh();
    expect($rechecked)->not->toBeNull();
    assert($rechecked instanceof AccessProvision);

    expect($rechecked->hashed_password)->toBeNull()
        ->and($rechecked->consumed_at?->equalTo($presetConsumedAt))->toBeTrue();
});

it('casts virtual machine access attributes, sets factory defaults, and resolves access provision relations', function (): void {
    $appliedAt = Carbon::now()->startOfSecond();
    $vmDefault = VirtualMachine::factory()->create();

    expect($vmDefault->access_method)->toBe(AccessMethod::Exec)
        ->and($vmDefault->access_status)->toBe(AccessStatus::Applied)
        ->and($vmDefault->credential_revision)->toBe(1);

    $vm = VirtualMachine::factory()->create([
        'access_method' => AccessMethod::CloudInit,
        'access_status' => AccessStatus::AppliedUnverified,
        'access_progress' => ['stage' => 'agent_check', 'attempt' => 2],
        'access_applied_at' => $appliedAt,
        'access_error' => 'agent_timeout',
        'default_user' => 'ubuntu',
        'credential_revision' => 3,
        'access_warnings' => ['guest_agent_unavailable'],
    ]);

    $first = AccessProvision::query()->create([
        'vm_id' => $vm->id,
        'credential_revision' => 1,
        'hashed_password' => '$6$salt$first',
        'expires_at' => Carbon::now()->addMinutes(5),
    ]);

    $latest = AccessProvision::query()->create([
        'vm_id' => $vm->id,
        'credential_revision' => 3,
        'hashed_password' => '$6$salt$latest',
        'expires_at' => Carbon::now()->addMinutes(15),
    ]);

    $freshVm = $vm->fresh();
    expect($freshVm)->not->toBeNull();
    assert($freshVm instanceof VirtualMachine);

    expect($freshVm->access_method)->toBe(AccessMethod::CloudInit)
        ->and($freshVm->access_status)->toBe(AccessStatus::AppliedUnverified)
        ->and($freshVm->access_progress)->toBe(['stage' => 'agent_check', 'attempt' => 2])
        ->and($freshVm->access_applied_at)->toBeInstanceOf(Carbon::class)
        ->and($freshVm->access_applied_at?->equalTo($appliedAt))->toBeTrue()
        ->and($freshVm->access_error)->toBe('agent_timeout')
        ->and($freshVm->default_user)->toBe('ubuntu')
        ->and($freshVm->credential_revision)->toBe(3)
        ->and($freshVm->access_warnings)->toBe(['guest_agent_unavailable'])
        ->and($freshVm->accessProvisions)->toHaveCount(2)
        ->and($freshVm->accessProvisions->pluck('id')->all())->toBe([$first->id, $latest->id])
        ->and($freshVm->latestAccessProvision?->is($latest))->toBeTrue();

    $freshVm->delete();
    expect(AccessProvision::query()->where('vm_id', $vm->id)->count())->toBe(0);
});
