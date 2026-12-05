<?php

declare(strict_types=1);

use App\Enums\Image\SshServerMode;
use App\Enums\Vm\AccessMethod;
use App\Enums\Vm\AccessStatus;
use App\Events\VirtualMachineStatusUpdated;
use App\Http\Resources\VirtualMachineResource;
use App\Models\AccessProvision;
use App\Models\Image;
use App\Models\ImageTypeProfile;
use App\Models\SshKey;
use App\Models\User;
use App\Models\VirtualMachine;
use App\States\Vm\Running;
use App\States\Vm\Stopped;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

function resolveVmResource(VirtualMachine $vm): array
{
    /** @var array<string, mixed> $resolved */
    $resolved = (new VirtualMachineResource($vm))->resolve(Request::create('/'));

    return $resolved;
}

it('exposes access fields, ssh key summaries, and never exposes credential secrets', function (): void {
    $user = User::factory()->create();
    $image = Image::factory()->create();
    ImageTypeProfile::factory()->forContainer()->create([
        'image_id' => $image->id,
        'ssh_server' => SshServerMode::Install,
    ]);

    $appliedAt = Carbon::parse('2026-12-04T12:00:00Z');
    $vm = VirtualMachine::factory()->create([
        'user_id' => $user->id,
        'instance_type' => 'container',
        'os_image' => $image->name,
        'status' => Running::class,
        'access_method' => AccessMethod::Exec,
        'access_status' => AccessStatus::AppliedUnverified,
        'access_error' => null,
        'access_warnings' => ['ssh_install_failed'],
        'access_applied_at' => $appliedAt,
        'default_user' => 'root',
        'credential_revision' => 3,
    ]);

    $key = SshKey::factory()->create([
        'user_id' => $user->id,
        'name' => 'Workstation',
    ]);
    $vm->sshKeys()->attach($key->id);

    AccessProvision::query()->create([
        'vm_id' => $vm->id,
        'credential_revision' => 3,
        'hashed_password' => '$6$rounds=5000$saltsalt$hashedsecretvalue',
        'expires_at' => Carbon::now()->addMinutes(30),
    ]);

    // Without sshKeys loaded, ssh_keys must be omitted.
    $withoutKeys = resolveVmResource($vm->fresh());
    expect($withoutKeys)->not->toHaveKey('ssh_keys');

    // With sshKeys and accessProvisions loaded, ssh_keys shows only id/name/fingerprint and secrets are never exposed.
    $loadedVm = $vm->fresh(['sshKeys', 'accessProvisions', 'latestAccessProvision']);
    expect($loadedVm)->not->toBeNull();
    assert($loadedVm instanceof VirtualMachine);

    $payload = resolveVmResource($loadedVm);

    expect($payload['access_method'])->toBe('exec')
        ->and($payload['access_status'])->toBe('applied_unverified')
        ->and($payload['access_error'])->toBeNull()
        ->and($payload['access_warnings'])->toBe(['ssh_install_failed'])
        ->and($payload['access_applied_at'])->toBe($appliedAt->toISOString())
        ->and($payload['default_user'])->toBe('root')
        ->and($payload['credential_revision'])->toBe(3)
        ->and($payload['ssh_keys'])->toBe([
            [
                'id' => $key->id,
                'name' => 'Workstation',
                'fingerprint' => $key->fingerprint,
            ],
        ])
        ->and($payload)->not->toHaveKey('access_provisions')
        ->and($payload)->not->toHaveKey('latest_access_provision')
        ->and($payload)->not->toHaveKey('hashed_password')
        ->and(json_encode($payload))->not->toContain('$hashedsecretvalue')
        ->and(json_encode($payload))->not->toContain($key->public_key);
});

it('computes capabilities for running exec instance', function (): void {
    $image = Image::factory()->create();
    ImageTypeProfile::factory()->forVirtualMachine(hasAgent: true, hasCloudInit: true)->create([
        'image_id' => $image->id,
        'ssh_server' => SshServerMode::Present,
    ]);

    $vm = VirtualMachine::factory()->create([
        'instance_type' => 'virtual-machine',
        'os_image' => $image->name,
        'status' => Running::class,
        'access_method' => AccessMethod::Exec,
        'access_status' => AccessStatus::Applied,
    ]);

    $capabilities = resolveVmResource($vm)['capabilities'];

    expect($capabilities)->toBe([
        'can_reset_password' => true,
        'can_manage_keys' => true,
        'can_retry' => false,
        'unavailable_reason' => null,
        'ssh_server' => 'present',
    ]);
});

it('computes capabilities for cloud_init vm without guest agent', function (): void {
    $image = Image::factory()->create(['name' => 'cloud-only/24.04']);
    ImageTypeProfile::factory()->forVirtualMachine(hasAgent: false, hasCloudInit: true)->create([
        'image_id' => $image->id,
        'ssh_server' => SshServerMode::Present,
    ]);

    $vm = VirtualMachine::factory()->create([
        'instance_type' => 'virtual-machine',
        'os_image' => $image->name,
        'status' => Running::class,
        'access_method' => AccessMethod::CloudInit,
        'access_status' => AccessStatus::Applied,
    ]);

    $capabilities = resolveVmResource($vm)['capabilities'];

    expect($capabilities)->toBe([
        'can_reset_password' => false,
        'can_manage_keys' => false,
        'can_retry' => false,
        'unavailable_reason' => 'no_agent',
        'ssh_server' => 'present',
    ]);
});

