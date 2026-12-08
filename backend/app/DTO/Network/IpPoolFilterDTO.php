<?php

declare(strict_types=1);

namespace App\DTO\Network;

use Illuminate\Http\Request;

/**
 * Immutable filter DTO for listing IP subnet pools with pagination.
 */
final readonly class IpPoolFilterDTO
{
    public function __construct(
        public ?int $hostId = null,
        public int $perPage = 15,
    ) {}

    public static function fromRequest(Request $request): self
    {
        return new self(
            hostId: $request->filled('host_id') ? $request->integer('host_id') : null,
            perPage: max(1, min(100, $request->integer('per_page', 15))),
        );
    }
}
