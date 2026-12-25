<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Actions\Storage\AttachStorageVolumeAction;
use App\Actions\Storage\CreateStorageVolumeAction;
use App\Actions\Storage\DeleteStorageVolumeAction;
use App\Actions\Storage\DetachStorageVolumeAction;
use App\Actions\Storage\ResizeStorageVolumeAction;
use App\DTO\Storage\StorageVolumeFilterDTO;
use App\Http\Controllers\Controller;
use App\Http\Requests\Storage\AttachStorageVolumeRequest;
use App\Http\Requests\Storage\CreateStorageVolumeRequest;
use App\Http\Requests\Storage\ResizeStorageVolumeRequest;
use App\Http\Resources\StorageVolumeResource;
use App\Models\StorageVolume;
use App\Models\User;
use App\Models\VirtualMachine;
use App\Queries\Storage\PaginateStorageVolumesQuery;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;
use Spatie\RouteAttributes\Attributes\Delete;
use Spatie\RouteAttributes\Attributes\Get;
use Spatie\RouteAttributes\Attributes\Middleware;
use Spatie\RouteAttributes\Attributes\Post;
use Spatie\RouteAttributes\Attributes\Prefix;

#[Prefix('volumes')]
#[Middleware(['auth:sanctum', 'active'])]
final class StorageVolumeController extends Controller
{
    #[Get('', name: 'volumes.index')]
    public function index(Request $request, PaginateStorageVolumesQuery $query): AnonymousResourceCollection
    {
        /** @var User $user */
        $user = $request->user();
        $forcedUserId = $user->hasRole('admin') ? null : $user->id;
        /** @var array<string, mixed> $params */
        $params = $request->query();
        $dto = StorageVolumeFilterDTO::fromArray($params, $forcedUserId);

        return StorageVolumeResource::collection($query->handle($dto));
    }

    #[Post('', name: 'volumes.store', middleware: ['throttle:vm-actions', 'idempotency'])]
    public function store(CreateStorageVolumeRequest $request, CreateStorageVolumeAction $action): JsonResponse
    {
        $volume = $action->handle($request->toDTO());
        $volume->loadMissing(['host', 'attachment.virtualMachine']);

        return (new StorageVolumeResource($volume))
            ->response()
            ->setStatusCode(202);
    }

    #[Get('{volume}', name: 'volumes.show')]
    public function show(StorageVolume $volume): StorageVolumeResource
    {
        Gate::authorize('view', $volume);
        $volume->loadMissing(['host', 'attachment.virtualMachine']);

        return new StorageVolumeResource($volume);
    }

    #[Post('{volume}/attach', name: 'volumes.attach', middleware: ['throttle:vm-actions', 'idempotency'])]
    public function attach(StorageVolume $volume, AttachStorageVolumeRequest $request, AttachStorageVolumeAction $action): StorageVolumeResource
    {
        $dto = $request->toDTO();
        $vm = VirtualMachine::query()->find($dto->virtualMachineId);
        if ($vm !== null) {
            Gate::authorize('attach', [$volume, $vm]);
        } else {
            Gate::authorize('view', $volume);
        }
        $action->handle($volume, $dto);
        $volume->refresh()->loadMissing(['host', 'attachment.virtualMachine']);

        return new StorageVolumeResource($volume);
    }

    #[Post('{volume}/detach', name: 'volumes.detach', middleware: ['throttle:vm-actions', 'idempotency'])]
    public function detach(StorageVolume $volume, DetachStorageVolumeAction $action): StorageVolumeResource
    {
        Gate::authorize('detach', $volume);
        $action->handle($volume);
        $volume->refresh()->loadMissing(['host', 'attachment.virtualMachine']);

        return new StorageVolumeResource($volume);
    }

    #[Post('{volume}/resize', name: 'volumes.resize', middleware: ['throttle:vm-actions', 'idempotency'])]
    public function resize(StorageVolume $volume, ResizeStorageVolumeRequest $request, ResizeStorageVolumeAction $action): StorageVolumeResource
    {
        Gate::authorize('resize', $volume);
        $updated = $action->handle($volume, $request->toDTO());
        $updated->loadMissing(['host', 'attachment.virtualMachine']);

        return new StorageVolumeResource($updated);
    }

    #[Delete('{volume}', name: 'volumes.destroy', middleware: ['throttle:vm-actions'])]
    public function destroy(StorageVolume $volume, DeleteStorageVolumeAction $action): JsonResponse
    {
        Gate::authorize('delete', $volume);
        $deleted = $action->handle($volume);
        $deleted->loadMissing(['host', 'attachment.virtualMachine']);

        return (new StorageVolumeResource($deleted))
            ->response()
            ->setStatusCode(202);
    }
}
