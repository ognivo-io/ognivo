<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Actions\Ipam\EmergencyReleaseAction;
use App\DTO\Network\IpPoolFilterDTO;
use App\DTO\Network\ListIpAllocationsFilterDTO;
use App\Http\Controllers\Controller;
use App\Http\Requests\Ip\ListIpAllocationsRequest;
use App\Http\Resources\IpAllocationResource;
use App\Http\Resources\IpPoolResource;
use App\Http\Resources\TenantIpPoolResource;
use App\Models\IpAllocation;
use App\Models\User;
use App\Queries\Ipam\ListUserAllocationsQuery;
use App\Queries\Ipam\PaginatePoolsWithStatsQuery;
use App\Support\Cast;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Spatie\RouteAttributes\Attributes\Delete;
use Spatie\RouteAttributes\Attributes\Get;

/**
 * Controller handling IP allocations and pool queries.
 * Note: Floating IP, PTR, and Reassign routes have been retired in v1.0.
 */
final class IpAllocationController extends Controller
{
    public function __construct(
        private readonly ListUserAllocationsQuery $listUserAllocations,
        private readonly EmergencyReleaseAction $emergencyReleaseAction,
        private readonly PaginatePoolsWithStatsQuery $paginatePoolsWithStats,
    ) {}

    /**
     * List IP allocations accessible by the user with optional filters.
     */
    #[Get('ips', name: 'ips.index', middleware: ['auth:sanctum', 'active'])]
    public function index(ListIpAllocationsRequest $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        /** @var array<string, mixed> $validated */
        $validated = $request->validated();

        $filter = ListIpAllocationsFilterDTO::fromArray($validated);
        $perPage = Cast::int($validated['per_page'] ?? null, 10);
        $paginator = $this->listUserAllocations->paginate($user, $filter, $perPage);

        return response()->json([
            'data' => IpAllocationResource::collection($paginator->items()),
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
     * Emergency admin release of an IP allocation.
     *
     * @throws \Throwable
     */
    #[Delete('admin/ips/{ipAllocation}/release', name: 'admin.ips.release', middleware: ['auth:sanctum', 'active', 'admin'])]
    public function emergencyRelease(Request $request, IpAllocation $ipAllocation): JsonResponse
    {
        $forceDelete = $request->boolean('force_delete');
        $this->emergencyReleaseAction->handle($ipAllocation, $forceDelete);

        return response()->json([
            'message' => 'IP allocation released successfully.',
        ]);
    }

    /**
     * List all IP pools with capacity stats and optional node filtering.
     */
    #[Get('ip-pools', name: 'ip_pools.list', middleware: ['auth:sanctum', 'active'])]
    public function pools(Request $request): JsonResponse
    {
        /** @var User|null $user */
        $user = $request->user();
        $isAdmin = $user !== null && $user->hasRole('admin');

        $filter = new IpPoolFilterDTO(
            hostId: $request->filled('host_id') ? $request->integer('host_id') : null,
            perPage: max(1, min(100, $request->integer('per_page', 10))),
        );
        $paginator = $this->paginatePoolsWithStats->handle($filter);

        $resourceClass = $isAdmin ? IpPoolResource::class : TenantIpPoolResource::class;

        return response()->json([
            'data' => $resourceClass::collection($paginator->items()),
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
}
