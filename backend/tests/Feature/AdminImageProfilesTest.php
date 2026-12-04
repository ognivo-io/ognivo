<?php

declare(strict_types=1);

use App\Audit\AuditAction;
use App\Audit\AuditOutcome;
use App\Enums\Image\CapabilitiesSource;
use App\Enums\Image\SshServerMode;
use App\Models\AuditLog;
use App\Models\Host;
use App\Models\Image;
use App\Models\ImageTypeProfile;
use App\Models\User;
use Spatie\Permission\Models\Role;

beforeEach(function (): void {
    $adminRole = Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
    $customerRole = Role::firstOrCreate(['name' => 'customer', 'guard_name' => 'web']);

    $this->admin = User::factory()->create();
    $this->admin->assignRole($adminRole);

    $this->customer = User::factory()->create();
    $this->customer->assignRole($customerRole);
});

test('admin can save and update container and virtual-machine profiles including vm alias', function (): void {
    $image = Image::factory()->create([
        'name' => 'ubuntu/24.04-profile-test',
        'alias' => 'Ubuntu 24.04 Profile Test',
        'os_type' => 'linux',
    ]);

    $containerResponse = $this->actingAs($this->admin)->putJson("/api/v1/admin/images/{$image->id}/profiles/container", [
        'has_cloud_init' => false,
        'ssh_server' => 'install',
        'default_user' => 'root',
    ]);

    $containerResponse->assertStatus(200)
        ->assertJsonPath('message', 'Image capability profile saved.')
        ->assertJsonPath('profile.image_id', $image->id)
        ->assertJsonPath('profile.instance_type', 'container')
        ->assertJsonPath('profile.has_cloud_init', false)
        ->assertJsonPath('profile.has_agent', false)
        ->assertJsonPath('profile.ssh_server', 'install')
        ->assertJsonPath('profile.default_user', 'root')
        ->assertJsonPath('profile.capabilities_source', 'declared')
        ->assertJsonPath('profile.is_usable', true)
        ->assertJsonPath('profile.can_exec', true)
        ->assertJsonPath('profile.initial_access_method', 'exec')
        ->assertJsonPath('profile.supports_post_create_access', true);

    expect($containerResponse->json('profile'))->not->toHaveKey('discovered_metadata');

    $vmResponse = $this->actingAs($this->admin)->putJson("/api/v1/admin/images/{$image->id}/profiles/vm", [
        'has_cloud_init' => true,
        'cloud_init_alias_override' => 'ubuntu/24.04/cloud',
        'has_agent' => false,
        'agent_requires_cdrom' => false,
        'ssh_server' => 'present',
        'default_user' => null,
        'capabilities_source' => 'discovered',
        'discovered_metadata' => ['os' => 'ubuntu', 'cloud_init' => true],
    ]);

    $vmResponse->assertStatus(200)
        ->assertJsonPath('profile.instance_type', 'virtual-machine')
        ->assertJsonPath('profile.has_cloud_init', true)
        ->assertJsonPath('profile.cloud_init_alias_override', 'ubuntu/24.04/cloud')
        ->assertJsonPath('profile.has_agent', false)
        ->assertJsonPath('profile.ssh_server', 'present')
        ->assertJsonPath('profile.capabilities_source', 'discovered')
        ->assertJsonPath('profile.is_usable', true)
        ->assertJsonPath('profile.can_exec', false)
        ->assertJsonPath('profile.initial_access_method', 'cloud_init')
        ->assertJsonPath('profile.supports_post_create_access', false);

    expect($vmResponse->json('profile'))->not->toHaveKey('discovered_metadata');

    // Updating the existing virtual-machine profile via canonical type without discovered_metadata assigns declared
    $vmUpdateResponse = $this->actingAs($this->admin)->putJson("/api/v1/admin/images/{$image->id}/profiles/virtual-machine", [
        'has_cloud_init' => true,
        'has_agent' => true,
        'ssh_server' => 'install',
        'default_user' => 'ubuntu',
        'capabilities_source' => 'discovered',
    ]);

    $vmUpdateResponse->assertStatus(200)
        ->assertJsonPath('profile.capabilities_source', 'declared')
        ->assertJsonPath('profile.has_agent', true)
        ->assertJsonPath('profile.can_exec', true)
        ->assertJsonPath('profile.initial_access_method', 'exec');

    $showResponse = $this->actingAs($this->admin)->getJson("/api/v1/admin/images/{$image->id}");
    $showResponse->assertStatus(200)
        ->assertJsonCount(2, 'image.profiles');

    expect($showResponse->json('image.usable_types'))
        ->toContain('container')
        ->toContain('virtual-machine');

    $savedLogs = AuditLog::where('action', AuditAction::ImageProfileSaved->value)
        ->orderBy('id')
        ->get();

    expect($savedLogs)->toHaveCount(3)
        ->and($savedLogs[0]->outcome)->toBe(AuditOutcome::Success->value)
        ->and($savedLogs[0]->visibility)->toBe('admin')
        ->and($savedLogs[0]->context['image_id'])->toBe($image->id)
        ->and($savedLogs[0]->context['instance_type'])->toBe('container')
        ->and($savedLogs[1]->context['instance_type'])->toBe('virtual-machine')
        ->and($savedLogs[1]->context['capabilities_source'])->toBe('discovered');
});

