<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Access;

use App\Enums\Image\CapabilitiesSource;
use App\Enums\Image\SshServerMode;
use App\Enums\NetworkStatus;
use App\Enums\Vm\AccessMethod;
use App\Models\AccessProvision;
use App\Models\Host;
use App\Models\Image;
use App\Models\ImageTypeProfile;
use App\Models\IpAllocation;
use App\Models\IpPool;
use App\Models\SshKey;
use App\Models\User;
use App\Models\VirtualMachine;
use App\Services\Access\AccessMaterialProvider;
use App\Services\Access\GuestPasswordHasher;
use App\Services\Hypervisor\InstanceSpecBuilder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Yaml\Yaml;
use Tests\Support\SecretLeakHarness;
use Tests\TestCase;

final class AccessMaterialProviderTest extends TestCase
{
    use RefreshDatabase;

    private AccessMaterialProvider $provider;

    private GuestPasswordHasher $hasher;

    protected function setUp(): void
    {
        parent::setUp();

        $this->provider = new AccessMaterialProvider;
        $this->hasher = new GuestPasswordHasher;
    }

    public function test_reads_encrypted_hashed_password_and_filters_by_revision(): void
    {
        $harness = SecretLeakHarness::capture();
        $vm = VirtualMachine::factory()->create(['credential_revision' => 2]);

        $plain1 = $this->hasher->generatePlaintext();
        $hash1 = $this->hasher->hash($plain1);
        $plain2 = $this->hasher->generatePlaintext();
        $hash2 = $this->hasher->hash($plain2);

        try {
            $rev1 = AccessProvision::query()->create([
                'vm_id' => $vm->id,
                'credential_revision' => 1,
                'hashed_password' => $hash1,
                'expires_at' => Carbon::now()->addMinutes(20),
            ]);

            $rev2 = AccessProvision::query()->create([
                'vm_id' => $vm->id,
                'credential_revision' => 2,
                'hashed_password' => $hash2,
                'expires_at' => Carbon::now()->addMinutes(20),
            ]);

            $rawStored = DB::table('access_provisions')->where('id', $rev2->id)->value('hashed_password');
            $this->assertIsString($rawStored);
            $this->assertNotSame($hash2, $rawStored);

            $this->assertSame($hash1, $this->provider->getHashedPassword($vm->id, 1));
            $this->assertSame($hash2, $this->provider->getHashedPassword($vm->id, 2));
            $this->assertSame($hash2, $this->provider->getHashedPassword($vm->id));

            $active = $this->provider->getActiveProvision($vm->id, 1);
            $this->assertInstanceOf(AccessProvision::class, $active);
            $this->assertTrue($active->is($rev1));

            $harness->assertNoSecretLeaks([$plain1, $hash1, $plain2, $hash2]);
        } finally {
            $harness->cleanup();
        }
    }

    public function test_excludes_expired_and_nullified_provisions(): void
    {
        $vm = VirtualMachine::factory()->create();
        $hash = $this->hasher->hash($this->hasher->generatePlaintext());

        AccessProvision::query()->create([
            'vm_id' => $vm->id,
            'credential_revision' => 1,
            'hashed_password' => $hash,
            'expires_at' => Carbon::now()->subSecond(),
        ]);

        AccessProvision::query()->create([
            'vm_id' => $vm->id,
            'credential_revision' => 2,
            'hashed_password' => null,
            'expires_at' => Carbon::now()->addMinutes(15),
            'consumed_at' => Carbon::now(),
        ]);

        $this->assertNull($this->provider->getActiveProvision($vm->id));
        $this->assertNull($this->provider->getHashedPassword($vm->id));
    }

