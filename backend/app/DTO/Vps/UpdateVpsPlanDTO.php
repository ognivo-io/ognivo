<?php

declare(strict_types=1);

namespace App\DTO\Vps;

use App\Support\Cast;
use App\Support\Unchanged;

/**
 * Immutable partial-update DTO for VPS plan metadata preserving omitted vs explicit-null semantics.
 */
final readonly class UpdateVpsPlanDTO
{
    public function __construct(
        public string|null|Unchanged $name = Unchanged::Value,
        public string|null|Unchanged $slug = Unchanged::Value,
        public string|null|Unchanged $description = Unchanged::Value,
        public int|string|null|Unchanged $sortOrder = Unchanged::Value,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        $name = array_key_exists('name', $data) ? Cast::stringOrNull($data['name']) : Unchanged::Value;
        $slug = array_key_exists('slug', $data) ? Cast::stringOrNull($data['slug']) : Unchanged::Value;
        $description = array_key_exists('description', $data) ? Cast::stringOrNull($data['description']) : Unchanged::Value;

        $sortOrder = Unchanged::Value;
        if (array_key_exists('sort_order', $data)) {
            $rawSortOrder = $data['sort_order'];
            $sortOrder = is_int($rawSortOrder) || is_string($rawSortOrder) ? $rawSortOrder : null;
        }

        return new self(
            name: $name,
            slug: $slug,
            description: $description,
            sortOrder: $sortOrder,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toPatchArray(): array
    {
        $patch = [];

        if ($this->name !== Unchanged::Value) {
            $patch['name'] = $this->name;
        }
        if ($this->slug !== Unchanged::Value) {
            $patch['slug'] = $this->slug;
        }
        if ($this->description !== Unchanged::Value) {
            $patch['description'] = $this->description;
        }
        if ($this->sortOrder !== Unchanged::Value) {
            $patch['sort_order'] = $this->sortOrder;
        }

        return $patch;
    }
}