test('admin can delete an image profile and audit log is recorded', function (): void {
    $image = Image::factory()->create([
        'name' => 'debian/12-profile-delete',
        'os_type' => 'linux',
    ]);

    ImageTypeProfile::factory()->forVirtualMachine()->create([
        'image_id' => $image->id,
    ]);

    $deleteResponse = $this->actingAs($this->admin)->deleteJson("/api/v1/admin/images/{$image->id}/profiles/vm");
    $deleteResponse->assertStatus(200)
        ->assertJsonPath('message', 'Image capability profile deleted.');

    expect(ImageTypeProfile::where('image_id', $image->id)->count())->toBe(0);

    $log = AuditLog::where('action', AuditAction::ImageProfileDeleted->value)->latest('id')->first();
    expect($log)->not->toBeNull()
        ->and($log->outcome)->toBe(AuditOutcome::Success->value)
        ->and($log->visibility)->toBe('admin')
        ->and($log->context['image_id'])->toBe($image->id)
        ->and($log->context['instance_type'])->toBe('virtual-machine');

    $notFoundResponse = $this->actingAs($this->admin)->deleteJson("/api/v1/admin/images/{$image->id}/profiles/virtual-machine");
    $notFoundResponse->assertStatus(404);
});

test('saving virtual-machine profile with neither cloud-init nor agent returns 422', function (): void {
    $image = Image::factory()->create([
        'name' => 'ubuntu/24.04-u7-test',
        'os_type' => 'linux',
    ]);

    $response = $this->actingAs($this->admin)->putJson("/api/v1/admin/images/{$image->id}/profiles/virtual-machine", [
        'has_cloud_init' => false,
        'has_agent' => false,
        'ssh_server' => 'absent',
        'default_user' => null,
    ]);

    $response->assertStatus(422)
        ->assertJsonValidationErrors(['has_cloud_init']);

    $errorMessage = (string) $response->json('errors.has_cloud_init.0');
    expect($errorMessage)
        ->toContain('has_cloud_init')
        ->toContain('has_agent');
});

test('saving profile with ssh_server install on unsupported OS returns 422', function (): void {
    $image = Image::factory()->create([
        'name' => 'windows/server-2025-unsupported',
        'os_type' => 'windows',
    ]);

    $response = $this->actingAs($this->admin)->putJson("/api/v1/admin/images/{$image->id}/profiles/virtual-machine", [
        'has_cloud_init' => false,
        'has_agent' => true,
        'ssh_server' => 'install',
        'default_user' => 'Administrator',
    ]);

    $response->assertStatus(422)
        ->assertJsonValidationErrors(['ssh_server']);
});

