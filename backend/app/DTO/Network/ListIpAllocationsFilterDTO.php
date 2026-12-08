<?php

declare(strict_types=1);

namespace App\DTO\Network;

use App\Support\Cast;

/**
 * Immutable filter DTO for listing or paginating user IP allocations.
 */
final readonly class ListIpAllocationsFilterDTO
{
    public function __construct(
        public ?int $userId = null,
        public ?int $hostId = null,
        public ?int $poolId = null,
        public ?int $ipVersion = null,
        public ?string $status = null,
        public ?string $search = null,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        $rawIpVersion = Cast::intOrNull($data['ip_version'] ?? null);
        $ipVersion = ($rawIpVersion === 4 || $rawIpVersion === 6) ? $rawIpVersion : null;

        $rawStatus = Cast::stringOrNull($data['status'] ?? null);
        $status = ($rawStatus !== null && $rawStatus !== '') ? $rawStatus : null;

        $rawSearch = Cast::stringOrNull($data['search'] ?? null);
        $trimmedSearch = $rawSearch !== null ? trim($rawSearch) : '';
        $search = $trimmedSearch !== '' ? $trimmedSearch : null;

        return new self(
            userId: Cast::intOrNull($data['user_id'] ?? null),
            hostId: Cast::intOrNull($data['host_id'] ?? null),
            poolId: Cast::intOrNull($data['pool_id'] ?? null),
            ipVersion: $ipVersion,
            status: $status,
            search: $search,
        );
    }
}
