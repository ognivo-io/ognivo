<?php

declare(strict_types=1);

namespace App\DTO\Storage;

use App\Support\Cast;

/**
 * Immutable DTO for attaching a custom storage volume to an instance.
 */
final readonly class AttachStorageVolumeDTO
{
    public function __construct(
        public int $virtualMachineId,
        public ?string $mountPath = null,
        public bool $readonly = false,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            virtualMachineId: Cast::int($data['virtual_machine_id'] ?? 0),
            mountPath: Cast::stringOrNull($data['mount_path'] ?? null),
            readonly: Cast::bool($data['readonly'] ?? false),
        );
    }
}