test('non-admin cannot create or delete image profiles', function (): void {
    $image = Image::factory()->create([
        'name' => 'alpine/3.21-forbidden-test',
        'os_type' => 'linux',
    ]);

    ImageTypeProfile::factory()->forContainer()->create([
        'image_id' => $image->id,
    ]);

    $putResponse = $this->actingAs($this->customer)->putJson("/api/v1/admin/images/{$image->id}/profiles/container", [
        'has_cloud_init' => false,
        'ssh_server' => 'install',
        'default_user' => 'root',
    ]);
    $putResponse->assertStatus(403);

    $deleteResponse = $this->actingAs($this->customer)->deleteJson("/api/v1/admin/images/{$image->id}/profiles/container");
    $deleteResponse->assertStatus(403);
});

test('tenant images endpoint filters by usable profile when instance_type is supplied and exposes profiles and usable_types', function (): void {
    Image::query()->delete();

    $host = Host::factory()->create(['auto_attach_images' => false]);

    $bothUsable = Image::factory()->create([
        'name' => 'custom/both-usable',
        'os_type' => 'linux',
        'enabled' => true,
    ]);
    $bothUsable->hosts()->attach([$host->id]);
    ImageTypeProfile::factory()->forContainer()->create(['image_id' => $bothUsable->id]);
    ImageTypeProfile::factory()->forVirtualMachine(hasAgent: true, hasCloudInit: true)->create(['image_id' => $bothUsable->id]);

    $containerOnly = Image::factory()->create([
        'name' => 'custom/container-only',
        'os_type' => 'linux',
        'enabled' => true,
    ]);
    $containerOnly->hosts()->attach([$host->id]);
    ImageTypeProfile::factory()->forContainer()->create(['image_id' => $containerOnly->id]);

    $unknownVm = Image::factory()->create([
        'name' => 'custom/unknown-vm',
        'os_type' => 'linux',
        'enabled' => true,
    ]);
    $unknownVm->hosts()->attach([$host->id]);
    ImageTypeProfile::factory()->forVirtualMachine(hasAgent: true, hasCloudInit: true)->create([
        'image_id' => $unknownVm->id,
        'capabilities_source' => CapabilitiesSource::Unknown,
    ]);

    $unusableVm = Image::factory()->create([
        'name' => 'custom/unusable-vm',
        'os_type' => 'linux',
        'enabled' => true,
    ]);
    $unusableVm->hosts()->attach([$host->id]);
    ImageTypeProfile::factory()->create([
        'image_id' => $unusableVm->id,
        'instance_type' => 'virtual-machine',
        'has_cloud_init' => false,
        'has_agent' => false,
        'ssh_server' => SshServerMode::Absent,
        'default_user' => null,
        'capabilities_source' => CapabilitiesSource::Declared,
    ]);

    $vmResponse = $this->actingAs($this->customer)->getJson('/api/v1/images?host_id='.$host->id.'&instance_type=virtual-machine');
    $vmResponse->assertStatus(200);

    $vmItems = collect($vmResponse->json('data'));
    expect($vmItems->pluck('name')->all())->toBe(['custom/both-usable'])
        ->and($vmItems->first()['usable_types'])->toBe(['container', 'virtual-machine'])
        ->and($vmItems->first()['profiles'])->toHaveCount(2);

    $vmAliasResponse = $this->actingAs($this->customer)->getJson('/api/v1/images?host_id='.$host->id.'&instance_type=vm');
    $vmAliasResponse->assertStatus(200);
    expect(collect($vmAliasResponse->json('data'))->pluck('name')->all())->toBe(['custom/both-usable']);

    $containerResponse = $this->actingAs($this->customer)->getJson('/api/v1/images?host_id='.$host->id.'&instance_type=container');
    $containerResponse->assertStatus(200);

    $containerNames = collect($containerResponse->json('data'))->pluck('name')->all();
    expect($containerNames)->toBe(['custom/both-usable', 'custom/container-only']);
});
