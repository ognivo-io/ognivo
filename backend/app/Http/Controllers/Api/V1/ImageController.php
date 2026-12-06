<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\DTO\Image\ImageFilterDTO;
use App\Enums\Image\CapabilitiesSource;
use App\Enums\Image\OsType;
use App\Http\Controllers\Controller;
use App\Http\Resources\ImageResource;
use App\Models\Image;
use Dedoc\Scramble\Attributes\QueryParameter;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Spatie\RouteAttributes\Attributes\Get;

/**
 * Controller providing active OS images available to tenant users for workload provisioning.
 */
final class ImageController extends Controller
{
    /**
     * List active and compatible images for user provisioning.
     */
    #[Get('images', name: 'images.index', middleware: ['auth:sanctum', 'active'])]
    #[QueryParameter('host_id', type: 'int')]
    public function index(Request $request): AnonymousResourceCollection
    {
        $filter = ImageFilterDTO::fromTenantRequest($request);
        $query = Image::with(['hosts', 'profiles'])->where('enabled', true);

        // Filter by compute node if specified
        if ($filter->hostId !== null) {
            $hostId = $filter->hostId;
            $query->whereHas('hosts', static fn (Builder $q): Builder => $q->where('hosts.id', $hostId));
        }

        if ($filter->instanceType !== null) {
            $normalizedType = $filter->instanceType;

            // If user wants a container, only Linux images are compatible
            if ($normalizedType === 'container') {
                $query->where('os_type', OsType::Linux->value);
            }

            $query->whereHas('profiles', static function (Builder $profileQuery) use ($normalizedType): void {
                $profileQuery->where('instance_type', $normalizedType)
                    ->where('capabilities_source', '!=', CapabilitiesSource::Unknown->value);

                if ($normalizedType === 'virtual-machine') {
                    $profileQuery->where(static function (Builder $vmQuery): void {
                        $vmQuery->where('has_cloud_init', true)
                            ->orWhere('has_agent', true);
                    });
                }
            });
        }

        $images = $query->orderBy('name')->get();

        return ImageResource::collection($images);
    }
}
