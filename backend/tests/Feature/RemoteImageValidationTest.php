<?php

declare(strict_types=1);

use App\Models\User;
use App\Services\Hypervisor\RemoteImageValidatorService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Spatie\Permission\Models\Role;

beforeEach(function (): void {
    Cache::flush();
    Http::preventStrayRequests();

    $adminRole = Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
    $customerRole = Role::firstOrCreate(['name' => 'customer', 'guard_name' => 'web']);

    $this->admin = User::factory()->create();
    $this->admin->assignRole($adminRole);

    $this->customer = User::factory()->create();
    $this->customer->assignRole($customerRole);
});

test('test_admin_can_validate_valid_simplestreams_image', function (): void {
    Http::fake([
        'https://images.linuxcontainers.org/streams/v1/index.json' => Http::response([
            'index' => [
                'images' => [
                    'datatype' => 'image-downloads',
                    'path' => 'streams/v1/images.json',
                ],
            ],
        ], 200),
        'https://images.linuxcontainers.org/streams/v1/images.json' => Http::response([
            'products' => [
                'debian:bookworm:amd64:default' => [
                    'aliases' => 'debian/12/default,debian/12',
                    'arch' => 'amd64',
                ],
                'debian:bookworm:arm64:default' => [
                    'aliases' => 'debian/12/default,debian/12',
                    'arch' => 'arm64',
                ],
            ],
        ], 200),
    ]);

    $response = $this->actingAs($this->admin)->postJson('/api/v1/admin/images/validate', [
        'source' => 'https://images.linuxcontainers.org',
        'name' => 'images:debian/12',
        'protocol' => 'simplestreams',
    ]);

    $response->assertStatus(200)
        ->assertJsonPath('valid', true)
        ->assertJsonPath('matched_alias', 'debian/12');

    expect($response->json('architectures'))->toContain('amd64', 'arm64');
});

test('test_validate_fails_when_alias_not_found_on_simplestreams_remote', function (): void {
    Http::fake([
        'https://images.linuxcontainers.org/streams/v1/index.json' => Http::response([
            'index' => [
                'images' => [
                    'datatype' => 'image-downloads',
                    'path' => 'streams/v1/images.json',
                ],
            ],
        ], 200),
        'https://images.linuxcontainers.org/streams/v1/images.json' => Http::response([
            'products' => [
                'debian:bookworm:amd64:default' => [
                    'aliases' => 'debian/12/default,debian/12',
                    'arch' => 'amd64',
                ],
            ],
        ], 200),
    ]);

    $response = $this->actingAs($this->admin)->postJson('/api/v1/admin/images/validate', [
        'source' => 'https://images.linuxcontainers.org',
        'name' => 'debian/99',
        'protocol' => 'simplestreams',
    ]);

    $response->assertStatus(200)
        ->assertJsonPath('valid', false);

    expect((string) $response->json('error'))->toContain("Image alias 'debian/99' was not found");
});

test('test_validate_incus_protocol_image', function (): void {
    Http::fake([
        'https://incus.local:8443/1.0/images/aliases/my-img' => Http::response([
            'type' => 'sync',
            'status' => 'Success',
            'metadata' => ['target' => 'abc123fingerprint'],
        ], 200),
    ]);

    $response = $this->actingAs($this->admin)->postJson('/api/v1/admin/images/validate', [
        'source' => 'https://incus.local:8443',
        'name' => 'my-img',
        'protocol' => 'incus',
    ]);

    $response->assertStatus(200)
        ->assertJsonPath('valid', true)
        ->assertJsonPath('metadata.target', 'abc123fingerprint');
});

test('test_create_image_enforces_remote_validation_when_enabled', function (): void {
    config(['hypervisor.validate_remote_images' => true]);

    Http::fake([
        'https://images.linuxcontainers.org/streams/v1/index.json' => Http::response([
            'index' => [
                'images' => [
                    'datatype' => 'image-downloads',
                    'path' => 'streams/v1/images.json',
                ],
            ],
        ], 200),
        'https://images.linuxcontainers.org/streams/v1/images.json' => Http::response([
            'products' => [],
        ], 200),
    ]);

    $response = $this->actingAs($this->admin)->postJson('/api/v1/admin/images', [
        'name' => 'debian/99',
        'alias' => 'Debian 99',
        'source' => 'https://images.linuxcontainers.org',
        'protocol' => 'simplestreams',
    ]);

    $response->assertStatus(422)
        ->assertJsonValidationErrors(['name']);
});

