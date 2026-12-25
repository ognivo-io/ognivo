<?php

declare(strict_types=1);

namespace App\DTO\Storage;

use App\Support\Cast;

/**
 * Immutable DTO for scaling up a custom storage volume.
 */
final readonly class ResizeStorageVolumeDTO
{
    public function __construct(
        public int $sizeGb,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            sizeGb: Cast::int($data['size_gb'] ?? 0),
        );
    }
}
