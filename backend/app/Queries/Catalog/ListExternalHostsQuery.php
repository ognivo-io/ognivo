<?php

declare(strict_types=1);

namespace App\Queries\Catalog;

use App\Models\Host;
use Illuminate\Database\Eloquent\Collection;

/**
 * Read-only query returning public host summaries without TLS certificates or credentials.
 */
final readonly class ListExternalHostsQuery
{
    /**
     * @return Collection<int, Host>
     */
    public function handle(): Collection
    {
        return Host::query()
            ->select(['id', 'name', 'region', 'status', 'is_active'])
            ->orderBy('id')
            ->get();
    }
}
