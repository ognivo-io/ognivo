<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\Storage\StorageVolumeAttachmentStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Override;

/**
 * Model representing the 1:1 attachment between a custom storage volume and an instance.
 *
 * @property int $id
 * @property int $storage_volume_id
 * @property int $virtual_machine_id
 * @property string $device_name
 * @property string|null $mount_path
 * @property bool $readonly
 * @property StorageVolumeAttachmentStatus $status
 * @property string|null $error
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read StorageVolume $volume
 * @property-read VirtualMachine $virtualMachine
 */
final class StorageVolumeAttachment extends Model
{
    /**
     * Default attribute values.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'readonly' => false,
        'status' => 'attaching',
    ];

    /**
     * Mass assignable attributes.
     *
     * @var list<string>
     */
    protected $fillable = [
        'storage_volume_id',
        'virtual_machine_id',
        'device_name',
        'mount_path',
        'readonly',
        'status',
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
            'storage_volume_id' => 'integer',
            'virtual_machine_id' => 'integer',
            'readonly' => 'boolean',
            'status' => StorageVolumeAttachmentStatus::class,
        ];
    }

    /**
     * Custom storage volume being attached.
     *
     * @return BelongsTo<StorageVolume, $this>
     */
    public function volume(): BelongsTo
    {
        return $this->belongsTo(StorageVolume::class, 'storage_volume_id');
    }

    /**
     * Target instance to which the volume is attached.
     *
     * @return BelongsTo<VirtualMachine, $this>
     */
    public function virtualMachine(): BelongsTo
    {
        return $this->belongsTo(VirtualMachine::class, 'virtual_machine_id');
    }

    /**
     * Build the Incus disk device name (<= 14 chars so QEMU serial is not hashed).
     */
    public static function deviceNameForVolumeId(int $volumeId): string
    {
        return 'vol-'.$volumeId;
    }
}
