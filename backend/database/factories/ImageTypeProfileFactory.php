<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\Image\CapabilitiesSource;
use App\Enums\Image\SshServerMode;
use App\Models\Image;
use App\Models\ImageTypeProfile;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ImageTypeProfile>
 */
final class ImageTypeProfileFactory extends Factory
{
    protected $model = ImageTypeProfile::class;

    /**
     * Define the model's default state.
     *
     * @return array<model-property<ImageTypeProfile>, mixed>
     */
    public function definition(): array
    {
        return [
            'image_id' => Image::factory(),
            'instance_type' => 'container',
            'has_cloud_init' => false,
            'cloud_init_alias_override' => null,
            'has_agent' => false,
            'agent_requires_cdrom' => false,
            'ssh_server' => SshServerMode::Install,
            'default_user' => 'root',
            'capabilities_source' => CapabilitiesSource::Declared,
            'discovered_metadata' => null,
        ];
    }

    /**
     * Configure the profile for a container instance type.
     */
    public function forContainer(): static
    {
        return $this->state(fn (array $attributes): array => [
            'instance_type' => 'container',
            'has_cloud_init' => false,
            'cloud_init_alias_override' => null,
            'has_agent' => false,
            'agent_requires_cdrom' => false,
            'ssh_server' => SshServerMode::Install,
            'default_user' => 'root',
            'capabilities_source' => CapabilitiesSource::Declared,
        ]);
    }

    /**
     * Configure the profile for a virtual-machine instance type.
     */
    public function forVirtualMachine(bool $hasAgent = true, bool $hasCloudInit = true): static
    {
        return $this->state(fn (array $attributes): array => [
            'instance_type' => 'virtual-machine',
            'has_cloud_init' => $hasCloudInit,
            'has_agent' => $hasAgent,
            'agent_requires_cdrom' => false,
            'ssh_server' => SshServerMode::Install,
            'default_user' => 'root',
            'capabilities_source' => CapabilitiesSource::Declared,
        ]);
    }
}
