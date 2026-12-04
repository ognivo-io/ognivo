<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Enums\Image\CapabilitiesSource;
use App\Http\Controllers\Controller;
use App\Http\Resources\ImageResource;
use App\Models\Image;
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
    public function index(Request $request): AnonymousResourceCollection
    {
        $query = Image::with(['hosts', 'profiles'])->where('enabled', true);

        // Filter by compute node if specified
        if ($request->filled('host_id')) {
            $hostId = $request->integer('host_id');
            $query->whereHas('hosts', static fn (Builder $q): Builder => $q->where('hosts.id', $hostId));
        }

        if ($request->filled('instance_type')) {
            $rawType = $request->string('instance_type')->value();
            $normalizedType = $rawType === 'vm' ? 'virtual-machine' : $rawType;

            // If user wants a container, only Linux images are compatible
            if ($normalizedType === 'container') {
                $query->where('os_type', 'linux');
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
