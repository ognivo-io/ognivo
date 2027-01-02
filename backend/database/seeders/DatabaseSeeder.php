<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Enums\Image\CapabilitiesSource;
use App\Enums\Image\SshServerMode;
use App\Enums\Storage\InstanceTypeScope;
use App\Enums\Storage\StorageDriver;
use App\Enums\Storage\StoragePoolStatus;
use App\Enums\Storage\StoragePoolUsage;
use App\Models\Host;
use App\Models\HostStoragePool;
use App\Models\Image;
use App\Models\ImageTypeProfile;
use App\Models\IpPool;
use App\Models\QuotaGroup;
use App\Models\SystemSetting;
use App\Models\User;
use App\Models\UserQuota;
use App\Models\VirtualMachine;
use App\Services\AuthService;
use Illuminate\Database\Seeder;
use Spatie\Permission\Models\Role;

final class DatabaseSeeder extends Seeder
{
    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        if (app()->isProduction()) {
            throw new \RuntimeException('DatabaseSeeder cannot be run in production environment.');
        }

        // 1. Roles
        $adminRole = Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        $customerRole = Role::firstOrCreate(['name' => 'customer', 'guard_name' => 'web']);

        // 2. Quota Groups
        $standardTier = QuotaGroup::firstOrCreate(
            ['name' => 'Standard Tier'],
            [
                'description' => 'Default standard resource quota assigned to new user registrations',
                'is_default' => true,
                'max_vms' => 2,
                'max_cpu_cores' => 4,
                'max_ram_mb' => 4096,
                'max_storage_gb' => 80,
                'max_ips' => 1,
                'max_snapshots' => 3,
            ]
        );

        QuotaGroup::firstOrCreate(
            ['name' => 'Developer Tier'],
            [
                'description' => 'Expanded capacity for active developers and multi-service container stacks',
                'is_default' => false,
                'max_vms' => 8,
                'max_cpu_cores' => 16,
                'max_ram_mb' => 16384,
                'max_storage_gb' => 300,
                'max_ips' => 4,
                'max_snapshots' => 10,
            ]
        );

        QuotaGroup::firstOrCreate(
            ['name' => 'Performance Tier'],
            [
                'description' => 'Maximum resource allocations for production clustering and heavy compute workloads',
                'is_default' => false,
                'max_vms' => 32,
                'max_cpu_cores' => 64,
                'max_ram_mb' => 65536,
                'max_storage_gb' => 1500,
                'max_ips' => 16,
                'max_snapshots' => 30,
            ]
        );

        // 3. Allowed OS Images
        $defaultImages = [
            [
                'name' => 'ubuntu/24.04',
                'alias' => 'Ubuntu 24.04 LTS',
                'source' => 'https://images.linuxcontainers.org',
                'protocol' => 'simplestreams',
                'os_type' => 'linux',
                'enabled' => true,
            ],
            [
                'name' => 'debian/12',
                'alias' => 'Debian 12',
                'source' => 'https://images.linuxcontainers.org',
                'protocol' => 'simplestreams',
                'os_type' => 'linux',
                'enabled' => true,
            ],
            [
                'name' => 'alpine/3.21',
                'alias' => 'Alpine 3.21',
                'source' => 'https://images.linuxcontainers.org',
                'protocol' => 'simplestreams',
                'os_type' => 'linux',
                'enabled' => true,
            ],
        ];

        $vmProfileDefaults = [
            'ubuntu/24.04' => [
                'has_cloud_init' => true,
                'cloud_init_alias_override' => 'ubuntu/24.04/cloud',
                'has_agent' => true,
                'default_user' => 'ubuntu',
            ],
            'debian/12' => [
                'has_cloud_init' => true,
                'cloud_init_alias_override' => 'debian/12/cloud',
                'has_agent' => true,
                'default_user' => 'debian',
            ],
            'alpine/3.21' => [
                'has_cloud_init' => false,
                'cloud_init_alias_override' => null,
                'has_agent' => true,
                'default_user' => 'alpine',
            ],
        ];

