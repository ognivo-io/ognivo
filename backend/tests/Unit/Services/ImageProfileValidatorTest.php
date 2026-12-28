<?php

declare(strict_types=1);

namespace Tests\Unit\Services;

use App\Enums\Image\CapabilitiesSource;
use App\Enums\Image\SshServerMode;
use App\Models\Image;
use App\Models\ImageTypeProfile;
use App\Models\IpPool;
use App\Services\ImageProfileValidator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\JsonResponse;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

final class ImageProfileValidatorTest extends TestCase
{
    use RefreshDatabase;

    private ImageProfileValidator $validator;

    protected function setUp(): void
    {
        parent::setUp();
        $this->validator = new ImageProfileValidator;
    }

    public function test_rejects_unknown_instance_type_and_unknown_capabilities_source(): void
    {
        $image = Image::factory()->make(['name' => 'ubuntu:24.04']);

        try {
            $this->validator->validateProfileData($image, 'invalid-type', [
                'has_cloud_init' => true,
                'capabilities_source' => 'declared',
            ]);
            $this->fail('Expected ValidationException for unknown instance_type.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('instance_type', $e->errors());
        }

        try {
            $this->validator->validateProfileData($image, 'container', [
                'default_user' => 'root',
                'ssh_server' => 'present',
                'capabilities_source' => 'unknown',
            ]);
            $this->fail('Expected ValidationException for capabilities_source=unknown.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('capabilities_source', $e->errors());
        }
    }

    public function test_rejects_vm_with_neither_cloud_init_nor_agent_and_names_both_in_error(): void
    {
        $image = Image::factory()->make(['name' => 'ubuntu:24.04']);

        foreach (['virtual-machine', 'vm'] as $type) {
            try {
                $this->validator->validateProfileData($image, $type, [
                    'has_cloud_init' => false,
                    'has_agent' => false,
                    'ssh_server' => 'present',
                    'default_user' => 'ubuntu',
                    'capabilities_source' => 'declared',
                ]);
                $this->fail("Expected ValidationException for {$type} with neither cloud-init nor agent.");
            } catch (ValidationException $e) {
                $errors = $e->errors();
                $this->assertArrayHasKey('has_cloud_init', $errors);
                $message = strtolower(implode(' ', $errors['has_cloud_init']));
                $this->assertStringContainsString('cloud-init', $message);
                $this->assertStringContainsString('incus-agent', $message);
            }
        }
    }

    public function test_rejects_container_with_null_or_blank_default_user(): void
    {
        $image = Image::factory()->make(['name' => 'images:alpine/3.21']);

        foreach ([null, '', '   '] as $defaultUser) {
            try {
                $this->validator->validateProfileData($image, 'container', [
                    'has_cloud_init' => false,
                    'has_agent' => false,
                    'ssh_server' => 'absent',
                    'default_user' => $defaultUser,
                    'capabilities_source' => 'declared',
                ]);
                $this->fail('Expected ValidationException for container without default_user.');
            } catch (ValidationException $e) {
                $this->assertArrayHasKey('default_user', $e->errors());
            }
        }
    }

    public function test_rejects_agent_vm_with_null_default_user(): void
    {
        $image = Image::factory()->make(['name' => 'images:debian/12']);

        try {
            $this->validator->validateProfileData($image, 'virtual-machine', [
                'has_cloud_init' => false,
                'has_agent' => true,
                'ssh_server' => 'present',
                'default_user' => null,
                'capabilities_source' => 'declared',
            ]);
            $this->fail('Expected ValidationException for agent VM without default_user.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('default_user', $e->errors());
        }
    }

    public function test_accepts_cloud_init_only_vm_with_null_default_user_per_sc2(): void
    {
        $image = Image::factory()->make(['name' => 'ubuntu:24.04']);

        $this->validator->validateProfileData($image, 'virtual-machine', [
            'has_cloud_init' => true,
            'has_agent' => false,
            'ssh_server' => 'present',
            'default_user' => null,
            'capabilities_source' => 'declared',
        ]);

        $this->addToAssertionCount(1);
    }

    public function test_ssh_server_install_rejected_for_bsd_and_unknown_images(): void
    {
        $unsupportedImages = [
            'images:freebsd/14.1',
            'custom:unknown-distro/1.0',
        ];

        foreach ($unsupportedImages as $imageName) {
            $image = Image::factory()->make(['name' => $imageName]);

            try {
                $this->validator->validateProfileData($image, 'container', [
                    'has_cloud_init' => false,
                    'ssh_server' => 'install',
                    'default_user' => 'root',
                    'capabilities_source' => 'declared',
                ]);
                $this->fail("Expected ValidationException for ssh_server=install on {$imageName}.");
            } catch (ValidationException $e) {
                $this->assertArrayHasKey('ssh_server', $e->errors());
            }
        }
    }

    public function test_ssh_server_install_accepted_for_supported_distros(): void
    {
        $supportedImages = [
            'images:debian/12',
            'ubuntu:24.04',
            'images:alpine/3.21',
            'images:rocky/9',
            'images:opensuse/15.6',
            'images:archlinux',
            'images:gentoo/current',
        ];

        foreach ($supportedImages as $imageName) {
            $image = Image::factory()->make(['name' => $imageName]);

            $this->validator->validateProfileData($image, 'container', [
                'has_cloud_init' => false,
                'ssh_server' => 'install',
                'default_user' => 'root',
                'capabilities_source' => 'declared',
            ]);
        }

        $this->addToAssertionCount(count($supportedImages));
    }

    public function test_vm_on_routed_pool_without_cloud_init_throws_422_with_code(): void
    {
        $image = Image::factory()->create(['name' => 'images:alpine/3.21-routed-vm-test']);
        ImageTypeProfile::factory()->forVirtualMachine(hasAgent: true, hasCloudInit: false)->create([
            'image_id' => $image->id,
            'default_user' => 'root',
            'ssh_server' => SshServerMode::Install,
            'capabilities_source' => CapabilitiesSource::Declared,
        ]);

        $routedPool = IpPool::factory()->make(['network_mode' => 'routed']);

        foreach (['virtual-machine', 'vm'] as $instanceType) {
            try {
                $this->validator->validateProfileForCreation($image, $instanceType, ipv4Pool: $routedPool);
                $this->fail("Expected ValidationException for {$instanceType} on routed pool without cloud-init.");
            } catch (ValidationException $e) {
                $this->assertCloudInitRequiredException($e);
            }
        }

        try {
            $this->validator->validateProfileForCreation($image, 'virtual-machine', ipv6Pool: $routedPool);
            $this->fail('Expected ValidationException for VM on routed IPv6 pool without cloud-init.');
        } catch (ValidationException $e) {
            $this->assertCloudInitRequiredException($e);
        }
    }

    public function test_manual_pool_without_cloud_init_throws_422_with_code_for_container_and_vm(): void
    {
        $image = Image::factory()->create(['name' => 'images:debian/12-manual-pool-test']);
        ImageTypeProfile::factory()->forContainer()->create([
            'image_id' => $image->id,
            'has_cloud_init' => false,
            'default_user' => 'root',
        ]);
        ImageTypeProfile::factory()->forVirtualMachine(hasAgent: true, hasCloudInit: false)->create([
            'image_id' => $image->id,
            'default_user' => 'root',
        ]);

        $manualPool = IpPool::factory()->make(['network_mode' => 'manual']);

        foreach (['container', 'virtual-machine'] as $instanceType) {
            try {
                $this->validator->validateProfileForCreation($image, $instanceType, ipv4Pool: $manualPool);
                $this->fail("Expected ValidationException for {$instanceType} on manual pool without cloud-init.");
            } catch (ValidationException $e) {
                $this->assertCloudInitRequiredException($e);
            }
        }
    }

    public function test_tenant_cloud_init_without_has_cloud_init_throws_422_with_code(): void
    {
        $image = Image::factory()->create(['name' => 'images:debian/12-tenant-cloud-init-test']);
        ImageTypeProfile::factory()->forContainer()->create([
            'image_id' => $image->id,
            'has_cloud_init' => false,
            'default_user' => 'root',
        ]);

        $bridgedPool = IpPool::factory()->make(['network_mode' => 'bridged']);

        try {
            $this->validator->validateProfileForCreation(
                $image,
                'container',
                ipv4Pool: $bridgedPool,
                hasTenantCloudInit: true,
            );
            $this->fail('Expected ValidationException when tenant cloud-init is provided for non-cloud-init profile.');
        } catch (ValidationException $e) {
            $this->assertCloudInitRequiredException($e);
        }
    }

    public function test_container_on_routed_pool_without_cloud_init_is_accepted(): void
    {
        $image = Image::factory()->create(['name' => 'images:alpine/3.21-routed-ct-test']);
        $containerProfile = ImageTypeProfile::factory()->forContainer()->create([
            'image_id' => $image->id,
            'has_cloud_init' => false,
            'default_user' => 'root',
            'ssh_server' => SshServerMode::Install,
        ]);

        $routedPool = IpPool::factory()->make(['network_mode' => 'routed']);

        $resolved = $this->validator->validateProfileForCreation($image, 'container', ipv4Pool: $routedPool);

        $this->assertTrue($resolved->is($containerProfile));
    }

    public function test_bridged_and_macvlan_pools_without_cloud_init_throw_422_for_vm_and_container(): void
    {
        $image = Image::factory()->create(['name' => 'images:ubuntu/24.04-l2-no-cloud-init-test']);
        ImageTypeProfile::factory()->forContainer()->create([
            'image_id' => $image->id,
            'has_cloud_init' => false,
            'default_user' => 'root',
            'ssh_server' => SshServerMode::Install,
            'capabilities_source' => CapabilitiesSource::Declared,
        ]);
        ImageTypeProfile::factory()->forVirtualMachine(hasAgent: true, hasCloudInit: false)->create([
            'image_id' => $image->id,
            'default_user' => 'root',
            'ssh_server' => SshServerMode::Install,
            'capabilities_source' => CapabilitiesSource::Declared,
        ]);

        foreach (['bridged', 'macvlan'] as $mode) {
            $pool = IpPool::factory()->make(['network_mode' => $mode]);

            foreach (['container', 'virtual-machine'] as $instanceType) {
                try {
                    $this->validator->validateProfileForCreation($image, $instanceType, ipv4Pool: $pool);
                    $this->fail("Expected ValidationException for {$instanceType} on {$mode} IPv4 pool without cloud-init.");
                } catch (ValidationException $e) {
                    $this->assertCloudInitRequiredException($e);
                }

                try {
                    $this->validator->validateProfileForCreation($image, $instanceType, ipv6Pool: $pool);
                    $this->fail("Expected ValidationException for {$instanceType} on {$mode} IPv6 pool without cloud-init.");
                } catch (ValidationException $e) {
                    $this->assertCloudInitRequiredException($e);
                }
            }
        }
    }

    public function test_bridged_and_macvlan_pools_with_cloud_init_are_accepted_for_vm_and_container(): void
    {
        $image = Image::factory()->create(['name' => 'images:ubuntu/24.04-l2-cloud-init-test']);
        $ctProfile = ImageTypeProfile::factory()->forContainer()->create([
            'image_id' => $image->id,
            'has_cloud_init' => true,
            'cloud_init_alias_override' => 'ubuntu/24.04/cloud',
            'default_user' => 'root',
            'ssh_server' => SshServerMode::Install,
            'capabilities_source' => CapabilitiesSource::Declared,
        ]);
        $vmProfile = ImageTypeProfile::factory()->forVirtualMachine(hasAgent: true, hasCloudInit: true)->create([
            'image_id' => $image->id,
            'cloud_init_alias_override' => 'ubuntu/24.04/cloud',
            'default_user' => 'ubuntu',
            'ssh_server' => SshServerMode::Install,
            'capabilities_source' => CapabilitiesSource::Declared,
        ]);

        foreach (['bridged', 'macvlan'] as $mode) {
            $pool = IpPool::factory()->make(['network_mode' => $mode]);

            $this->assertTrue($this->validator->validateProfileForCreation($image, 'container', ipv4Pool: $pool)->is($ctProfile));
            $this->assertTrue($this->validator->validateProfileForCreation($image, 'virtual-machine', ipv4Pool: $pool)->is($vmProfile));
            $this->assertTrue($this->validator->validateProfileForCreation($image, 'container', ipv6Pool: $pool)->is($ctProfile));
            $this->assertTrue($this->validator->validateProfileForCreation($image, 'virtual-machine', ipv6Pool: $pool)->is($vmProfile));
        }
    }

    public function test_vm_on_routed_pool_with_cloud_init_is_accepted(): void
    {
        $image = Image::factory()->create(['name' => 'ubuntu:24.04-routed-vm-cloud-init-test']);
        $vmProfile = ImageTypeProfile::factory()->forVirtualMachine(hasAgent: false, hasCloudInit: true)->create([
            'image_id' => $image->id,
            'default_user' => null,
            'ssh_server' => SshServerMode::Present,
        ]);

        $routedPool = IpPool::factory()->make(['network_mode' => 'routed']);

        $resolved = $this->validator->validateProfileForCreation($image, 'virtual-machine', ipv4Pool: $routedPool);

        $this->assertTrue($resolved->is($vmProfile));
    }

    public function test_creation_rejects_missing_or_unusable_profile(): void
    {
        $image = Image::factory()->create(['name' => 'ubuntu:24.04-missing-profile-test']);

        try {
            $this->validator->validateProfileForCreation($image, 'virtual-machine');
            $this->fail('Expected ValidationException for missing profile.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('os_image', $e->errors());
        }

        ImageTypeProfile::factory()->forVirtualMachine(hasAgent: true, hasCloudInit: true)->create([
            'image_id' => $image->id,
            'capabilities_source' => CapabilitiesSource::Unknown,
        ]);

        try {
            $this->validator->validateProfileForCreation($image->fresh() ?? $image, 'virtual-machine');
            $this->fail('Expected ValidationException for unusable profile.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('os_image', $e->errors());
        }
    }

    public function test_ssh_server_absent_rejects_ssh_keys_and_password_mode_none(): void
    {
        $absentProfile = ImageTypeProfile::factory()->forContainer()->make([
            'ssh_server' => SshServerMode::Absent,
        ]);

        try {
            $this->validator->validateAccessRequestOptions($absentProfile, [1], 'generated');
            $this->fail('Expected ValidationException when SSH keys are passed with ssh_server=absent.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('ssh_key_ids', $e->errors());
        }

        try {
            $this->validator->validateAccessRequestOptions($absentProfile, [], 'none');
            $this->fail('Expected ValidationException when password_mode=none with ssh_server=absent.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('password_mode', $e->errors());
        }

        $presentProfile = ImageTypeProfile::factory()->forContainer()->make([
            'ssh_server' => SshServerMode::Present,
        ]);

        try {
            $this->validator->validateAccessRequestOptions($presentProfile, [], 'none');
            $this->fail('Expected ValidationException when password_mode=none without SSH keys.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('password_mode', $e->errors());
        }

        // Valid combinations pass cleanly
        $this->validator->validateAccessRequestOptions($absentProfile, [], 'generated');
        $this->validator->validateAccessRequestOptions($presentProfile, [1], 'none');
        $this->addToAssertionCount(2);
    }

    private function assertCloudInitRequiredException(ValidationException $e): void
    {
        $this->assertArrayHasKey('os_image', $e->errors());
        $this->assertInstanceOf(JsonResponse::class, $e->response);
        $this->assertSame(422, $e->response->getStatusCode());

        /** @var array{code?: string, errors?: array<string, mixed>} $payload */
        $payload = $e->response->getData(true);
        $this->assertSame('IMAGE_CLOUD_INIT_REQUIRED', $payload['code'] ?? null);
        $this->assertArrayHasKey('os_image', $payload['errors'] ?? []);
    }
}
