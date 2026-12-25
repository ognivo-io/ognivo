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
        public ?int $hostStoragePoolId = null,
        public ?int $virtualMachineId = null,
        public ?string $status = null,
        public ?string $contentType = null,
        public ?string $attachmentState = null,
        public ?string $search = null,
        public int $perPage = 15,
        public bool $allowAdminFilters = false,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(
        array $data,
        ?int $forcedUserId = null,
        bool $allowAdminFilters = false,
    ): self {
        $perPage = Cast::int($data['per_page'] ?? 15, 15);
        $rawAttachmentState = Cast::stringOrNull($data['attachment_state'] ?? null);
        $normalizedAttachmentState = $rawAttachmentState !== null ? strtolower(trim($rawAttachmentState)) : null;
        $attachmentState = in_array($normalizedAttachmentState, ['attached', 'unattached'], true)
            ? $normalizedAttachmentState
            : null;

        return new self(
            userId: $forcedUserId ?? Cast::intOrNull($data['user_id'] ?? null),
            hostId: Cast::intOrNull($data['host_id'] ?? null),
            hostStoragePoolId: $allowAdminFilters ? Cast::intOrNull($data['host_storage_pool_id'] ?? null) : null,
            virtualMachineId: Cast::intOrNull($data['virtual_machine_id'] ?? null),
            status: Cast::stringOrNull($data['status'] ?? null),
            contentType: Cast::stringOrNull($data['content_type'] ?? null),
            attachmentState: $attachmentState,
            search: Cast::stringOrNull($data['search'] ?? null),
            perPage: max(1, min(100, $perPage)),
            allowAdminFilters: $allowAdminFilters,
        );
    }
}