test('test_create_image_bypasses_remote_validation_when_skip_flag_is_true', function (): void {
    config(['hypervisor.validate_remote_images' => true]);

    Http::fake([
        'https://images.linuxcontainers.org/streams/v1/index.json' => Http::response([
            'index' => [
                'images' => [
                    'datatype' => 'image-downloads',
                    'path' => 'streams/v1/images.json',
                ],
            ],
        ], 200),
        'https://images.linuxcontainers.org/streams/v1/images.json' => Http::response([
            'products' => [],
        ], 200),
    ]);

    $response = $this->actingAs($this->admin)->postJson('/api/v1/admin/images', [
        'name' => 'debian/offline',
        'alias' => 'Debian Offline',
        'source' => 'https://images.linuxcontainers.org',
        'protocol' => 'simplestreams',
        'skip_remote_validation' => true,
    ]);

    $response->assertStatus(201);
    Http::assertNothingSent();
});

test('test_customer_cannot_access_remote_image_validation_endpoint', function (): void {
    $response = $this->actingAs($this->customer)->postJson('/api/v1/admin/images/validate', [
        'source' => 'https://images.linuxcontainers.org',
        'name' => 'debian/12',
        'protocol' => 'simplestreams',
    ]);

    $response->assertStatus(403);
    Http::assertNothingSent();
});

test('test_remote_image_validator_service_handles_unsupported_protocol', function (): void {
    $validator = app(RemoteImageValidatorService::class);
    $result = $validator->validate('https://images.linuxcontainers.org', 'debian/12', 'ftp');

    expect($result->isValid)->toBeFalse()
        ->and((string) $result->error)->toContain("Unsupported image protocol 'ftp'");
});

/**
 * @return array<string, mixed>
 */
function loadImageFixture(string $filename): array
{
    $contents = file_get_contents(base_path('tests/Fixtures/Images/'.$filename));
    expect($contents)->toBeString();

    /** @var array<string, mixed> $decoded */
    $decoded = json_decode((string) $contents, true, 512, JSON_THROW_ON_ERROR);

    return $decoded;
}

/**
 * @param  array<string, mixed>  $catalog
 */
function fakeSimplestreamsCatalog(string $source, array $catalog): void
{
    $normalizedSource = rtrim($source, '/');

    Http::fake([
        $normalizedSource.'/streams/v1/index.json' => Http::response([
            'index' => [
                'images' => [
                    'datatype' => 'image-downloads',
                    'path' => 'streams/v1/images.json',
                ],
            ],
        ], 200),
        $normalizedSource.'/streams/v1/images.json' => Http::response($catalog, 200),
    ]);
}

test('test_simplestreams_discovery_for_debian_12_reports_both_types_and_cloud_sibling', function (): void {
    $catalog = loadImageFixture('simplestreams-images-sample.json');
    fakeSimplestreamsCatalog('https://images.linuxcontainers.org', $catalog);

    $response = $this->actingAs($this->admin)->postJson('/api/v1/admin/images/validate', [
        'source' => 'https://images.linuxcontainers.org',
        'name' => 'images:debian/12',
        'protocol' => 'simplestreams',
    ]);

    $response->assertStatus(200)
        ->assertJsonPath('valid', true)
        ->assertJsonPath('matched_alias', 'debian/12')
        ->assertJsonPath('types.container.available', true)
        ->assertJsonPath('types.container.default_variant_exists', true)
        ->assertJsonPath('types.container.cloud_variant_exists', true)
        ->assertJsonPath('types.container.suggested_has_cloud_init', true)
        ->assertJsonPath('types.container.suggested_cloud_init_alias_override', 'debian/12/cloud')
        ->assertJsonPath('types.container.suggested_has_agent', false)
        ->assertJsonPath('types.container.suggested_default_user', 'debian')
        ->assertJsonPath('types.container.suggested_ssh_server', 'install')
        ->assertJsonPath('types.container.discovered_metadata.os', 'Debian')
        ->assertJsonPath('types.container.discovered_metadata.release', 'bookworm')
        ->assertJsonPath('types.virtual-machine.available', true)
        ->assertJsonPath('types.virtual-machine.default_variant_exists', true)
        ->assertJsonPath('types.virtual-machine.cloud_variant_exists', true)
        ->assertJsonPath('types.virtual-machine.agent_requires_cdrom', false)
        ->assertJsonPath('types.virtual-machine.suggested_has_cloud_init', true)
        ->assertJsonPath('types.virtual-machine.suggested_cloud_init_alias_override', 'debian/12/cloud')
        ->assertJsonPath('types.virtual-machine.suggested_has_agent', true)
        ->assertJsonPath('types.virtual-machine.suggested_default_user', 'debian')
        ->assertJsonPath('types.virtual-machine.suggested_ssh_server', 'install');
});

