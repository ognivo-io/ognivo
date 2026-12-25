<?php

declare(strict_types=1);

namespace App\Events;

use App\Models\StorageVolume;
use Illuminate\Broadcasting\Channel;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;
use Override;

/**
 * Real-time WebSocket event broadcast when a custom storage volume changes status.
 */
final class StorageVolumeStatusUpdated implements ShouldBroadcast
{
    use Dispatchable;
    use InteractsWithSockets;
    use SerializesModels;

    /**
     * @var array<string, mixed>
     */
    public array $volume;

    public int $userId;

    public function __construct(StorageVolume $volume, bool $deleted = false)
    {
        $volume->loadMissing(['attachment.virtualMachine']);
        $this->userId = $volume->user_id;

        $attachment = $volume->attachment;
        $this->volume = [
            'id' => $volume->id,
            'user_id' => $volume->user_id,
            'host_id' => $volume->host_id,
            'label' => $volume->label,
            'content_type' => $volume->content_type->value,
            'size_gb' => $volume->size_gb,
            'status' => $deleted ? 'deleted' : (string) $volume->status,
            'resources_held' => $deleted ? false : (bool) $volume->resources_held,
            'error' => $deleted ? null : $volume->error,
            'deleted' => $deleted,
            'attachment' => $attachment !== null ? [
                'virtual_machine_id' => $attachment->virtual_machine_id,
                'virtual_machine_name' => $attachment->virtualMachine->name,
                'device_name' => $attachment->device_name,
                'mount_path' => $attachment->mount_path,
                'readonly' => $attachment->readonly,
                'status' => $attachment->status->value,
            ] : null,
            'updated_at' => $volume->updated_at?->toISOString() ?? now()->toISOString(),
        ];
    }

    /**
     * @return list<Channel>
     */
    #[Override]
    public function broadcastOn(): array
    {
        return [
            new PrivateChannel('users.'.$this->userId),
            new PrivateChannel('admin.workloads'),
        ];
    }

    public function broadcastAs(): string
    {
        return 'StorageVolumeStatusUpdated';
    }
}
