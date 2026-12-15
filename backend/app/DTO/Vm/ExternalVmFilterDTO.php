<?php

declare(strict_types=1);

namespace App\DTO\Vm;

use Illuminate\Http\Request;

/**
 * Immutable filter DTO for listing virtual machines via the external API.
 */
final readonly class ExternalVmFilterDTO
{
    public function __construct(
        public ?int $userId = null,
        public ?string $status = null,
        public int $perPage = 15,
    ) {}

    public static function fromRequest(Request $request): self
    {
        return new self(
            userId: $request->filled('user_id') ? $request->integer('user_id') : null,
            status: $request->filled('status') ? $request->string('status')->value() : null,
            perPage: max(1, min(100, $request->integer('per_page', 15))),
        );
    }
}
