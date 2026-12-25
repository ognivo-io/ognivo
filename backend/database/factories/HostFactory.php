<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\Storage\InstanceTypeScope;
use App\Enums\Storage\StorageDriver;
use App\Enums\Storage\StoragePoolStatus;
use App\Enums\Storage\StoragePoolUsage;
use App\Models\Host;
use App\Models\HostStoragePool;
use App\States\Host\Ok;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Host>
 */
class HostFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => fake()->unique()->slug(),
            'region' => fake()->city(),
            'endpoint_url' => 'https://'.fake()->ipv4().':8443',
            'driver' => 'fake',
            'status' => Ok::class,
            'needs_retrust' => false,
            'is_active' => true,
            'total_cpu_cores' => 32,
            'total_ram_mb' => 65536,
            'capacity_source' => 'discovered',
            'capacity_synced_at' => now(),
        ];
    }

    /**
     * Ensure every factory-created host starts with a default active ZFS pool.
     */
    public function configure(): static
    {
        return $this->afterCreating(static function (Host $host): void {
            if ($host->storagePools()->exists()) {
                return;
            }

            HostStoragePool::query()->create([
                'host_id' => $host->id,
                'name' => 'default',
                'driver' => StorageDriver::Zfs,
                'status' => StoragePoolStatus::Created,
                'usage' => StoragePoolUsage::InstancesAndVolumes,
                'allowed_instance_types' => InstanceTypeScope::Both,
                'is_default' => true,
                'default_marker' => 1,
                'is_active' => true,
                'needs_review' => false,
                'allow_snapshots' => true,
                'total_gb' => 4000,
                'used_gb' => 0,
                'disk_overcommit' => 1.00,
                'max_physical_usage_percent' => 85,
                'synced_at' => now(),
            ]);
        });
    }
}
