<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Admin;

use App\DTO\Storage\StorageVolumeFilterDTO;
use App\Http\Controllers\Controller;
use App\Http\Resources\AdminStorageVolumeResource;
use App\Queries\Storage\PaginateStorageVolumesQuery;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Spatie\RouteAttributes\Attributes\Get;
use Spatie\RouteAttributes\Attributes\Middleware;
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
        $dto = StorageVolumeFilterDTO::fromArray($params);

        return AdminStorageVolumeResource::collection($query->handle($dto));
    }
}