    public function test_consume_for_vm_scrubs_hashed_password_and_sets_consumed_at(): void
    {
        $vm = VirtualMachine::factory()->create();
        $otherVm = VirtualMachine::factory()->create();

        $hash1 = $this->hasher->hash($this->hasher->generatePlaintext());
        $hash2 = $this->hasher->hash($this->hasher->generatePlaintext());
        $hashOther = $this->hasher->hash($this->hasher->generatePlaintext());

        $prov1 = AccessProvision::query()->create([
            'vm_id' => $vm->id,
            'credential_revision' => 1,
            'hashed_password' => $hash1,
            'expires_at' => Carbon::now()->addMinutes(20),
        ]);

        $prov2 = AccessProvision::query()->create([
            'vm_id' => $vm->id,
            'credential_revision' => 2,
            'hashed_password' => $hash2,
            'expires_at' => Carbon::now()->addMinutes(20),
        ]);

        $provOther = AccessProvision::query()->create([
            'vm_id' => $otherVm->id,
            'credential_revision' => 1,
            'hashed_password' => $hashOther,
            'expires_at' => Carbon::now()->addMinutes(20),
        ]);

        $this->provider->consumeForVm($vm->id, 1);

        $fresh1 = $prov1->fresh();
        $fresh2 = $prov2->fresh();
        $freshOther = $provOther->fresh();

        $this->assertNotNull($fresh1);
        $this->assertNull($fresh1->hashed_password);
        $this->assertNotNull($fresh1->consumed_at);
        $this->assertSame($hash2, $fresh2?->hashed_password);
        $this->assertNull($fresh2?->consumed_at);
        $this->assertSame($hashOther, $freshOther?->hashed_password);

        $this->provider->consumeForVm($vm->id);

        $fresh2After = $prov2->fresh();
        $this->assertNotNull($fresh2After);
        $this->assertNull($fresh2After->hashed_password);
        $this->assertNotNull($fresh2After->consumed_at);
        $this->assertSame($hashOther, $provOther->fresh()?->hashed_password);
    }

    public function test_clear_for_vm_scrubs_all_rows_and_preserves_existing_consumed_at(): void
    {
        $vm = VirtualMachine::factory()->create();
        $otherVm = VirtualMachine::factory()->create();

        $presetConsumedAt = Carbon::now()->subMinutes(10)->startOfSecond();

        $unconsumed = AccessProvision::query()->create([
            'vm_id' => $vm->id,
            'credential_revision' => 1,
            'hashed_password' => $this->hasher->hash($this->hasher->generatePlaintext()),
            'expires_at' => Carbon::now()->addMinutes(15),
            'consumed_at' => null,
        ]);

        $alreadyConsumedWithHash = AccessProvision::query()->create([
            'vm_id' => $vm->id,
            'credential_revision' => 2,
            'hashed_password' => $this->hasher->hash($this->hasher->generatePlaintext()),
            'expires_at' => Carbon::now()->addMinutes(15),
            'consumed_at' => $presetConsumedAt,
        ]);

        $other = AccessProvision::query()->create([
            'vm_id' => $otherVm->id,
            'credential_revision' => 1,
            'hashed_password' => $this->hasher->hash($this->hasher->generatePlaintext()),
            'expires_at' => Carbon::now()->addMinutes(15),
            'consumed_at' => null,
        ]);

        $this->provider->clearForVm($vm->id);

        $freshUnconsumed = $unconsumed->fresh();
        $freshConsumed = $alreadyConsumedWithHash->fresh();

        $this->assertNull($freshUnconsumed?->hashed_password);
        $this->assertNotNull($freshUnconsumed?->consumed_at);
        $this->assertNull($freshConsumed?->hashed_password);
        $this->assertTrue($freshConsumed?->consumed_at?->equalTo($presetConsumedAt) ?? false);
        $this->assertNotNull($other->fresh()?->hashed_password);
    }

    public function test_purge_expired_clears_only_expired_non_null_hashes_and_command_succeeds(): void
    {
        $vm = VirtualMachine::factory()->create();
        $activeHash = $this->hasher->hash($this->hasher->generatePlaintext());

        $expired1 = AccessProvision::query()->create([
            'vm_id' => $vm->id,
            'credential_revision' => 1,
            'hashed_password' => $this->hasher->hash($this->hasher->generatePlaintext()),
            'expires_at' => Carbon::now()->subMinutes(5),
        ]);

        $expired2 = AccessProvision::query()->create([
            'vm_id' => $vm->id,
            'credential_revision' => 2,
            'hashed_password' => $this->hasher->hash($this->hasher->generatePlaintext()),
            'expires_at' => Carbon::now()->subSecond(),
        ]);

        $expiredAlreadyNull = AccessProvision::query()->create([
            'vm_id' => $vm->id,
            'credential_revision' => 3,
            'hashed_password' => null,
            'expires_at' => Carbon::now()->subMinutes(2),
        ]);

        $unexpired = AccessProvision::query()->create([
            'vm_id' => $vm->id,
            'credential_revision' => 4,
            'hashed_password' => $activeHash,
            'expires_at' => Carbon::now()->addMinutes(10),
        ]);

        $cleared = $this->provider->purgeExpired();

        $this->assertSame(2, $cleared);
        $this->assertNull($expired1->fresh()?->hashed_password);
        $this->assertNull($expired2->fresh()?->hashed_password);
        $this->assertNull($expiredAlreadyNull->fresh()?->hashed_password);
        $this->assertSame($activeHash, $unexpired->fresh()?->hashed_password);

        $expired3 = AccessProvision::query()->create([
            'vm_id' => $vm->id,
            'credential_revision' => 5,
            'hashed_password' => $this->hasher->hash($this->hasher->generatePlaintext()),
            'expires_at' => Carbon::now()->subMinute(),
        ]);

        $this->artisan('access:purge-expired')->assertSuccessful();
        $this->assertNull($expired3->fresh()?->hashed_password);
        $this->assertSame($activeHash, $unexpired->fresh()?->hashed_password);
    }

