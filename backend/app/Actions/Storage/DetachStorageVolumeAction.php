<?php

declare(strict_types=1);

namespace App\Actions\Storage;

use App\Enums\Storage\StorageVolumeAttachmentStatus;
use App\Events\StorageVolumeStatusUpdated;
use App\Jobs\Storage\DetachStorageVolumeJob;
use App\Models\StorageVolume;
use App\Models\StorageVolumeAttachment;
use App\Support\Cast;
use Illuminate\Support\Facades\DB;

/**
 * Marks a custom volume attachment as detaching and dispatches the async detach job.
 */
final class DetachStorageVolumeAction
{
    public function handle(StorageVolume $volume): StorageVolumeAttachment
    {
        /** @var StorageVolumeAttachment $attachment */
        $attachment = DB::transaction(function () use ($volume): StorageVolumeAttachment {
            $attachment = StorageVolumeAttachment::query()
                ->where('storage_volume_id', $volume->id)
                ->lockForUpdate()
                ->first();

            if (! $attachment instanceof StorageVolumeAttachment) {
                abort(409, Cast::string(__('messages.storage.volume_not_attached')));
            }

            if ($attachment->status === StorageVolumeAttachmentStatus::Detaching) {
                abort(409, Cast::string(__('messages.storage.volume_detach_in_progress')));
            }

            $attachment->status = StorageVolumeAttachmentStatus::Detaching;
            $attachment->error = null;
            $attachment->save();

            return $attachment;
        });

        $volume->refresh()->loadMissing('attachment.virtualMachine');
        StorageVolumeStatusUpdated::dispatch($volume);
        DetachStorageVolumeJob::dispatch($attachment->id)->afterCommit();

        return $attachment;
    }
}
