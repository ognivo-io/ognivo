<?php

declare(strict_types=1);

namespace App\DTO\Vm;

use Illuminate\Http\Request;

/**
 * Immutable filter DTO for listing virtual machines with pagination.
 */
final readonly class VmFilterDTO
{
    public function __construct(
        public ?int $userId = null,
        public ?int $hostId = null,
        public ?string $status = null,
        public ?string $instanceType = null,
        public ?string $search = null,
        public int $perPage = 10,
    ) {}

    public static function fromRequest(Request $request, bool $isAdmin): self
    {
        return new self(
            userId: $isAdmin && $request->filled('user_id') ? $request->integer('user_id') : null,
            hostId: $request->filled('host_id') ? $request->integer('host_id') : null,
            status: $request->filled('status') ? $request->string('status')->value() : null,
            instanceType: $request->filled('instance_type') ? $request->string('instance_type')->value() : null,
            search: $request->filled('search') ? $request->string('search')->value() : null,
            perPage: max(1, min(100, $request->integer('per_page', 10))),
        );
    }
}
