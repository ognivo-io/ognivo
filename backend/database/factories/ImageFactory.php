<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Image;
use App\Models\ImageTypeProfile;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Image>
 */
final class ImageFactory extends Factory
{
    protected $model = Image::class;

    /**
     * Define the model's default state.
     *
     * @return array<model-property<Image>, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => fake()->unique()->word().'/'.fake()->numerify('#.##'),
            'alias' => fake()->words(2, true),
            'source' => 'https://images.linuxcontainers.org',
            'protocol' => 'simplestreams',
            'os_type' => 'linux',
            'enabled' => true,
        ];
    }

    /**
     * Create usable container and virtual-machine capability profiles after creating the image.
     *
     * @param  array<string, mixed>  $overrides
     */
    public function withProfiles(array $overrides = []): static
    {
        return $this->afterCreating(function (Image $image) use ($overrides): void {
            /** @var array<string, mixed> $containerOverrides */
            $containerOverrides = is_array($overrides['container'] ?? null) ? $overrides['container'] : [];
            /** @var array<string, mixed> $vmOverrides */
            $vmOverrides = is_array($overrides['virtual-machine'] ?? null) ? $overrides['virtual-machine'] : [];
            $sharedOverrides = array_diff_key($overrides, ['container' => true, 'virtual-machine' => true]);

            ImageTypeProfile::factory()
                ->forContainer()
                ->state(fn (array $attributes): array => array_merge(
                    $sharedOverrides,
                    $containerOverrides,
                    ['image_id' => $image->id],
                ))
                ->create();

            ImageTypeProfile::factory()
                ->forVirtualMachine()
                ->state(fn (array $attributes): array => array_merge(
                    $sharedOverrides,
                    $vmOverrides,
                    ['image_id' => $image->id],
                ))
                ->create();
        });
    }
}