it('computes capabilities for stopped instance', function (): void {
    $image = Image::factory()->create(['name' => 'ubuntu/stopped']);
    ImageTypeProfile::factory()->forVirtualMachine(hasAgent: true, hasCloudInit: true)->create([
        'image_id' => $image->id,
        'ssh_server' => SshServerMode::Present,
    ]);

    $vm = VirtualMachine::factory()->create([
        'instance_type' => 'virtual-machine',
        'os_image' => $image->name,
        'status' => Stopped::class,
        'access_method' => AccessMethod::Exec,
        'access_status' => AccessStatus::Failed,
    ]);

    $capabilities = resolveVmResource($vm)['capabilities'];

    expect($capabilities)->toBe([
        'can_reset_password' => false,
        'can_manage_keys' => false,
        'can_retry' => false,
        'unavailable_reason' => 'not_running',
        'ssh_server' => 'present',
    ]);
});

it('computes capabilities for pending access provisioning', function (): void {
    $image = Image::factory()->create();
    ImageTypeProfile::factory()->forContainer()->create([
        'image_id' => $image->id,
        'ssh_server' => SshServerMode::Install,
    ]);

    $vm = VirtualMachine::factory()->create([
        'instance_type' => 'container',
        'os_image' => $image->name,
        'status' => Running::class,
        'access_method' => AccessMethod::Exec,
        'access_status' => AccessStatus::Pending,
    ]);

    $capabilities = resolveVmResource($vm)['capabilities'];

    expect($capabilities)->toBe([
        'can_reset_password' => false,
        'can_manage_keys' => false,
        'can_retry' => false,
        'unavailable_reason' => 'access_pending',
        'ssh_server' => 'install',
    ]);
});

it('disables key management when ssh_server is absent while keeping password reset enabled', function (): void {
    $image = Image::factory()->create(['name' => 'minimal/no-ssh']);
    ImageTypeProfile::factory()->forContainer()->create([
        'image_id' => $image->id,
        'ssh_server' => SshServerMode::Absent,
    ]);

    $vm = VirtualMachine::factory()->create([
        'instance_type' => 'container',
        'os_image' => $image->name,
        'status' => Running::class,
        'access_method' => AccessMethod::Exec,
        'access_status' => AccessStatus::Applied,
    ]);

    $capabilities = resolveVmResource($vm)['capabilities'];

    expect($capabilities)->toBe([
        'can_reset_password' => true,
        'can_manage_keys' => false,
        'can_retry' => false,
        'unavailable_reason' => null,
        'ssh_server' => 'absent',
    ]);
});

it('enables can_retry on running instance with failed access_status', function (): void {
    $image = Image::factory()->create(['name' => 'debian/retry']);
    ImageTypeProfile::factory()->forContainer()->create([
        'image_id' => $image->id,
        'ssh_server' => SshServerMode::Present,
    ]);

    $vm = VirtualMachine::factory()->create([
        'instance_type' => 'container',
        'os_image' => $image->name,
        'status' => Running::class,
        'access_method' => AccessMethod::Exec,
        'access_status' => AccessStatus::Failed,
        'access_error' => 'agent_unavailable',
    ]);

    $payload = resolveVmResource($vm);

    expect($payload['access_status'])->toBe('failed')
        ->and($payload['access_error'])->toBe('agent_unavailable')
        ->and($payload['capabilities'])->toBe([
            'can_reset_password' => true,
            'can_manage_keys' => true,
            'can_retry' => true,
            'unavailable_reason' => null,
            'ssh_server' => 'present',
        ]);
});

it('includes access_status, access_error, and access_warnings in VirtualMachineStatusUpdated broadcasts without secrets', function (): void {
    $vm = VirtualMachine::factory()->create([
        'status' => Running::class,
        'access_method' => AccessMethod::Exec,
        'access_status' => AccessStatus::Failed,
        'access_error' => 'ssh_install_failed',
        'access_warnings' => ['ssh_install_failed'],
    ]);

    AccessProvision::query()->create([
        'vm_id' => $vm->id,
        'credential_revision' => 1,
        'hashed_password' => '$6$rounds=5000$saltsalt$broadcastsecret',
        'expires_at' => Carbon::now()->addMinutes(30),
    ]);

    $deltaEvent = new VirtualMachineStatusUpdated($vm, isDelta: true);
    expect($deltaEvent->vm['access_status'])->toBe('failed')
        ->and($deltaEvent->vm['access_error'])->toBe('ssh_install_failed')
        ->and($deltaEvent->vm['access_warnings'])->toBe(['ssh_install_failed'])
        ->and($deltaEvent->vm)->not->toHaveKey('access_provisions')
        ->and(json_encode($deltaEvent->vm))->not->toContain('$broadcastsecret');

    $fullEvent = new VirtualMachineStatusUpdated($vm, isDelta: false);
    expect($fullEvent->vm['access_status'])->toBe('failed')
        ->and($fullEvent->vm['access_error'])->toBe('ssh_install_failed')
        ->and($fullEvent->vm['access_warnings'])->toBe(['ssh_install_failed'])
        ->and($fullEvent->vm)->not->toHaveKey('access_provisions')
        ->and(json_encode($fullEvent->vm))->not->toContain('$broadcastsecret');
});