test('test_simplestreams_discovery_for_busybox_is_container_only_and_rejects_cloud_conflation', function (): void {
    $catalog = loadImageFixture('simplestreams-images-sample.json');
    fakeSimplestreamsCatalog('https://images.linuxcontainers.org', $catalog);

    $response = $this->actingAs($this->admin)->postJson('/api/v1/admin/images/validate', [
        'source' => 'https://images.linuxcontainers.org',
        'name' => 'busybox/1.38.0',
        'protocol' => 'simplestreams',
    ]);

    $response->assertStatus(200)
        ->assertJsonPath('valid', true)
        ->assertJsonPath('types.container.available', true)
        ->assertJsonPath('types.container.default_variant_exists', true)
        ->assertJsonPath('types.container.cloud_variant_exists', false)
        ->assertJsonPath('types.container.suggested_has_cloud_init', false)
        ->assertJsonPath('types.container.suggested_cloud_init_alias_override', null)
        ->assertJsonPath('types.container.suggested_default_user', null)
        ->assertJsonPath('types.container.suggested_ssh_server', null)
        ->assertJsonPath('types.virtual-machine.available', false)
        ->assertJsonPath('types.virtual-machine.cloud_variant_exists', false)
        ->assertJsonPath('types.virtual-machine.suggested_has_agent', null)
        ->assertJsonPath('types.virtual-machine.suggested_default_user', null)
        ->assertJsonPath('types.virtual-machine.suggested_ssh_server', null);

    $cloudResponse = $this->actingAs($this->admin)->postJson('/api/v1/admin/images/validate', [
        'source' => 'https://images.linuxcontainers.org',
        'name' => 'busybox/1.38.0/cloud',
        'protocol' => 'simplestreams',
    ]);

    $cloudResponse->assertStatus(200)
        ->assertJsonPath('valid', false);
});

test('test_simplestreams_does_not_conflate_cloud_only_product_with_default_alias', function (): void {
    fakeSimplestreamsCatalog('https://images.linuxcontainers.org', [
        'products' => [
            'custom:1:amd64:cloud' => [
                'aliases' => 'custom/1/cloud',
                'arch' => 'amd64',
                'variant' => 'cloud',
                'versions' => [
                    '20261201_00:00' => [
                        'items' => [
                            'disk.qcow2' => ['ftype' => 'disk-kvm.img'],
                        ],
                    ],
                ],
            ],
        ],
    ]);

    $response = $this->actingAs($this->admin)->postJson('/api/v1/admin/images/validate', [
        'source' => 'https://images.linuxcontainers.org',
        'name' => 'custom/1',
        'protocol' => 'simplestreams',
    ]);

    $response->assertStatus(200)
        ->assertJsonPath('valid', false);
});

