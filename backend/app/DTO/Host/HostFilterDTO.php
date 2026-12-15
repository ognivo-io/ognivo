<?php

declare(strict_types=1);

namespace App\DTO\Host;

use Illuminate\Http\Request;

/**
 * Immutable filter DTO for listing and paginating admin host nodes.
 */
final readonly class HostFilterDTO
{
    public function __construct(
        public ?string $search = null,
        public ?string $status = null,
        public ?bool $isActive = null,
        public ?string $driver = null,
        public int $perPage = 10,
    ) {}

    public static function fromRequest(Request $request): self
    {
        return new self(
            search: $request->filled('search') ? $request->string('search')->trim()->value() : null,
            status: $request->filled('status') ? $request->string('status')->trim()->value() : null,
            isActive: $request->filled('is_active')
                ? filter_var($request->input('is_active'), FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE)
                : null,
            driver: $request->filled('driver') ? $request->string('driver')->trim()->value() : null,
            perPage: max(1, min(100, $request->integer('per_page', 10))),
        );
    }

    /**
     * @return array{search: string|null, status: string|null, is_active: bool|null, driver: string|null}
     */
    public function toFilterArray(): array
    {
        return [
            'search' => $this->search,
            'status' => $this->status,
            'is_active' => $this->isActive,
            'driver' => $this->driver,
        ];
    }
}
