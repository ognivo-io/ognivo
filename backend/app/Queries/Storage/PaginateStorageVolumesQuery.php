<?php

declare(strict_types=1);

namespace App\Queries\Storage;

use App\DTO\Storage\StorageVolumeFilterDTO;
use App\Models\StorageVolume;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;

/**
 * Shared read-only query paginating custom storage volumes for tenant and admin views.
 */
final class PaginateStorageVolumesQuery
{
    /**
     * @return LengthAwarePaginator<int, StorageVolume>
     */
    public function handle(StorageVolumeFilterDTO $dto): LengthAwarePaginator
    {
        return StorageVolume::query()
            ->with(['host', 'storagePool', 'user', 'attachment.virtualMachine'])
            ->when($dto->userId !== null, fn (Builder $q): Builder => $q->where('user_id', $dto->userId))
            ->when($dto->hostId !== null, fn (Builder $q): Builder => $q->where('host_id', $dto->hostId))
            ->when($dto->virtualMachineId !== null, fn (Builder $q): Builder => $q->whereHas(
                'attachment',
                fn (Builder $aq): Builder => $aq->where('virtual_machine_id', $dto->virtualMachineId),
            ))
            ->when($dto->status !== null && $dto->status !== '', fn (Builder $q): Builder => $q->where('status', $dto->status))
            ->when($dto->contentType !== null && $dto->contentType !== '', fn (Builder $q): Builder => $q->where('content_type', $dto->contentType))
            ->when($dto->search !== null && trim($dto->search) !== '', function (Builder $q) use ($dto): Builder {
                $term = '%'.trim((string) $dto->search).'%';

                return $q->where(fn (Builder $inner): Builder => $inner
                    ->where('label', 'like', $term)
                    ->orWhere('incus_name', 'like', $term));
            })
            ->orderByDesc('id')
            ->paginate($dto->perPage);
    }
}
