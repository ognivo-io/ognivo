<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\Storage\VolumeContentType;
use App\States\StorageVolume\Failed;
use App\States\StorageVolume\StorageVolumeState;
use Database\Factories\StorageVolumeFactory;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Override;
use Spatie\ModelStates\HasStates;

/**
 * Model representing a tenant-owned persistent custom storage volume.
 *
 * @property int $id
 * @property int $user_id
 * @property int $host_id
 * @property int $host_storage_pool_id
 * @property string $label
 * @property string $incus_name
 * @property string $incus_project
 * @property VolumeContentType $content_type
 * @property int $size_gb
 * @property StorageVolumeState $status
 * @property bool $resources_held
 * @property string|null $error
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read User $user
 * @property-read Host $host
 * @property-read HostStoragePool $storagePool
 * @property-read StorageVolumeAttachment|null $attachment
 */
final class StorageVolume extends Model
{
    /** @use HasFactory<StorageVolumeFactory> */
    use HasFactory;

    use HasStates;

    /**
     * Default attribute values.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'resources_held' => true,
    ];

    /**
     * Mass assignable attributes.
     *
     * @var list<string>
     */
    protected $fillable = [
        'user_id',
        'host_id',
        'host_storage_pool_id',
        'label',
        'incus_name',
        'incus_project',
        'content_type',
        'size_gb',
        'status',
        'resources_held',
        'error',
    ];

    /**
     * Attribute casts.
     *
     * @return array<string, string>
     */
    #[Override]
    protected function casts(): array
    {
        return [
            'user_id' => 'integer',
            'host_id' => 'integer',
            'host_storage_pool_id' => 'integer',
            'content_type' => VolumeContentType::class,
            'size_gb' => 'integer',
            'status' => StorageVolumeState::class,
            'resources_held' => 'boolean',
        ];
    }

    /**
     * Owner of this storage volume.
     *
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Compute node hosting this storage volume.
     *
     * @return BelongsTo<Host, $this>
     */
    public function host(): BelongsTo
    {
        return $this->belongsTo(Host::class);
    }

    /**
     * Immutable backing storage pool on the host.
     *
     * @return BelongsTo<HostStoragePool, $this>
     */
    public function storagePool(): BelongsTo
    {
        return $this->belongsTo(HostStoragePool::class, 'host_storage_pool_id');
    }

    /**
     * Active or pending attachment for this volume (1:1).
     *
     * @return HasOne<StorageVolumeAttachment, $this>
     */
    public function attachment(): HasOne
    {
        return $this->hasOne(StorageVolumeAttachment::class, 'storage_volume_id');
    }

    /**
     * Whether this volume currently consumes user quota and pool capacity.
     */
    public function consumesResources(): bool
    {
        if ($this->status instanceof Failed && ! $this->resources_held) {
            return false;
        }

        return true;
    }

    /**
     * Scope volumes that currently consume user quota and pool capacity.
     *
     * @param  EloquentBuilder<self>  $query
     * @return EloquentBuilder<self>
     */
    public function scopeConsumingResources(EloquentBuilder $query): EloquentBuilder
    {
        return $query->where(function (EloquentBuilder $inner): void {
            $inner->where('status', '!=', Failed::$name)
                ->orWhere('resources_held', true);
        });
    }

    /**
     * Generate a deterministic-format immutable Incus custom volume name.
     */
    public static function generateIncusName(): string
    {
        return 'vol-'.strtolower(Str::ulid()->toBase32());
    }
}
