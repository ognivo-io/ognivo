<?php

declare(strict_types=1);

namespace App\DTO\Image;

use App\Support\Cast;
use App\Support\Unchanged;

/**
 * Immutable partial-update DTO for approved images preserving omitted vs explicit-null semantics.
 */
final readonly class UpdateImageDTO
{
    /**
     * @param  list<int>|Unchanged  $hostIds
     */
    public function __construct(
        public string|Unchanged $name = Unchanged::Value,
        public string|Unchanged $alias = Unchanged::Value,
        public string|Unchanged $source = Unchanged::Value,
        public string|null|Unchanged $protocol = Unchanged::Value,
        public string|null|Unchanged $osType = Unchanged::Value,
        public bool|Unchanged $enabled = Unchanged::Value,
        public array|Unchanged $hostIds = Unchanged::Value,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        $hostIds = Unchanged::Value;
        if (array_key_exists('host_ids', $data) && is_array($data['host_ids'])) {
            $hostIds = array_values(array_map(
                static fn (mixed $id): int => Cast::int($id),
                $data['host_ids'],
            ));
        }

        return new self(
            name: array_key_exists('name', $data) ? Cast::string($data['name']) : Unchanged::Value,
            alias: array_key_exists('alias', $data) ? Cast::string($data['alias']) : Unchanged::Value,
            source: array_key_exists('source', $data) ? Cast::string($data['source']) : Unchanged::Value,
            protocol: array_key_exists('protocol', $data) ? Cast::stringOrNull($data['protocol']) : Unchanged::Value,
            osType: array_key_exists('os_type', $data) ? Cast::stringOrNull($data['os_type']) : Unchanged::Value,
            enabled: array_key_exists('enabled', $data) ? Cast::bool($data['enabled']) : Unchanged::Value,
            hostIds: $hostIds,
        );
    }

    /**
     * @return array{
     *     name?: string,
     *     alias?: string,
     *     source?: string,
     *     protocol?: string,
     *     os_type?: string,
     *     enabled?: bool,
     * }
     */
    public function toUpdateAttributes(): array
    {
        $attributes = [];

        if ($this->name !== Unchanged::Value) {
            $attributes['name'] = $this->name;
        }
        if ($this->alias !== Unchanged::Value) {
            $attributes['alias'] = $this->alias;
        }
        if ($this->source !== Unchanged::Value) {
            $attributes['source'] = $this->source;
        }
        if ($this->protocol !== Unchanged::Value) {
            $attributes['protocol'] = Cast::string($this->protocol);
        }
        if ($this->osType !== Unchanged::Value) {
            $attributes['os_type'] = Cast::string($this->osType);
        }
        if ($this->enabled !== Unchanged::Value) {
            $attributes['enabled'] = $this->enabled;
        }

        return $attributes;
    }

    public function hasRemoteFieldChange(): bool
    {
        return $this->name !== Unchanged::Value
            || $this->source !== Unchanged::Value
            || $this->protocol !== Unchanged::Value;
    }
}
