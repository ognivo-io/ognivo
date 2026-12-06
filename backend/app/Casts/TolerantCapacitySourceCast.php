<?php

declare(strict_types=1);

namespace App\Casts;

use App\Enums\Hypervisor\CapacitySource;
use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;
use Override;

/**
 * Tolerant cast for Host::capacity_source: maps null/empty/unknown DB values to CapacitySource::Unknown.
 *
 * @implements CastsAttributes<CapacitySource, CapacitySource|string|null>
 */
final class TolerantCapacitySourceCast implements CastsAttributes
{
    /**
     * @param  array<string, mixed>  $attributes
     */
    #[Override]
    public function get(Model $model, string $key, mixed $value, array $attributes): CapacitySource
    {
        return CapacitySource::fromTolerant(is_string($value) ? $value : null);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    #[Override]
    public function set(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        if ($value instanceof CapacitySource) {
            return $value->value;
        }

        if ($value === null) {
            return null;
        }

        return $value;
    }
}
