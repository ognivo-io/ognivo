<?php

declare(strict_types=1);

namespace App\DTO\User;

use Illuminate\Http\Request;

/**
 * Immutable filter DTO for listing and paginating tenant users.
 */
final readonly class UserFilterDTO
{
    public function __construct(
        public ?int $userId = null,
        public ?string $status = null,
        public ?string $search = null,
        public int $perPage = 15,
    ) {}

    public static function fromRequest(Request $request): self
    {
        return new self(
            userId: $request->filled('user_id') ? $request->integer('user_id') : null,
            status: $request->filled('status') ? $request->string('status')->value() : null,
            search: $request->filled('search') ? $request->string('search')->value() : null,
            perPage: max(1, min(100, $request->integer('per_page', 15))),
        );
    }

    /**
     * @return array{user_id: int|null, status: string|null, search: string|null}
     */
    public function toFilterArray(): array
    {
        return [
            'user_id' => $this->userId,
            'status' => $this->status,
            'search' => $this->search,
        ];
    }
}
