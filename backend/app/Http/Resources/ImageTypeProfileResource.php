<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\ImageTypeProfile;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Override;

/**
 * API Resource transforming an ImageTypeProfile capability entity.
 *
 * @property-read ImageTypeProfile $resource
 *
 * @mixin ImageTypeProfile
 */
final class ImageTypeProfileResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    #[Override]
    public function toArray(Request $request): array
    {
        $profile = $this->resource;

        return [
            'id' => $profile->id,
            'image_id' => $profile->image_id,
            'instance_type' => $profile->instance_type->value,
            'has_cloud_init' => (bool) $profile->has_cloud_init,
            'cloud_init_alias_override' => $profile->cloud_init_alias_override,
            'has_agent' => (bool) $profile->has_agent,
            'agent_requires_cdrom' => (bool) $profile->agent_requires_cdrom,
            'ssh_server' => $profile->ssh_server->value,
            'default_user' => $profile->default_user,
            'capabilities_source' => $profile->capabilities_source->value,
            'is_usable' => $profile->isUsable(),
            'can_exec' => $profile->canExec(),
            'initial_access_method' => $profile->initialAccessMethod(),
            'supports_post_create_access' => $profile->supportsPostCreateAccess(),
            'created_at' => $profile->created_at?->toISOString(),
            'updated_at' => $profile->updated_at?->toISOString(),
        ];
    }
}
