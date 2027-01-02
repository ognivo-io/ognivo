<?php

declare(strict_types=1);

namespace Tests;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\DB;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (app()->bound('cache')) {
            cache()->flush();
        }

        $uses = array_flip(class_uses_recursive(static::class));
        if (isset($uses[RefreshDatabase::class])) {
            $this->seedTestingDefaults();
        }
    }

    private function seedTestingDefaults(): void
    {
        $now = now();

        DB::table('quota_groups')->insertOrIgnore([
            [
                'name' => 'Standard Tier',
                'description' => 'Default standard resource quota assigned to new user registrations',
                'is_default' => true,
                'max_vms' => 2,
                'max_cpu_cores' => 4,
                'max_ram_mb' => 4096,
                'max_storage_gb' => 80,
                'max_ips' => 1,
                'max_snapshots' => 3,
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'name' => 'Developer Tier',
                'description' => 'Expanded capacity for active developers and multi-service container stacks',
                'is_default' => false,
                'max_vms' => 8,
                'max_cpu_cores' => 16,
                'max_ram_mb' => 16384,
                'max_storage_gb' => 300,
                'max_ips' => 4,
                'max_snapshots' => 10,
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'name' => 'Tier 3',
                'description' => 'Maximum resource allocations for production clustering and heavy compute workloads',
                'is_default' => false,
                'max_vms' => 32,
                'max_cpu_cores' => 64,
                'max_ram_mb' => 65536,
                'max_storage_gb' => 1500,
                'max_ips' => 16,
                'max_snapshots' => 30,
                'created_at' => $now,
                'updated_at' => $now,
            ],
        ]);

        $testImages = [
            'ubuntu/24.04',
            'images:ubuntu/24.04',
            'ubuntu:24.04',
            'images:debian/12',
            'debian:12',
            'images:alpine/3.21',
            'images:alpine/3.20',
            'images:alpine/3.19',
        ];

        foreach ($testImages as $imageName) {
            DB::table('images')->insertOrIgnore([
                'name' => $imageName,
                'source' => $imageName === 'ubuntu:24.04'
                    ? 'https://cloud-images.ubuntu.com/releases'
                    : 'https://images.linuxcontainers.org',
                'protocol' => 'simplestreams',
                'os_type' => 'linux',
                'enabled' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        $seededImages = DB::table('images')
            ->whereIn('name', $testImages)
            ->pluck('id', 'name');

        $profiles = [];
        foreach ($seededImages as $imageName => $imageId) {
            $nameString = (string) $imageName;
            $isUbuntu = str_contains($nameString, 'ubuntu');
            $isDebian = str_contains($nameString, 'debian');

            $profiles[] = [
                'image_id' => (int) $imageId,
                'instance_type' => 'container',
                'has_cloud_init' => false,
                'cloud_init_alias_override' => null,
                'has_agent' => false,
                'agent_requires_cdrom' => false,
                'ssh_server' => 'install',
                'default_user' => 'root',
                'capabilities_source' => 'declared',
                'created_at' => $now,
                'updated_at' => $now,
            ];

            $profiles[] = [
                'image_id' => (int) $imageId,
                'instance_type' => 'virtual-machine',
                'has_cloud_init' => $isUbuntu || $isDebian,
                'cloud_init_alias_override' => match (true) {
                    $isUbuntu => 'ubuntu/24.04/cloud',
                    $isDebian => 'debian/12/cloud',
                    default => null,
                },
                'has_agent' => true,
                'agent_requires_cdrom' => false,
                'ssh_server' => 'install',
                'default_user' => match (true) {
                    $isUbuntu => 'ubuntu',
                    $isDebian => 'debian',
                    default => 'root',
                },
                'capabilities_source' => 'declared',
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        if ($profiles !== []) {
            DB::table('image_type_profiles')->insertOrIgnore($profiles);
        }

        DB::table('system_settings')->insertOrIgnore([
            'key' => 'setup.completed_at',
            'value' => json_encode($now->toISOString()),
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }
}
