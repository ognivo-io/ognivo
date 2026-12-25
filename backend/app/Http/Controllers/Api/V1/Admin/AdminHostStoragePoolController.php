<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Admin;

use App\Actions\Storage\SetDefaultStoragePoolAction;
use App\Actions\Storage\UpdateStoragePoolPolicyAction;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\UpdateStoragePoolPolicyRequest;
use App\Http\Resources\HostStoragePoolResource;
use App\Models\Host;
use App\Models\HostStoragePool;
use App\Queries\Storage\ListHostStoragePoolsQuery;
use App\Support\Cast;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Spatie\RouteAttributes\Attributes\Get;
use Spatie\RouteAttributes\Attributes\Middleware;
use Spatie\RouteAttributes\Attributes\Patch;
use Spatie\RouteAttributes\Attributes\Post;
use Spatie\RouteAttributes\Attributes\Prefix;

/**
 * Admin controller managing discovered host storage pool policies (edit-only; no manual create).
 */
#[Prefix('admin/hosts/{host}/storage-pools')]
#[Middleware(['auth:sanctum', 'active', 'admin'])]
final class AdminHostStoragePoolController extends Controller
{
    #[Get('/', name: 'admin.hosts.storage_pools.index')]
    public function index(Host $host, ListHostStoragePoolsQuery $query): AnonymousResourceCollection
    {
        $pools = $query->handle($host);

        return HostStoragePoolResource::collection($pools);
    }

    #[Patch('{pool}', name: 'admin.hosts.storage_pools.update')]
    public function update(
        Host $host,
        HostStoragePool $pool,
        UpdateStoragePoolPolicyRequest $request,
        UpdateStoragePoolPolicyAction $action,
    ): JsonResponse {
        abort_unless($pool->host_id === $host->id, 404);

        $updated = $action->handle($host, $pool, $request->toDTO());

        return response()->json([
            'message' => Cast::string(__('messages.storage.pool_updated')),
            'storage_pool' => new HostStoragePoolResource($updated),
        ]);
    }

    #[Post('{pool}/set-default', name: 'admin.hosts.storage_pools.set_default')]
    public function setDefault(
        Host $host,
        HostStoragePool $pool,
        SetDefaultStoragePoolAction $action,
    ): JsonResponse {
        abort_unless($pool->host_id === $host->id, 404);

        $updated = $action->handle($host, $pool);

        return response()->json([
            'message' => Cast::string(__('messages.storage.pool_default_updated')),
            'storage_pool' => new HostStoragePoolResource($updated),
        ]);
    }
}
