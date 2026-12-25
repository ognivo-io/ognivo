<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\Storage\InstanceTypeScope;
use App\Enums\Storage\StorageDriver;
use App\Enums\Storage\StoragePoolStatus;
use App\Enums\Storage\StoragePoolUsage;
use App\Models\Host;
use App\Models\HostStoragePool;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<HostStoragePool>
 */
class HostStoragePoolFactory extends Factory
{
    protected $model = HostStoragePool::class;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'host_id' => Host::factory(),
            'name' => 'pool-'.$this->faker->unique()->lexify('??????'),
            'driver' => StorageDriver::Zfs,
            'status' => StoragePoolStatus::Created,
            'usage' => StoragePoolUsage::InstancesAndVolumes,
            'allowed_instance_types' => InstanceTypeScope::Both,
            'is_default' => false,
            'default_marker' => null,
            'is_active' => true,
            'needs_review' => false,
            'allow_snapshots' => true,
            'driver_config' => null,
            'total_gb' => 4000,
            'used_gb' => 0,
            'manual_total_gb' => null,
            'disk_reserve_gb' => null,
            'disk_overcommit' => 1.00,
            'max_physical_usage_percent' => 85,
            'max_volume_size_gb' => null,
            'synced_at' => now(),
        ];
    }

    /**
     * Mark this pool as the default active instance-eligible pool for its host.
     */
    public function defaultPool(string $name = 'default'): static
    {
        return $this->state(fn (): array => [
            'name' => $name,
            'is_default' => true,
            'default_marker' => 1,
            'is_active' => true,
            'needs_review' => false,
        ]);
    }
}
