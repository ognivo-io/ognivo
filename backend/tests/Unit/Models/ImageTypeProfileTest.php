<?php

declare(strict_types=1);

use App\Enums\Image\CapabilitiesSource;
use App\Enums\Image\SshServerMode;
use App\Enums\Vm\InstanceType;
use App\Models\Image;
use App\Models\ImageTypeProfile;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

it('casts enums, booleans, integer, and json metadata on image type profiles', function (): void {
    $image = Image::factory()->create();

    $profile = ImageTypeProfile::factory()->create([
        'image_id' => $image->id,
        'instance_type' => 'virtual-machine',
        'has_cloud_init' => true,
        'cloud_init_alias_override' => 'ubuntu/24.04/cloud',
        'has_agent' => true,
        'agent_requires_cdrom' => true,
        'ssh_server' => SshServerMode::Present,
        'default_user' => 'ubuntu',
        'capabilities_source' => CapabilitiesSource::Discovered,
        'discovered_metadata' => ['arch' => 'x86_64', 'serial' => '20261204'],
    ]);

    $fresh = $profile->fresh();
    expect($fresh)->not->toBeNull();
    assert($fresh instanceof ImageTypeProfile);

    expect($fresh->image_id)->toBe($image->id)
        ->and($fresh->instance_type)->toBe(InstanceType::VirtualMachine)
        ->and($fresh->has_cloud_init)->toBeTrue()
        ->and($fresh->cloud_init_alias_override)->toBe('ubuntu/24.04/cloud')
        ->and($fresh->has_agent)->toBeTrue()
        ->and($fresh->agent_requires_cdrom)->toBeTrue()
        ->and($fresh->ssh_server)->toBe(SshServerMode::Present)
        ->and($fresh->default_user)->toBe('ubuntu')
        ->and($fresh->capabilities_source)->toBe(CapabilitiesSource::Discovered)
        ->and($fresh->discovered_metadata)->toBe(['arch' => 'x86_64', 'serial' => '20261204'])
        ->and($fresh->image->is($image))->toBeTrue();
});

it('enforces a unique constraint on image_id and instance_type', function (): void {
    $image = Image::factory()->create();

    ImageTypeProfile::factory()->forContainer()->create(['image_id' => $image->id]);

    expect(fn (): ImageTypeProfile => ImageTypeProfile::factory()->forContainer()->create(['image_id' => $image->id]))
        ->toThrow(UniqueConstraintViolationException::class);
});

it('resolves profiles and normalizes vm alias in Image::profileForType', function (): void {
    $image = Image::factory()->withProfiles([
        'virtual-machine' => ['default_user' => 'ubuntu'],
    ])->create();

    expect($image->profiles()->count())->toBe(2);

    // Lazy query path
    $containerProfile = $image->profileForType('container');
    $vmProfile = $image->profileForType('virtual-machine');
    $vmAliasProfile = $image->profileForType('vm');
    $missingProfile = $image->profileForType('unknown-type');

    expect($containerProfile)->not->toBeNull()
        ->and($containerProfile?->instance_type)->toBe(InstanceType::Container)
        ->and($vmProfile)->not->toBeNull()
        ->and($vmProfile?->instance_type)->toBe(InstanceType::VirtualMachine)
        ->and($vmProfile?->default_user)->toBe('ubuntu')
        ->and($vmAliasProfile?->is($vmProfile))->toBeTrue()
        ->and($missingProfile)->toBeNull();

    // Eager-loaded relation path
    $eagerImage = Image::with('profiles')->findOrFail($image->id);
    expect($eagerImage->relationLoaded('profiles'))->toBeTrue()
        ->and($eagerImage->profileForType('container')?->instance_type)->toBe(InstanceType::Container)
        ->and($eagerImage->profileForType('vm')?->instance_type)->toBe(InstanceType::VirtualMachine)
        ->and($eagerImage->profileForType('missing'))->toBeNull();
});

it('computes Spec 5.4 derived capability helpers for containers and virtual machines', function (): void {
    $container = ImageTypeProfile::factory()->forContainer()->make();
    expect($container->canExec())->toBeTrue()
        ->and($container->initialAccessMethod())->toBe('exec')
        ->and($container->supportsPostCreateAccess())->toBeTrue()
        ->and($container->isUsable())->toBeTrue();

    $containerUnknown = ImageTypeProfile::factory()->forContainer()->make([
        'capabilities_source' => CapabilitiesSource::Unknown,
    ]);
    expect($containerUnknown->canExec())->toBeTrue()
        ->and($containerUnknown->isUsable())->toBeFalse();

    $vmAgentAndCloudInit = ImageTypeProfile::factory()->forVirtualMachine(hasAgent: true, hasCloudInit: true)->make();
    expect($vmAgentAndCloudInit->canExec())->toBeTrue()
        ->and($vmAgentAndCloudInit->initialAccessMethod())->toBe('exec')
        ->and($vmAgentAndCloudInit->supportsPostCreateAccess())->toBeTrue()
        ->and($vmAgentAndCloudInit->isUsable())->toBeTrue();

    $vmAgentOnly = ImageTypeProfile::factory()->forVirtualMachine(hasAgent: true, hasCloudInit: false)->make();
    expect($vmAgentOnly->canExec())->toBeTrue()
        ->and($vmAgentOnly->initialAccessMethod())->toBe('exec')
        ->and($vmAgentOnly->supportsPostCreateAccess())->toBeTrue()
        ->and($vmAgentOnly->isUsable())->toBeTrue();

    $vmCloudInitOnly = ImageTypeProfile::factory()->forVirtualMachine(hasAgent: false, hasCloudInit: true)->make();
    expect($vmCloudInitOnly->canExec())->toBeFalse()
        ->and($vmCloudInitOnly->initialAccessMethod())->toBe('cloud_init')
        ->and($vmCloudInitOnly->supportsPostCreateAccess())->toBeFalse()
        ->and($vmCloudInitOnly->isUsable())->toBeTrue();

    $vmNeither = ImageTypeProfile::factory()->forVirtualMachine(hasAgent: false, hasCloudInit: false)->make();
    expect($vmNeither->canExec())->toBeFalse()
        ->and($vmNeither->initialAccessMethod())->toBe('none')
        ->and($vmNeither->supportsPostCreateAccess())->toBeFalse()
        ->and($vmNeither->isUsable())->toBeFalse();

    $vmUnknown = ImageTypeProfile::factory()->forVirtualMachine(hasAgent: true, hasCloudInit: true)->make([
        'capabilities_source' => CapabilitiesSource::Unknown,
    ]);
    expect($vmUnknown->isUsable())->toBeFalse();
});

it('seeds default alpine 3.21 image and capability profiles in testing defaults', function (): void {
    $alpine321 = Image::where('name', 'images:alpine/3.21')->first();
    expect($alpine321)->not->toBeNull();

    $containerProfile = $alpine321?->profileForType('container');
    $vmProfile = $alpine321?->profileForType('virtual-machine');

    expect($containerProfile)->not->toBeNull()
        ->and($containerProfile?->isUsable())->toBeTrue()
        ->and($containerProfile?->default_user)->toBe('root')
        ->and($vmProfile)->not->toBeNull()
        ->and($vmProfile?->has_agent)->toBeTrue()
        ->and($vmProfile?->has_cloud_init)->toBeFalse()
        ->and($vmProfile?->isUsable())->toBeTrue();
});