test('test_simplestreams_discovery_for_ubuntu_desktop_treats_incus_tar_xz_as_vm_only', function (): void {
    $catalog = loadImageFixture('simplestreams-images-sample.json');
    fakeSimplestreamsCatalog('https://images.linuxcontainers.org', $catalog);

    $response = $this->actingAs($this->admin)->postJson('/api/v1/admin/images/validate', [
        'source' => 'https://images.linuxcontainers.org',
        'name' => 'ubuntu/24.04/desktop',
        'protocol' => 'simplestreams',
    ]);

    $response->assertStatus(200)
        ->assertJsonPath('valid', true)
        ->assertJsonPath('types.container.available', false)
        ->assertJsonPath('types.virtual-machine.available', true)
        ->assertJsonPath('types.virtual-machine.default_variant_exists', true)
        ->assertJsonPath('types.virtual-machine.cloud_variant_exists', false)
        ->assertJsonPath('types.virtual-machine.requirements.cgroup', 'v2')
        ->assertJsonPath('types.virtual-machine.suggested_has_agent', true)
        ->assertJsonPath('types.virtual-machine.suggested_ssh_server', 'install');
});

test('test_simplestreams_discovery_for_rockylinux_9_exposes_cdrom_agent_and_cloud_user', function (): void {
    $catalog = loadImageFixture('simplestreams-images-sample.json');
    fakeSimplestreamsCatalog('https://images.linuxcontainers.org', $catalog);

    $defaultResponse = $this->actingAs($this->admin)->postJson('/api/v1/admin/images/validate', [
        'source' => 'https://images.linuxcontainers.org',
        'name' => 'rockylinux/9',
        'protocol' => 'simplestreams',
    ]);

    $defaultResponse->assertStatus(200)
        ->assertJsonPath('valid', true)
        ->assertJsonPath('types.virtual-machine.available', true)
        ->assertJsonPath('types.virtual-machine.requirements.cdrom_agent', 'true')
        ->assertJsonPath('types.virtual-machine.agent_requires_cdrom', true)
        ->assertJsonPath('types.virtual-machine.suggested_cloud_init_alias_override', 'rockylinux/9/cloud')
        ->assertJsonPath('types.virtual-machine.suggested_default_user', 'cloud-user')
        ->assertJsonPath('types.container.agent_requires_cdrom', false);

    $cloudResponse = $this->actingAs($this->admin)->postJson('/api/v1/admin/images/validate', [
        'source' => 'https://images.linuxcontainers.org',
        'name' => 'rockylinux/9/cloud',
        'protocol' => 'simplestreams',
    ]);

    $cloudResponse->assertStatus(200)
        ->assertJsonPath('valid', true)
        ->assertJsonPath('types.virtual-machine.default_variant_exists', false)
        ->assertJsonPath('types.virtual-machine.cloud_variant_exists', true)
        ->assertJsonPath('types.virtual-machine.agent_requires_cdrom', true)
        ->assertJsonPath('types.virtual-machine.suggested_has_cloud_init', true)
        ->assertJsonPath('types.virtual-machine.suggested_cloud_init_alias_override', null)
        ->assertJsonPath('types.virtual-machine.suggested_default_user', 'cloud-user');
});

