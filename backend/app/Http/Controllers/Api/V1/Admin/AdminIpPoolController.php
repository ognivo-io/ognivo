<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Admin;

use App\Actions\Ipam\CreatePoolAction;
use App\Actions\Ipam\DeletePoolAction;
use App\Actions\Ipam\PreflightPoolAction;
use App\Actions\Ipam\UpdatePoolAction;
use App\DTO\Network\IpAllocationFilterDTO;
use App\DTO\Network\IpPoolFilterDTO;
use App\DTO\Network\UpdateIpPoolDTO;
use App\Exceptions\FreeListingNotSupportedForIpv6Exception;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\CreateIpPoolRequest;
use App\Http\Requests\Admin\UpdateIpPoolRequest;
use App\Http\Resources\IpPoolResource;
use App\Models\IpPool;
use App\Queries\Ipam\PaginatePoolAddressesQuery;
use App\Queries\Ipam\PaginatePoolsWithStatsQuery;
use Dedoc\Scramble\Attributes\QueryParameter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Spatie\RouteAttributes\Attributes\Delete;
use Spatie\RouteAttributes\Attributes\Get;
use Spatie\RouteAttributes\Attributes\Middleware;
use Spatie\RouteAttributes\Attributes\Post;
use Spatie\RouteAttributes\Attributes\Prefix;
use Spatie\RouteAttributes\Attributes\Put;

/**
 * Controller managing administrative operations on IP subnet pools.
 */
#[Prefix('admin/ip-pools')]
#[Middleware(['auth:sanctum', 'active', 'admin'])]
final class AdminIpPoolController extends Controller
{
    public function __construct(
        private readonly PaginatePoolsWithStatsQuery $paginatePoolsWithStats,
        private readonly CreatePoolAction $createPool,
        private readonly DeletePoolAction $deletePool,
        private readonly UpdatePoolAction $updatePool,
        private readonly PreflightPoolAction $preflightPool,
        private readonly PaginatePoolAddressesQuery $paginatePoolAddresses,
    ) {}

    /**
     * List IP pools with live utilization metrics and optional host filtering.
     */
    #[Get('', name: 'admin.ip_pools.index')]
    #[QueryParameter('per_page', type: 'int', default: 15)]
    public function index(Request $request): JsonResponse
    {
        $filter = IpPoolFilterDTO::fromRequest($request);
        $paginator = $this->paginatePoolsWithStats->handle($filter);

        return response()->json([
            'data' => IpPoolResource::collection($paginator->items()),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'from' => $paginator->firstItem(),
                'to' => $paginator->lastItem(),
            ],
        ]);
    }

    /**
     * Create a new routed IP subnet pool.
     *
     * @throws \Throwable
     */
    #[Post('', name: 'admin.ip_pools.store')]
    public function store(CreateIpPoolRequest $request): JsonResponse
    {
        $pool = $this->createPool->handle($request->toDTO());

        return response()->json([
            'message' => 'IP pool created successfully.',
            'pool' => new IpPoolResource($pool),
        ], 201);
    }

    /**
     * Delete an IP pool if it contains no active IP assignments.
     */
    #[Delete('{ipPool}', name: 'admin.ip_pools.destroy')]
    public function destroy(IpPool $ipPool): JsonResponse
    {
        $this->deletePool->handle($ipPool);

        return response()->json([
            'message' => __('messages.admin.pool_deleted'),
        ]);
    }

    /**
     * Update an IP pool configuration.
     */
    #[Put('{ipPool}', name: 'admin.ip_pools.update')]
    public function update(UpdateIpPoolRequest $request, IpPool $ipPool): JsonResponse
    {
        $updatedPool = $this->updatePool->handle($ipPool, UpdateIpPoolDTO::fromArray($request->validated()));

        return response()->json([
            'message' => 'IP pool updated successfully.',
            'pool' => new IpPoolResource($updatedPool),
        ]);
    }

    /**
     * Run preflight check on an IP pool.
     */
    #[Post('{ipPool}/preflight', name: 'admin.ip_pools.preflight')]
    public function preflight(IpPool $ipPool): JsonResponse
    {
        $result = $this->preflightPool->handle($ipPool)->toArray();

        return response()->json($result);
    }

    /**
     * Get pool details with paginated IP addresses and their states.
     *
     * @throws FreeListingNotSupportedForIpv6Exception
     */
    #[Get('{ipPool}/addresses', name: 'admin.ip-pools.addresses')]
    public function addresses(Request $request, IpPool $ipPool): JsonResponse
    {
        $request->validate([
            'state' => ['nullable', 'string', Rule::in(['all', 'free', 'allocated', 'cooling', 'excluded'])],
            'search' => ['nullable', 'string', 'max:45'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $filter = IpAllocationFilterDTO::fromRequest($request);

        $result = $this->paginatePoolAddresses->handle($ipPool, $filter);

        return response()->json([
            'pool' => new IpPoolResource($ipPool),
            'data' => $result['data'],
            'meta' => $result['meta'],
        ]);
    }
}
