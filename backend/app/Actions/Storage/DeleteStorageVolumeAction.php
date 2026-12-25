<?php

declare(strict_types=1);

namespace App\Actions\Storage;

use App\Events\StorageVolumeStatusUpdated;
use App\Jobs\Storage\DeleteStorageVolumeJob;
use App\Models\StorageVolume;
use App\States\StorageVolume\Available;
use App\States\StorageVolume\Deleting;
use App\States\StorageVolume\Failed;
use App\Support\Cast;
use Illuminate\Support\Facades\DB;

/**
 * Transitions a detached custom volume to deleting and dispatches the async deletion job.
 */
final class DeleteStorageVolumeAction
{
    public function handle(StorageVolume $volume): StorageVolume
    {
        /** @var StorageVolume $locked */
        $locked = DB::transaction(function () use ($volume): StorageVolume {
            $locked = StorageVolume::query()->where('id', $volume->id)->lockForUpdate()->firstOrFail();
            if ($locked->attachment()->exists()) {
                abort(409, Cast::string(__('messages.storage.volume_attached')));
            }

            if (! ($locked->status instanceof Available) && ! ($locked->status instanceof Failed)) {
                abort(409, Cast::string(__('messages.storage.volume_not_available')));
            }

            $locked->status->transitionTo(Deleting::class);
            $locked->error = null;
            $locked->save();

            return $locked;
        });

        StorageVolumeStatusUpdated::dispatch($locked);
        DeleteStorageVolumeJob::dispatch($locked->id)->afterCommit();

        return $locked;
    }
}