        $imageIds = [];
        foreach ($defaultImages as $imgData) {
            $image = Image::firstOrCreate(['name' => $imgData['name']], $imgData);
            $imageIds[] = $image->id;

            $vmConfig = $vmProfileDefaults[$imgData['name']];

            ImageTypeProfile::firstOrCreate(
                ['image_id' => $image->id, 'instance_type' => 'container'],
                [
                    'has_cloud_init' => false,
                    'cloud_init_alias_override' => null,
                    'has_agent' => false,
                    'agent_requires_cdrom' => false,
                    'ssh_server' => SshServerMode::Install,
                    'default_user' => $vmConfig['default_user'],
                    'capabilities_source' => CapabilitiesSource::Declared,
                ]
            );

            ImageTypeProfile::firstOrCreate(
                ['image_id' => $image->id, 'instance_type' => 'virtual-machine'],
                [
                    'has_cloud_init' => $vmConfig['has_cloud_init'],
                    'cloud_init_alias_override' => $vmConfig['cloud_init_alias_override'],
                    'has_agent' => $vmConfig['has_agent'],
                    'agent_requires_cdrom' => false,
                    'ssh_server' => SshServerMode::Install,
                    'default_user' => $vmConfig['default_user'],
                    'capabilities_source' => CapabilitiesSource::Declared,
                ]
            );
        }

        // 4. Default Admin User
        $authService = app(AuthService::class);
        $admin = User::firstOrCreate(
            ['email' => 'admin@ognivo.local'],
            [
                'name' => 'System Administrator',
                ...$authService->generateCredentials('password'),
            ]
        );
        $admin->assignRole($adminRole);

        UserQuota::firstOrCreate(
            ['user_id' => $admin->id],
            [
                'max_vms' => -1,
                'max_cpu_cores' => -1,
                'max_ram_mb' => -1,
                'max_storage_gb' => -1,
                'max_volumes' => -1,
                'max_volume_storage_gb' => -1,
                'max_ips' => -1,
                'max_snapshots' => -1,
            ]
        );

        // 5. Default Demo Customer
        $customer = User::firstOrCreate(
            ['email' => 'customer@ognivo.local'],
            [
                'name' => 'Demo Customer',
                ...$authService->generateCredentials('password'),
                'quota_group_id' => $standardTier->id,
            ]
        );
        $customer->assignRole($customerRole);

        UserQuota::firstOrCreate(
            ['user_id' => $customer->id],
            [
                'quota_group_id' => $standardTier->id,
                'max_vms' => 3,
                'max_cpu_cores' => 6,
                'max_ram_mb' => 8192,
                'max_storage_gb' => 120,
                'max_ips' => 2,
                'max_snapshots' => 3,
            ]
        );

        // 6. Default Demo Hosts
        $euWest = Host::firstOrCreate(
            ['name' => 'eu-west-1'],
            [
                'region' => 'Europe West (Frankfurt)',
                'endpoint_url' => 'https://eu-west-1.incus.local:8443',
                'driver' => 'fake',
                'is_active' => true,
                'total_cpu_cores' => 64,
                'total_ram_mb' => 262144,
                'capacity_source' => 'discovered',
                'capacity_synced_at' => now(),
            ]
        );
        $usEast = Host::firstOrCreate(
            ['name' => 'us-east-1'],
            [
                'region' => 'US East (N. Virginia)',
                'endpoint_url' => 'https://us-east-1.incus.local:8443',
                'driver' => 'fake',
                'is_active' => true,
                'total_cpu_cores' => 64,
                'total_ram_mb' => 262144,
                'capacity_source' => 'discovered',
                'capacity_synced_at' => now(),
            ]
        );
        $bgSofia = Host::firstOrCreate(
            ['name' => 'bg-sofia-1'],
            [
                'region' => 'Europe East (Sofia)',
                'endpoint_url' => 'https://bg-sofia-1.incus.local:8443',
                'driver' => 'fake',
                'is_active' => true,
                'total_cpu_cores' => 32,
                'total_ram_mb' => 131072,
                'capacity_source' => 'discovered',
                'capacity_synced_at' => now(),
            ]
        );
        $hosts = [$euWest, $usEast, $bgSofia];

