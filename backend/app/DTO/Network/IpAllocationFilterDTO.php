<?php

declare(strict_types=1);

namespace App\DTO\Network;

use Illuminate\Http\Request;

/**
 * Immutable filter DTO for paginated IP address listings within a pool.
 */
final readonly class IpAllocationFilterDTO
{
    public function __construct(
        public string $state = 'all',
        public ?string $search = null,
        public int $page = 1,
        public int $perPage = 50,
    ) {}

    public static function fromRequest(Request $request): self
    {
        $search = $request->filled('search') ? trim($request->string('search')->value()) : null;
        if ($search === '') {
            $search = null;
        }

        return new self(
            state: $request->filled('state') ? $request->string('state')->value() : 'all',
            search: $search,
            page: $request->filled('page') ? $request->integer('page') : 1,
            perPage: $request->filled('per_page') ? $request->integer('per_page') : 50,
        );
    }
}
