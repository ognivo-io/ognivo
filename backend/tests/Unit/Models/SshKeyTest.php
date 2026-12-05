<?php

declare(strict_types=1);

use App\Models\SshKey;
use App\Models\User;
use App\Models\VirtualMachine;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

it('creates a valid ssh-ed25519 key via factory and resolves user and virtual machine relationships', function (): void {
    $user = User::factory()->create();
    $sshKey = SshKey::factory()->create([
        'user_id' => $user->id,
        'name' => 'laptop-ed25519',
    ]);
    $vm = VirtualMachine::factory()->create([
        'user_id' => $user->id,
    ]);

    $vm->sshKeys()->attach($sshKey->id);

    $freshKey = $sshKey->fresh();
    expect($freshKey)->not->toBeNull();
    assert($freshKey instanceof SshKey);

    expect($freshKey->user_id)->toBe($user->id)
        ->and($freshKey->name)->toBe('laptop-ed25519')
        ->and($freshKey->public_key)->toMatch('/^ssh-ed25519 AAAA[A-Za-z0-9+\/=]+( .+)?$/')
        ->and($freshKey->fingerprint)->toStartWith('SHA256:')
        ->and($freshKey->user->is($user))->toBeTrue()
        ->and($freshKey->virtualMachines)->toHaveCount(1)
        ->and($freshKey->virtualMachines->first()?->is($vm))->toBeTrue()
        ->and($user->sshKeys)->toHaveCount(1)
        ->and($user->sshKeys->first()?->is($freshKey))->toBeTrue()
        ->and($vm->sshKeys)->toHaveCount(1)
        ->and($vm->sshKeys->first()?->is($freshKey))->toBeTrue();
});

it('enforces a unique constraint on user_id and fingerprint while allowing the same fingerprint for another user', function (): void {
    $userA = User::factory()->create();
    $userB = User::factory()->create();

    $keyA = SshKey::factory()->create([
        'user_id' => $userA->id,
    ]);

    $keyB = SshKey::factory()->create([
        'user_id' => $userB->id,
        'public_key' => $keyA->public_key,
        'fingerprint' => $keyA->fingerprint,
    ]);

    expect($keyB->fingerprint)->toBe($keyA->fingerprint);

    expect(fn (): SshKey => SshKey::factory()->create([
        'user_id' => $userA->id,
        'public_key' => $keyA->public_key,
        'fingerprint' => $keyA->fingerprint,
    ]))->toThrow(UniqueConstraintViolationException::class);
});

it('cascades deletion of ssh_key_vm pivot records when an ssh key is deleted', function (): void {
    $user = User::factory()->create();
    $sshKey = SshKey::factory()->create(['user_id' => $user->id]);
    $vm = VirtualMachine::factory()->create(['user_id' => $user->id]);

    $sshKey->virtualMachines()->attach($vm->id);

    expect(DB::table('ssh_key_vm')->where('ssh_key_id', $sshKey->id)->count())->toBe(1);

    $sshKey->delete();

    expect(DB::table('ssh_key_vm')->where('ssh_key_id', $sshKey->id)->count())->toBe(0)
        ->and($vm->sshKeys()->count())->toBe(0);
});
