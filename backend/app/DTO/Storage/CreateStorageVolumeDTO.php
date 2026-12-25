<?php

declare(strict_types=1);

namespace App\DTO\Storage;

use App\Enums\Storage\VolumeContentType;
use App\Support\Cast;

/**
 * Immutable DTO for creating a custom storage volume (Flow A inline or Flow B standalone).
 */
final readonly class CreateStorageVolumeDTO
{
    public function __construct(
        public int $userId,
        public string $label,
        public VolumeContentType $contentType,
        public int $sizeGb,
        public ?int $hostId = null,
        public ?int $virtualMachineId = null,
        public ?string $mountPath = null,
        public bool $readonly = false,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data, int $userId): self
    {
        return new self(
            userId: $userId,
            label: strtolower(trim(Cast::string($data['label'] ?? ''))),
            contentType: VolumeContentType::from(Cast::string($data['content_type'] ?? 'block')),
            sizeGb: Cast::int($data['size_gb'] ?? 0),
            hostId: Cast::intOrNull($data['host_id'] ?? null),
            virtualMachineId: Cast::intOrNull($data['virtual_machine_id'] ?? null),
            mountPath: Cast::stringOrNull($data['mount_path'] ?? null),
            readonly: Cast::bool($data['readonly'] ?? false),
        );
    }
}
