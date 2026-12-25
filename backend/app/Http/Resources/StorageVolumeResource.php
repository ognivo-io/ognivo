<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\StorageVolume;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Override;

/**
 * Tenant-facing storage volume resource. Never leaks pool names, drivers, or internal incus_name.
 *
 * @property-read StorageVolume $resource
 *
 * @mixin StorageVolume
 */
final class StorageVolumeResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    #[Override]
    public function toArray(Request $request): array
    {
        $volume = $this->resource;
        $attachment = $volume->relationLoaded('attachment') ? $volume->attachment : $volume->attachment()->with('virtualMachine')->first();

        return [
            'id' => $volume->id,
            'user_id' => $volume->user_id,
            'host_id' => $volume->host_id,
            'host_name' => $this->whenLoaded('host', fn (): string => $volume->host->name),
            'host_driver' => $this->whenLoaded('host', fn (): string => $volume->host->driver),
            'label' => $volume->label,
            'content_type' => $volume->content_type->value,
            'size_gb' => $volume->size_gb,
            'status' => (string) $volume->status,
            'error' => $volume->error,
            'attachment' => $attachment !== null ? [
                'virtual_machine_id' => $attachment->virtual_machine_id,
                'virtual_machine_name' => $attachment->relationLoaded('virtualMachine')
                    ? $attachment->virtualMachine->name
                    : $attachment->virtualMachine()->value('name'),
                'device_name' => $attachment->device_name,
                'mount_path' => $attachment->mount_path,
                'readonly' => $attachment->readonly,
                'status' => $attachment->status->value,
                'error' => $attachment->error,
            ] : null,
            'created_at' => $volume->created_at?->toISOString(),
            'updated_at' => $volume->updated_at?->toISOString(),
        ];
    }
}
