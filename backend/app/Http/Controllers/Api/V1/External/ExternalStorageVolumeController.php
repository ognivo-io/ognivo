<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\External;

use App\Actions\Storage\AttachStorageVolumeAction;
use App\Actions\Storage\CreateStorageVolumeAction;
use App\Actions\Storage\DeleteStorageVolumeAction;
use App\Actions\Storage\DetachStorageVolumeAction;
use App\Actions\Storage\ResizeStorageVolumeAction;
use App\DTO\Storage\StorageVolumeFilterDTO;
use App\Http\Controllers\Controller;
use App\Http\Requests\External\ExternalAttachVolumeRequest;
use App\Http\Requests\External\ExternalCreateVolumeRequest;
use App\Http\Requests\External\ExternalResizeVolumeRequest;
use App\Http\Resources\StorageVolumeResource;
use App\Models\StorageVolume;
use App\Queries\Storage\PaginateStorageVolumesQuery;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Spatie\RouteAttributes\Attributes\Delete;
use Spatie\RouteAttributes\Attributes\Get;
use Spatie\RouteAttributes\Attributes\Middleware;
use Spatie\RouteAttributes\Attributes\Post;
use Spatie\RouteAttributes\Attributes\Prefix;

/**
 * Custom storage volume management endpoints for external integrations (zero pool internals exposed).
 */
#[Prefix('external/volumes')]
#[Middleware(['service_token:required', 'throttle:service-token-api'])]
final class ExternalStorageVolumeController extends Controller
{
    /**
     * List custom storage volumes across tenants or filtered by user_id, host_id, status, or content_type.
     */
    #[Get('', name: 'external.volumes.index', middleware: ['token.ability:volumes:read'])]
    public function index(Request $request, PaginateStorageVolumesQuery $query): AnonymousResourceCollection
    {
        /** @var array<string, mixed> $params */
        $params = $request->query();
        $dto = StorageVolumeFilterDTO::fromArray($params);

        return StorageVolumeResource::collection($query->handle($dto));
    }

    /**
     * Create a new custom storage volume for a specified tenant user.
     */
    #[Post('', name: 'external.volumes.store', middleware: ['token.ability:volumes:write', 'throttle:vm-actions', 'idempotency'])]
    public function store(ExternalCreateVolumeRequest $request, CreateStorageVolumeAction $action): JsonResponse
    {
        $volume = $action->handle($request->toDTO());
        $volume->loadMissing(['host', 'attachment.virtualMachine']);

        return (new StorageVolumeResource($volume))
            ->response()
            ->setStatusCode(202);
    }

    /**
     * Retrieve details for a single custom storage volume.
     */
    #[Get('{volume}', name: 'external.volumes.show', middleware: ['token.ability:volumes:read'])]
    public function show(StorageVolume $volume): StorageVolumeResource
    {
        $volume->loadMissing(['host', 'attachment.virtualMachine']);

        return new StorageVolumeResource($volume);
    }

    /**
     * Attach a custom storage volume to an instance owned by the same tenant on the same host.
     */
    #[Post('{volume}/attach', name: 'external.volumes.attach', middleware: ['token.ability:volumes:write', 'throttle:vm-actions', 'idempotency'])]
    public function attach(StorageVolume $volume, ExternalAttachVolumeRequest $request, AttachStorageVolumeAction $action): StorageVolumeResource
    {
        $action->handle($volume, $request->toDTO());
        $volume->refresh()->loadMissing(['host', 'attachment.virtualMachine']);

        return new StorageVolumeResource($volume);
    }

    /**
     * Detach a custom storage volume from its currently attached instance.
     */
    #[Post('{volume}/detach', name: 'external.volumes.detach', middleware: ['token.ability:volumes:write', 'throttle:vm-actions', 'idempotency'])]
    public function detach(StorageVolume $volume, DetachStorageVolumeAction $action): StorageVolumeResource
    {
        $action->handle($volume);
        $volume->refresh()->loadMissing(['host', 'attachment.virtualMachine']);

        return new StorageVolumeResource($volume);
    }

    /**
     * Scale up a custom storage volume to a strictly larger size in GiB.
     */
    #[Post('{volume}/resize', name: 'external.volumes.resize', middleware: ['token.ability:volumes:write', 'throttle:vm-actions', 'idempotency'])]
    public function resize(StorageVolume $volume, ExternalResizeVolumeRequest $request, ResizeStorageVolumeAction $action): StorageVolumeResource
    {
        $updated = $action->handle($volume, $request->toDTO());
        $updated->loadMissing(['host', 'attachment.virtualMachine']);

        return new StorageVolumeResource($updated);
    }

    /**
     * Schedule asynchronous deletion for a detached custom storage volume.
     */
    #[Delete('{volume}', name: 'external.volumes.destroy', middleware: ['token.ability:volumes:write', 'throttle:vm-actions'])]
    public function destroy(StorageVolume $volume, DeleteStorageVolumeAction $action): JsonResponse
    {
        $deleted = $action->handle($volume);
        $deleted->loadMissing(['host', 'attachment.virtualMachine']);

        return (new StorageVolumeResource($deleted))
            ->response()
            ->setStatusCode(202);
    }
}
