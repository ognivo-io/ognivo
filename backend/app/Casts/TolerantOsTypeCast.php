<?php

declare(strict_types=1);

namespace App\Casts;

use App\Enums\Image\OsType;
use App\Support\Cast;
use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;
use Override;

/**
 * Tolerant cast for Image::os_type: reads unknown DB values as OsType::Other while preserving raw string writes.
 *
 * @implements CastsAttributes<OsType, OsType|string>
 */
final class TolerantOsTypeCast implements CastsAttributes
{
    /**
     * @param  array<string, mixed>  $attributes
     */
    #[Override]
    public function get(Model $model, string $key, mixed $value, array $attributes): OsType
    {
        return OsType::fromTolerant(is_string($value) ? $value : null);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    #[Override]
    public function set(Model $model, string $key, mixed $value, array $attributes): string
    {
        if ($value instanceof OsType) {
            return $value->value;
        }

        return is_string($value) ? $value : Cast::string($value);
    }
}
