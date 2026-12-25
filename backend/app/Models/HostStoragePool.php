<?php

declare(strict_types=1);

namespace App\Models;

use App\Audit\Auditable;
use App\Enums\Storage\InstanceTypeScope;
use App\Enums\Storage\StorageDriver;
use App\Enums\Storage\StoragePoolStatus;
use App\Enums\Storage\StoragePoolUsage;
use Database\Factories\HostStoragePoolFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Override;

/**
 * Model representing an auto-discovered storage pool belonging to a single compute node.
 *
 * @property int $id
 * @property int $host_id
 * @property string $name
 * @property StorageDriver $driver
 * @property StoragePoolStatus $status
 * @property StoragePoolUsage $usage
 * @property InstanceTypeScope $allowed_instance_types
 * @property bool $is_default
 * @property int|null $default_marker
 * @property bool $is_active
 * @property bool $needs_review
 * @property bool $allow_snapshots
 * @property array<string, string>|null $driver_config
 * @property int $total_gb
 * @property int $used_gb
 * @property int|null $manual_total_gb
 * @property int|null $disk_reserve_gb
 * @property float $disk_overcommit
 * @property int $max_physical_usage_percent
 * @property int|null $max_volume_size_gb
 * @property Carbon|null $synced_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Host $host
 */
final class HostStoragePool extends Model
{
    use Auditable;

    /** @use HasFactory<HostStoragePoolFactory> */
    use HasFactory;

    /**
     * Whitelist of attributes tracked for audit logging (non-secret policy and metadata only).
     *
     * @var list<string>
     */
    protected array $auditable = [
        'host_id',
        'name',
        'driver',
        'status',
        'usage',
        'allowed_instance_types',
        'is_default',
        'is_active',
        'needs_review',
        'allow_snapshots',
        'total_gb',
        'used_gb',
        'manual_total_gb',
        'disk_reserve_gb',
        'disk_overcommit',
        'max_physical_usage_percent',
        'max_volume_size_gb',
        'synced_at',
    ];

    /**
     * Default attribute values.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'driver' => 'unknown',
        'status' => 'created',
        'usage' => 'instances_and_volumes',
        'allowed_instance_types' => 'both',
        'is_default' => false,
        'default_marker' => null,
        'is_active' => false,
        'needs_review' => false,
        'allow_snapshots' => true,
        'total_gb' => 0,
        'used_gb' => 0,
        'disk_overcommit' => 1.00,
        'max_physical_usage_percent' => 85,
    ];

    /**
     * Mass assignable attributes.
     *
     * @var list<string>
     */
    protected $fillable = [
        'host_id',
        'name',
        'driver',
        'status',
        'usage',
        'allowed_instance_types',
        'is_default',
        'default_marker',
        'is_active',
        'needs_review',
        'allow_snapshots',
        'driver_config',
        'total_gb',
        'used_gb',
        'manual_total_gb',
        'disk_reserve_gb',
        'disk_overcommit',
        'max_physical_usage_percent',
        'max_volume_size_gb',
        'synced_at',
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
            'host_id' => 'integer',
            'driver' => StorageDriver::class,
            'status' => StoragePoolStatus::class,
            'usage' => StoragePoolUsage::class,
            'allowed_instance_types' => InstanceTypeScope::class,
            'is_default' => 'boolean',
            'default_marker' => 'integer',
            'is_active' => 'boolean',
            'needs_review' => 'boolean',
            'allow_snapshots' => 'boolean',
            'driver_config' => 'array',
            'total_gb' => 'integer',
            'used_gb' => 'integer',
            'manual_total_gb' => 'integer',
            'disk_reserve_gb' => 'integer',
            'disk_overcommit' => 'float',
            'max_physical_usage_percent' => 'integer',
            'max_volume_size_gb' => 'integer',
            'synced_at' => 'datetime',
        ];
    }

    /**
     * Compute node owning this storage pool.
     *
     * @return BelongsTo<Host, $this>
     */
    public function host(): BelongsTo
    {
        return $this->belongsTo(Host::class);
    }

    /**
     * Virtual machines whose root disk resides on this pool.
     *
     * @return HasMany<VirtualMachine, $this>
     */
    public function virtualMachines(): HasMany
    {
        return $this->hasMany(VirtualMachine::class, 'host_storage_pool_id');
    }

    /**
     * Derived capability: whether the backing driver supports instance root disks.
     */
    public function supportsRoot(): bool
    {
        return $this->driver->supportsRoot();
    }

    /**
     * Derived capability: whether new instance root disks are permitted by role and driver.
     */
    public function allowsInstances(): bool
    {
        return $this->driver->supportsRoot() && $this->usage->allowsInstances();
    }

    /**
     * Derived capability: whether new custom volumes are permitted by role and driver.
     */
    public function allowsVolumes(): bool
    {
        return $this->driver->supportedVolumeTypes() !== [] && $this->usage->allowsVolumes();
    }

    /**
     * Supported custom volume content types derived from the backing driver.
     *
     * @return list<string>
     */
    public function supportedVolumeTypes(): array
    {
        return $this->driver->supportedVolumeTypes();
    }
}