test('test_simplestreams_discovery_handles_omitted_variant_on_ubuntu_cloud_images_and_untrusted_source', function (): void {
    fakeSimplestreamsCatalog('https://cloud-images.ubuntu.com/releases', [
        'products' => [
            'com.ubuntu.cloud:server:24.04:amd64' => [
                'aliases' => '24.04,noble,ubuntu/24.04',
                'arch' => 'amd64',
                'os' => 'Ubuntu',
                'release' => 'noble',
                'versions' => [
                    '20261201' => [
                        'items' => [
                            'disk1.img' => ['ftype' => 'disk1.img'],
                        ],
                    ],
                ],
            ],
        ],
    ]);

    $ubuntuCloudResponse = $this->actingAs($this->admin)->postJson('/api/v1/admin/images/validate', [
        'source' => 'https://cloud-images.ubuntu.com/releases',
        'name' => 'ubuntu/24.04',
        'protocol' => 'simplestreams',
    ]);

    $ubuntuCloudResponse->assertStatus(200)
        ->assertJsonPath('valid', true)
        ->assertJsonPath('types.virtual-machine.available', true)
        ->assertJsonPath('types.virtual-machine.default_variant_exists', true)
        ->assertJsonPath('types.virtual-machine.suggested_has_agent', true)
        ->assertJsonPath('types.virtual-machine.suggested_default_user', 'ubuntu');

    fakeSimplestreamsCatalog('https://mirror.example.com', [
        'products' => [
            'debian:bookworm:amd64:default' => [
                'aliases' => 'debian/12/default,debian/12',
                'arch' => 'amd64',
                'variant' => 'default',
                'versions' => [
                    '20261201' => [
                        'items' => [
                            'disk.qcow2' => ['ftype' => 'disk-kvm.img'],
                        ],
                    ],
                ],
            ],
        ],
    ]);

    $untrustedResponse = $this->actingAs($this->admin)->postJson('/api/v1/admin/images/validate', [
        'source' => 'https://mirror.example.com',
        'name' => 'debian/12',
        'protocol' => 'simplestreams',
    ]);

    $untrustedResponse->assertStatus(200)
        ->assertJsonPath('valid', true)
        ->assertJsonPath('types.virtual-machine.available', true)
        ->assertJsonPath('types.virtual-machine.suggested_has_cloud_init', false)
        ->assertJsonPath('types.virtual-machine.suggested_default_user', 'root')
        ->assertJsonPath('types.virtual-machine.suggested_has_agent', null);
});

test('test_simplestreams_discovery_suggests_distro_user_when_cloud_variant_exists_for_debian_13_and_alpine_3_21', function (): void {
    $catalog = loadImageFixture('simplestreams-images-sample.json');
    $catalog['products']['debian:trixie:amd64:default'] = [
        'aliases' => 'debian/trixie/default,debian/13/default,debian/trixie,debian/13',
        'arch' => 'amd64',
        'os' => 'Debian',
        'release' => 'trixie',
        'variant' => 'default',
        'versions' => [
            '20261204_05:24' => [
                'items' => [
                    'root.squashfs' => ['ftype' => 'squashfs'],
                    'disk.qcow2' => ['ftype' => 'disk-kvm.img'],
                ],
            ],
        ],
    ];
    $catalog['products']['debian:trixie:amd64:cloud'] = [
        'aliases' => 'debian/trixie/cloud,debian/13/cloud',
        'arch' => 'amd64',
        'os' => 'Debian',
        'release' => 'trixie',
        'variant' => 'cloud',
        'versions' => [
            '20261204_05:24' => [
                'items' => [
                    'root.squashfs' => ['ftype' => 'squashfs'],
                    'disk.qcow2' => ['ftype' => 'disk-kvm.img'],
                ],
            ],
        ],
    ];

    fakeSimplestreamsCatalog('https://images.linuxcontainers.org', $catalog);

    $debian13Response = $this->actingAs($this->admin)->postJson('/api/v1/admin/images/validate', [
        'source' => 'https://images.linuxcontainers.org',
        'name' => 'debian/13',
        'protocol' => 'simplestreams',
    ]);

    $debian13Response->assertStatus(200)
        ->assertJsonPath('valid', true)
        ->assertJsonPath('types.container.suggested_has_cloud_init', true)
        ->assertJsonPath('types.container.suggested_cloud_init_alias_override', 'debian/13/cloud')
        ->assertJsonPath('types.container.suggested_default_user', 'debian')
        ->assertJsonPath('types.virtual-machine.suggested_has_cloud_init', true)
        ->assertJsonPath('types.virtual-machine.suggested_cloud_init_alias_override', 'debian/13/cloud')
        ->assertJsonPath('types.virtual-machine.suggested_default_user', 'debian');

    $alpineResponse = $this->actingAs($this->admin)->postJson('/api/v1/admin/images/validate', [
        'source' => 'https://images.linuxcontainers.org',
        'name' => 'alpine/3.21',
        'protocol' => 'simplestreams',
    ]);

    $alpineResponse->assertStatus(200)
        ->assertJsonPath('valid', true)
        ->assertJsonPath('types.container.suggested_has_cloud_init', true)
        ->assertJsonPath('types.container.suggested_cloud_init_alias_override', 'alpine/3.21/cloud')
        ->assertJsonPath('types.container.suggested_default_user', 'alpine')
        ->assertJsonPath('types.virtual-machine.suggested_has_cloud_init', true)
        ->assertJsonPath('types.virtual-machine.suggested_cloud_init_alias_override', 'alpine/3.21/cloud')
        ->assertJsonPath('types.virtual-machine.suggested_default_user', 'alpine');
});

