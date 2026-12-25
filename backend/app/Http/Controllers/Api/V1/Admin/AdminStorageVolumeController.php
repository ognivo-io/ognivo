<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Admin;

use App\Actions\Storage\ConfirmStorageVolumeDeletionAction;
use App\DTO\Storage\StorageVolumeFilterDTO;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\ConfirmVolumeDeletionRequest;
use App\Http\Resources\AdminStorageVolumeResource;
use App\Models\StorageVolume;
use App\Models\User;
use App\Queries\Storage\PaginateStorageVolumesQuery;
use App\Support\Cast;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Spatie\RouteAttributes\Attributes\Get;
use Spatie\RouteAttributes\Attributes\Middleware;
use Spatie\RouteAttributes\Attributes\Post;
use Spatie\RouteAttributes\Attributes\Prefix;

#[Prefix('admin/volumes')]
#[Middleware(['auth:sanctum', 'active', 'admin'])]
final class AdminStorageVolumeController extends Controller
{
    #[Get('', name: 'admin.volumes.index')]
    public function index(Request $request, PaginateStorageVolumesQuery $query): AnonymousResourceCollection
    {
        /** @var array<string, mixed> $params */
        $params = $request->query();
        $dto = StorageVolumeFilterDTO::fromArray($params, null, true);

        return AdminStorageVolumeResource::collection($query->handle($dto));
    }

    /**
     * Explicitly confirm that an unconfirmed/failed storage volume with held resources is absent
     * on the hypervisor, release its quota and pool capacity, and resolve matching open drifts.
     */
    #[Post('{volume}/confirm-deletion', name: 'admin.volumes.confirm-deletion', middleware: ['throttle:vm-actions'])]
    public function confirmDeletion(
        ConfirmVolumeDeletionRequest $request,
        StorageVolume $volume,
        ConfirmStorageVolumeDeletionAction $action,
    ): JsonResponse {
        /** @var User $admin */
        $admin = $request->user();
        $reason = $request->string('reason')->trim()->value();

        $action->handle($volume, $admin, $reason);

        return response()->json([
            'message' => Cast::string(__('messages.storage.volume_deletion_confirmed')),
        ]);
    }
}
