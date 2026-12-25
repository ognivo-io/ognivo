<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\Vm\AccessMethod;
use App\Enums\Vm\AccessStatus;
use App\Models\Host;
use App\Models\HostStoragePool;
use App\Models\User;
use App\Models\VirtualMachine;
use App\States\Vm\Running;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<VirtualMachine>
 */
class VirtualMachineFactory extends Factory
{
    protected $model = VirtualMachine::class;

    /**
     * Define the model's default state.
     *
     * @return array<model-property<VirtualMachine>, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'host_id' => null,
            'host_storage_pool_id' => function (array $attributes): int {
                $hostId = $attributes['host_id'] ?? null;
                $resolvedHostId = self::resolveHostId($hostId);

                $pool = HostStoragePool::query()
                    ->where('host_id', $resolvedHostId)
                    ->orderByDesc('is_default')
                    ->orderBy('id')
                    ->first();

                if ($pool instanceof HostStoragePool) {
                    return $pool->id;
                }

                return HostStoragePool::factory()->defaultPool()->create([
                    'host_id' => $resolvedHostId,
                ])->id;
            },
            'name' => 'vm-'.$this->faker->unique()->lexify('??????'),
            'incus_project' => 'default',
            'instance_type' => 'virtual-machine',
            'status' => Running::class,
            'cpu_cores' => 2,
            'ram_mb' => 2048,
            'disk_gb' => 20,
            'os_image' => 'ubuntu:24.04',
            'access_method' => AccessMethod::Exec,
            'access_status' => AccessStatus::Applied,
            'credential_revision' => 1,
        ];
    }

    private static function resolveHostId(mixed $hostId): int
    {
        if ($hostId instanceof Host) {
            return $hostId->id;
        }

        if (is_numeric($hostId)) {
            return (int) $hostId;
        }

        $host = Host::factory()->create();

        return $host->id;
    }
}