test('test_incus_protocol_discovery_exposes_type_and_properties_from_fixture', function (): void {
    $fixture = loadImageFixture('incus-alias-lookup-sample.json');

    /** @var array<string, mixed> $aliasCt */
    $aliasCt = $fixture['alias_ct'];
    /** @var array<string, mixed> $imageCt */
    $imageCt = $fixture['image_ct'];
    /** @var array<string, mixed> $aliasVm */
    $aliasVm = $fixture['alias_vm'];
    /** @var array<string, mixed> $imageVm */
    $imageVm = $fixture['image_vm'];

    /** @var array<string, mixed> $aliasCtMeta */
    $aliasCtMeta = $aliasCt['metadata'];
    /** @var array<string, mixed> $aliasVmMeta */
    $aliasVmMeta = $aliasVm['metadata'];

    $ctTarget = (string) $aliasCtMeta['target'];
    $vmTarget = (string) $aliasVmMeta['target'];

    Http::fake([
        'https://incus.local:8443/1.0/images/aliases/ognivo-spike-b1-ct' => Http::response($aliasCt, 200),
        "https://incus.local:8443/1.0/images/{$ctTarget}" => Http::response($imageCt, 200),
        'https://incus.local:8443/1.0/images/aliases/ognivo-spike-b1-vm' => Http::response($aliasVm, 200),
        "https://incus.local:8443/1.0/images/{$vmTarget}" => Http::response($imageVm, 200),
    ]);

    $ctResponse = $this->actingAs($this->admin)->postJson('/api/v1/admin/images/validate', [
        'source' => 'https://incus.local:8443',
        'name' => 'ognivo-spike-b1-ct',
        'protocol' => 'incus',
    ]);

    $ctResponse->assertStatus(200)
        ->assertJsonPath('valid', true)
        ->assertJsonPath('architectures.0', 'x86_64')
        ->assertJsonPath('metadata.target', $ctTarget)
        ->assertJsonPath('metadata.type', 'container')
        ->assertJsonPath('metadata.properties.os', 'Alpine')
        ->assertJsonPath('types.container.available', true)
        ->assertJsonPath('types.container.default_variant_exists', true)
        ->assertJsonPath('types.container.requirements.secureboot', 'false')
        ->assertJsonPath('types.container.suggested_has_agent', false)
        ->assertJsonPath('types.container.suggested_default_user', 'root')
        ->assertJsonPath('types.container.suggested_ssh_server', 'install')
        ->assertJsonPath('types.container.discovered_metadata.os', 'Alpine')
        ->assertJsonPath('types.container.discovered_metadata.release', '3.21')
        ->assertJsonPath('types.virtual-machine.available', false);

    $vmResponse = $this->actingAs($this->admin)->postJson('/api/v1/admin/images/validate', [
        'source' => 'https://incus.local:8443',
        'name' => 'ognivo-spike-b1-vm',
        'protocol' => 'incus',
    ]);

    $vmResponse->assertStatus(200)
        ->assertJsonPath('valid', true)
        ->assertJsonPath('architectures.0', 'x86_64')
        ->assertJsonPath('metadata.target', $vmTarget)
        ->assertJsonPath('metadata.type', 'virtual-machine')
        ->assertJsonPath('metadata.properties.type', 'disk-kvm.img')
        ->assertJsonPath('types.virtual-machine.available', true)
        ->assertJsonPath('types.virtual-machine.requirements.secureboot', 'false')
        ->assertJsonPath('types.virtual-machine.suggested_has_agent', null)
        ->assertJsonPath('types.virtual-machine.suggested_default_user', 'root')
        ->assertJsonPath('types.virtual-machine.suggested_ssh_server', 'install')
        ->assertJsonPath('types.container.available', false);
});