        foreach ($hosts as $host) {
            $host->images()->syncWithoutDetaching($imageIds);

            HostStoragePool::firstOrCreate(
                ['host_id' => $host->id, 'name' => 'default'],
                [
                    'driver' => StorageDriver::Zfs,
                    'status' => StoragePoolStatus::Created,
                    'usage' => StoragePoolUsage::InstancesAndVolumes,
                    'allowed_instance_types' => InstanceTypeScope::Both,
                    'is_default' => true,
                    'default_marker' => 1,
                    'is_active' => true,
                    'needs_review' => false,
                    'allow_snapshots' => true,
                    'total_gb' => $host->name === 'bg-sofia-1' ? 4000 : 8000,
                    'used_gb' => 0,
                    'disk_overcommit' => 1.00,
                    'max_physical_usage_percent' => 85,
                    'synced_at' => now(),
                ]
            );
        }

        // Secondary pool on eu-west-1 to exercise multi-pool UI and placement
        HostStoragePool::firstOrCreate(
            ['host_id' => $euWest->id, 'name' => 'lvm-fast'],
            [
                'driver' => StorageDriver::Lvm,
                'status' => StoragePoolStatus::Created,
                'usage' => StoragePoolUsage::Volumes,
                'allowed_instance_types' => InstanceTypeScope::Both,
                'is_default' => false,
                'default_marker' => null,
                'is_active' => true,
                'needs_review' => false,
                'allow_snapshots' => true,
                'total_gb' => 2000,
                'used_gb' => 0,
                'disk_overcommit' => 1.00,
                'max_physical_usage_percent' => 85,
                'synced_at' => now(),
            ]
        );

        // 7. Default IP Pool
        $primaryHost = Host::where('is_active', true)->first() ?? Host::first();
        if ($primaryHost !== null) {
            IpPool::firstOrCreate(
                ['name' => 'Default Public IPv4 Pool'],
                [
                    'host_id' => $primaryHost->id,
                    'cidr' => '198.51.100.0/24',
                    'first_usable' => '198.51.100.1',
                    'last_usable' => '198.51.100.254',
                    'network_mode' => 'routed',
                    'parent_interface' => 'eth0',
                    'subnet' => '198.51.100.0/24',
                    'gateway' => '198.51.100.1',
                    'dns_servers' => ['1.1.1.1', '8.8.8.8'],
                    'excluded_ips' => [],
                    'ip_version' => 4,
                    'cooldown_seconds' => 300,
                    'is_public' => true,
                    'active' => true,
                    'description' => 'Default IPv4 routed address pool for development',
                ]
            );
        }

        // 8. Default Development Instances (Containers & VMs)
        if ($primaryHost !== null) {
            $primaryDefaultPool = HostStoragePool::query()
                ->where('host_id', $primaryHost->id)
                ->where('is_default', true)
                ->firstOrFail();

            VirtualMachine::firstOrCreate(
                ['name' => 'dev-container-01'],
                [
                    'user_id' => $customer->id,
                    'host_id' => $primaryHost->id,
                    'host_storage_pool_id' => $primaryDefaultPool->id,
                    'incus_project' => 'default',
                    'instance_type' => 'container',
                    'status' => 'running',
                    'cpu_cores' => 2,
                    'ram_mb' => 2048,
                    'disk_gb' => 20,
                    'os_image' => 'ubuntu/24.04',
                    'ipv4_address' => '198.51.100.10',
                ]
            );

            VirtualMachine::firstOrCreate(
                ['name' => 'dev-vm-01'],
                [
                    'user_id' => $customer->id,
                    'host_id' => $primaryHost->id,
                    'host_storage_pool_id' => $primaryDefaultPool->id,
                    'incus_project' => 'default',
                    'instance_type' => 'virtual-machine',
                    'status' => 'running',
                    'cpu_cores' => 2,
                    'ram_mb' => 2048,
                    'disk_gb' => 25,
                    'os_image' => 'debian/12',
                    'ipv4_address' => '198.51.100.11',
                ]
            );
        }

        // 9. Mark setup wizard completed for seeded development environments
        SystemSetting::firstOrCreate(
            ['key' => 'setup.completed_at'],
            ['value' => now()->toISOString()]
        );
    }
}
