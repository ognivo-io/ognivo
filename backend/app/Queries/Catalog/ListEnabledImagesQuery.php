<?php

declare(strict_types=1);

namespace App\Queries\Catalog;

use App\Models\Image;
use Illuminate\Database\Eloquent\Collection;

/**
 * Read-only query returning enabled OS images ordered by ID for external catalog consumers.
 */
final readonly class ListEnabledImagesQuery
{
    /**
     * @return Collection<int, Image>
     */
    public function handle(): Collection
    {
        return Image::query()
            ->where('enabled', true)
            ->orderBy('id')
            ->get();
    }
}
