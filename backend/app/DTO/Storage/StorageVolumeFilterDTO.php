<?php

declare(strict_types=1);

namespace App\DTO\Storage;

use App\Support\Cast;

/**
 * Immutable DTO for filtering and paginating storage volumes (shared tenant and admin).
 */
final readonly class StorageVolumeFilterDTO
{
    public function __construct(
        public ?int $userId = null,
        public ?int $hostId = null,
        public ?int $virtualMachineId = null,
        public ?string $status = null,
        public ?string $contentType = null,
        public ?string $search = null,
        public int $perPage = 15,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data, ?int $forcedUserId = null): self
    {
        $perPage = Cast::int($data['per_page'] ?? 15, 15);

        return new self(
            userId: $forcedUserId ?? Cast::intOrNull($data['user_id'] ?? null),
            hostId: Cast::intOrNull($data['host_id'] ?? null),
            virtualMachineId: Cast::intOrNull($data['virtual_machine_id'] ?? null),
            status: Cast::stringOrNull($data['status'] ?? null),
            contentType: Cast::stringOrNull($data['content_type'] ?? null),
            search: Cast::stringOrNull($data['search'] ?? null),
            perPage: max(1, min(100, $perPage)),
        );
    }
}