    public function test_instance_spec_builder_injects_cloud_init_credentials_only_for_cloud_init_method(): void
    {
        $harness = SecretLeakHarness::capture();
        $host = Host::create([
            'name' => 'access-builder-host',
            'endpoint_url' => 'https://127.0.0.1:8443',
            'driver' => 'fake',
            'is_active' => true,
            'total_cpu_cores' => 16,
            'total_ram_mb' => 32768,
        ]);
        ensureDefaultPoolId($host);
        $user = User::factory()->create();

        $image = Image::firstOrCreate(
            ['name' => 'images:alpine/3.21'],
            [
                'source' => 'https://images.linuxcontainers.org',
                'protocol' => 'simplestreams',
                'os_type' => 'linux',
                'enabled' => true,
            ]
        );
        $image->hosts()->syncWithoutDetaching([$host->id]);

        ImageTypeProfile::updateOrCreate(
            ['image_id' => $image->id, 'instance_type' => 'virtual-machine'],
            [
                'has_cloud_init' => true,
                'cloud_init_alias_override' => 'alpine/3.21/cloud',
                'has_agent' => false,
                'agent_requires_cdrom' => false,
                'ssh_server' => SshServerMode::Install,
                'default_user' => 'alpine',
                'capabilities_source' => CapabilitiesSource::Declared,
            ]
        );

        $pool = IpPool::create([
            'host_id' => $host->id,
            'name' => 'Access Test Pool',
            'cidr' => '203.0.113.0/24',
            'first_usable' => '203.0.113.10',
            'last_usable' => '203.0.113.50',
            'network_mode' => 'bridged',
            'parent_interface' => 'br0',
            'dns_servers' => ['1.1.1.1'],
        ]);

        $tenantUserData = "#cloud-config\npackage_update: true";
        $cloudInitVm = VirtualMachine::create([
            'user_id' => $user->id,
            'host_id' => $host->id,
            'host_storage_pool_id' => ensureDefaultPoolId($host->id),
            'name' => 'vm-ci-access',
            'incus_project' => 'default',
            'instance_type' => 'virtual-machine',
            'status' => 'provisioning',
            'network_status' => NetworkStatus::Assigned,
            'cpu_cores' => 2,
            'ram_mb' => 2048,
            'disk_gb' => 20,
            'os_image' => 'images:alpine/3.21',
            'ipv4_address' => '203.0.113.21',
            'cloud_init' => ['user-data' => $tenantUserData],
            'access_method' => AccessMethod::CloudInit,
            'default_user' => 'alpine',
            'credential_revision' => 1,
            'ssh_password_auth' => true,
        ]);

        $ciAlloc = IpAllocation::create([
            'pool_id' => $pool->id,
            'address' => inet_pton('203.0.113.21'),
            'ip_string' => '203.0.113.21',
            'virtual_machine_id' => $cloudInitVm->id,
            'user_id' => $user->id,
            'mac_address' => '02:54:cb:00:71:40',
            'status' => 'allocated',
            'allocated_at' => now(),
        ]);

        $sshKey = SshKey::create([
            'user_id' => $user->id,
            'name' => 'test-ed25519',
            'public_key' => 'ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIMockKeyOne test@ognivo',
            'fingerprint' => 'SHA256:mockfingerprint1',
        ]);
        $cloudInitVm->sshKeys()->attach($sshKey->id);

        $plain = $this->hasher->generatePlaintext();
        $hash = $this->hasher->hash($plain);

        AccessProvision::query()->create([
            'vm_id' => $cloudInitVm->id,
            'credential_revision' => 1,
            'hashed_password' => $hash,
            'expires_at' => Carbon::now()->addMinutes(20),
        ]);

        try {
            $builder = new InstanceSpecBuilder;
            $spec = $builder->build($cloudInitVm, $ciAlloc, 'default');

            $this->assertSame('alpine/3.21/cloud', $spec['source']['alias']);
            $this->assertArrayHasKey('cloud-init.user-data', $spec['config']);

            $composedUserData = (string) $spec['config']['cloud-init.user-data'];
            $this->assertStringStartsWith("#cloud-config\n", $composedUserData);
            $parsed = Yaml::parse(substr($composedUserData, strlen("#cloud-config\n")));

            $this->assertIsArray($parsed);
            $this->assertTrue($parsed['package_update'] ?? false);
            $this->assertTrue($parsed['ssh_pwauth'] ?? false);
            $this->assertContains('openssh', $parsed['packages'] ?? []);
            $this->assertSame('alpine', $parsed['users'][0]['name'] ?? null);
            $this->assertSame($hash, $parsed['users'][0]['passwd'] ?? null);
            $this->assertSame([$sshKey->public_key], $parsed['users'][0]['ssh_authorized_keys'] ?? null);

            // Tenant's stored virtual_machines.cloud_init must never be mutated with composed secrets
            $this->assertSame(['user-data' => $tenantUserData], $cloudInitVm->fresh()?->cloud_init);

            // Exec path must NEVER inject hashed passwords or SSH keys into cloud-init
            $execVm = VirtualMachine::create([
                'user_id' => $user->id,
                'host_id' => $host->id,
                'host_storage_pool_id' => ensureDefaultPoolId($host->id),
                'name' => 'vm-exec-access',
                'incus_project' => 'default',
                'instance_type' => 'virtual-machine',
                'status' => 'provisioning',
                'network_status' => NetworkStatus::Assigned,
                'cpu_cores' => 2,
                'ram_mb' => 2048,
                'disk_gb' => 20,
                'os_image' => 'images:alpine/3.21',
                'ipv4_address' => '203.0.113.22',
                'cloud_init' => ['user-data' => $tenantUserData],
                'access_method' => AccessMethod::Exec,
                'default_user' => 'alpine',
                'credential_revision' => 1,
            ]);
            $execVm->sshKeys()->attach($sshKey->id);

            $execAlloc = IpAllocation::create([
                'pool_id' => $pool->id,
                'address' => inet_pton('203.0.113.22'),
                'ip_string' => '203.0.113.22',
                'virtual_machine_id' => $execVm->id,
                'user_id' => $user->id,
                'mac_address' => '02:54:cb:00:71:41',
                'status' => 'allocated',
                'allocated_at' => now(),
            ]);

            AccessProvision::query()->create([
                'vm_id' => $execVm->id,
                'credential_revision' => 1,
                'hashed_password' => $hash,
                'expires_at' => Carbon::now()->addMinutes(20),
            ]);

            $execSpec = $builder->build($execVm, $execAlloc, 'default');
            $this->assertSame($tenantUserData, $execSpec['config']['cloud-init.user-data']);
            $this->assertStringNotContainsString($hash, (string) $execSpec['config']['cloud-init.user-data']);
            $this->assertStringNotContainsString($sshKey->public_key, (string) $execSpec['config']['cloud-init.user-data']);

            $harness->assertNoSecretLeaks([$plain, $hash]);
        } finally {
            $harness->cleanup();
        }
    }

    public function test_extend_ttl_updates_only_rows_with_hash(): void
    {
        $user = User::factory()->create();
        $vm = VirtualMachine::factory()->create(['user_id' => $user->id]);

        $withHash = AccessProvision::query()->create([
            'vm_id' => $vm->id,
            'credential_revision' => 1,
            'hashed_password' => '$6$rounds=5000$abcdefghijklmnop$HashedSecret1234567890',
            'expires_at' => Carbon::now()->subMinute(),
        ]);

        $withoutHash = AccessProvision::query()->create([
            'vm_id' => $vm->id,
            'credential_revision' => 2,
            'hashed_password' => null,
            'expires_at' => Carbon::now()->subMinute(),
            'consumed_at' => Carbon::now()->subMinute(),
        ]);

        $provider = new AccessMaterialProvider;
        $provider->extendTtl($vm->id, 1);
        $provider->extendTtl($vm->id, 2);

        $withHash->refresh();
        $withoutHash->refresh();

        $this->assertTrue($withHash->expires_at->isFuture());
        $this->assertTrue($withoutHash->expires_at->isPast());
    }
}
