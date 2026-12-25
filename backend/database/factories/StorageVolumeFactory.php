<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\Storage\VolumeContentType;
use App\Models\Host;
use App\Models\HostStoragePool;
use App\Models\StorageVolume;
use App\Models\User;
use App\States\StorageVolume\Available;
use App\States\StorageVolume\Creating;
use App\States\StorageVolume\Deleting;
use App\States\StorageVolume\Failed;
use App\States\StorageVolume\Resizing;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Factory for generating StorageVolume instances for tests.
 *
 * @extends Factory<StorageVolume>
 */
final class StorageVolumeFactory extends Factory
{
    /**
     * @var class-string<StorageVolume>
     */
    protected $model = StorageVolume::class;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'host_id' => Host::factory(),
            'host_storage_pool_id' => static function (array $attributes): int {
                $hostId = $attributes['host_id'] ?? null;
                if ($hostId instanceof Host) {
                    $pool = $hostId->storagePools()->first();
                    if ($pool !== null) {
                        return $pool->id;
                    }

                    return HostStoragePool::factory()->defaultPool()->create(['host_id' => $hostId->id])->id;
                }

                if (is_int($hostId)) {
                    $pool = HostStoragePool::where('host_id', $hostId)->first();
                    if ($pool !== null) {
                        return $pool->id;
                    }

                    return HostStoragePool::factory()->defaultPool()->create(['host_id' => $hostId])->id;
                }

                $host = Host::factory()->create();
                $pool = $host->storagePools()->first();

                return $pool !== null
                    ? $pool->id
                    : HostStoragePool::factory()->defaultPool()->create(['host_id' => $host->id])->id;
            },
            'label' => 'vol-'.strtolower(Str::random(8)),
            'incus_name' => StorageVolume::generateIncusName(),
            'incus_project' => static function (array $attributes): string {
                $userId = $attributes['user_id'] ?? null;
                if ($userId instanceof User) {
                    return $userId->project_name !== null && $userId->project_name !== '' ? $userId->project_name : 'proj-'.$userId->id;
                }

                if (is_int($userId)) {
                    $user = User::find($userId);
                    if ($user !== null) {
                        return $user->project_name !== null && $user->project_name !== '' ? $user->project_name : 'proj-'.$user->id;
                    }
                }

                return 'proj-'.Str::uuid()->toString();
            },
            'content_type' => VolumeContentType::Block->value,
            'size_gb' => 20,
            'status' => Available::$name,
            'resources_held' => true,
            'error' => null,
        ];
    }

    public function creatingState(): static
    {
        return $this->state(['status' => Creating::$name, 'resources_held' => true]);
    }

    public function available(): static
    {
        return $this->state(['status' => Available::$name, 'resources_held' => true]);
    }

    public function resizing(): static
    {
        return $this->state(['status' => Resizing::$name, 'resources_held' => true]);
    }

    public function deleting(): static
    {
        return $this->state(['status' => Deleting::$name, 'resources_held' => true]);
    }

    public function failed(bool $resourcesHeld = false): static
    {
        return $this->state(['status' => Failed::$name, 'resources_held' => $resourcesHeld]);
    }

    public function filesystem(): static
    {
        return $this->state(['content_type' => VolumeContentType::Filesystem->value]);
    }

    public function block(): static
    {
        return $this->state(['content_type' => VolumeContentType::Block->value]);
    }
}
