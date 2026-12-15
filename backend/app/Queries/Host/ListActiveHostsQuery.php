<?php

declare(strict_types=1);

namespace App\Queries\Host;

use App\Models\Host;
use App\Services\HostNodeService;
use Illuminate\Database\Eloquent\Collection;

/**
 * Read-only query returning active host nodes enriched with committed usage and IP family availability.
 */
final readonly class ListActiveHostsQuery
{
    public function __construct(
        private HostNodeService $hostNodeService,
        private EnrichHostsForResourceQuery $enricher,
    ) {}

    /**
     * @return Collection<int, Host>
     */
    public function handle(): Collection
    {
        $hosts = $this->hostNodeService->listActive();
        $this->enricher->handle($hosts);

        return $hosts;
    }
}
