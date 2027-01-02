<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\IpAllocationStatus;
use App\Enums\NetworkStatus;
use App\Enums\Vm\AccessMethod;
use App\Enums\Vm\AccessStatus;
use App\Enums\Vm\InstanceType;
use App\Enums\Vm\VmLockScope;
use App\Events\AdminVirtualMachineStatusUpdated;
use App\Events\VirtualMachineStatusUpdated;
use App\Jobs\PurgeVmMetricsJob;
use App\States\Vm\Deleted;
use App\States\Vm\Failed;
use App\States\Vm\VmState;
use Database\Factories\VirtualMachineFactory;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Override;
use Spatie\ModelStates\HasStates;

/**
 * Model representing a provisioned or pending Virtual Machine / Container instance.
 *
 * @property int $id
 * @property int $user_id
 * @property int|null $host_id
 * @property int|null $host_storage_pool_id
 * @property int|null $vps_plan_version_id
 * @property Carbon|null $last_auto_snapshot_at
 * @property string $name
 * @property string $incus_project
 * @property InstanceType $instance_type
 * @property VmState $status
 * @property bool $resources_held
 * @property int $cpu_cores
 * @property int $ram_mb
 * @property int $disk_gb
 * @property int|null $net_download_mbps
 * @property int|null $net_upload_mbps
 * @property string $os_image
 * @property string|null $ipv4_address
 * @property string|null $ipv6_address
 * @property-read string|null $mac_address
 * @property NetworkStatus|null $network_status
 * @property Carbon|null $network_wait_started_at
 * @property NetworkStatus|null $ipv6_network_status
 * @property Carbon|null $ipv6_network_wait_started_at
 * @property array<string, mixed>|null $cloud_init
 * @property AccessMethod $access_method
 * @property AccessStatus|null $access_status
 * @property array<string, mixed>|null $access_progress
 * @property Carbon|null $access_applied_at
 * @property string|null $access_error
 * @property string|null $default_user
 * @property int $credential_revision
 * @property array<array-key, mixed>|null $access_warnings
 * @property bool $guest_password_set
 * @property bool $ssh_password_auth
 * @property array<string, mixed>|null $metadata
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Collection<int, AccessProvision> $accessProvisions
 * @property-read AccessProvision|null $latestAccessProvision
 * @property-read Collection<int, VmLock> $locks
 */
final class VirtualMachine extends Model
{
    /** @use HasFactory<VirtualMachineFactory> */
    use HasFactory;

    use HasStates;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'user_id',
        'host_id',
        'host_storage_pool_id',
        'name',
        'incus_project',
        'instance_type',
        'status',
        'resources_held',
        'cpu_cores',
        'ram_mb',
        'disk_gb',
        'os_image',
        'ipv4_address',
        'ipv6_address',
        'network_status',
        'network_wait_started_at',
        'ipv6_network_status',
        'ipv6_network_wait_started_at',
        'cloud_init',
        'access_method',
        'access_status',
        'access_progress',
        'access_applied_at',
        'access_error',
        'default_user',
        'credential_revision',
        'access_warnings',
        'guest_password_set',
        'ssh_password_auth',
        'metadata',
    ];

    /**
     * Get the attributes that should be cast.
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
            'vps_plan_version_id' => 'integer',
            'last_auto_snapshot_at' => 'datetime',
            'instance_type' => InstanceType::class,
            'cpu_cores' => 'integer',
            'ram_mb' => 'integer',
            'disk_gb' => 'integer',
            'net_download_mbps' => 'integer',
            'net_upload_mbps' => 'integer',
            'cloud_init' => 'array',
            'access_method' => AccessMethod::class,
            'access_status' => AccessStatus::class,
            'access_progress' => 'array',
            'access_applied_at' => 'datetime',
            'access_error' => 'string',
            'default_user' => 'string',
            'credential_revision' => 'integer',
            'access_warnings' => 'array',
            'guest_password_set' => 'boolean',
            'ssh_password_auth' => 'boolean',
            'metadata' => 'array',
            'status' => VmState::class,
            'resources_held' => 'boolean',
            'network_status' => NetworkStatus::class,
            'network_wait_started_at' => 'datetime',
            'ipv6_network_status' => NetworkStatus::class,
            'ipv6_network_wait_started_at' => 'datetime',
        ];
    }

    /**
     * The owner of this virtual machine.
     *
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Independent policy locks attached to this virtual machine (admin, external, account).
     *
     * @return HasMany<VmLock, $this>
     */
    public function locks(): HasMany
    {
        return $this->hasMany(VmLock::class, 'virtual_machine_id');
    }

    /**
     * The host running this virtual machine.
     *
     * @return BelongsTo<Host, $this>
     */
    public function host(): BelongsTo
    {
        return $this->belongsTo(Host::class);
    }

    /**
     * The storage pool holding this virtual machine's root disk.
     *
     * @return BelongsTo<HostStoragePool, $this>
     */
    public function storagePool(): BelongsTo
    {
        return $this->belongsTo(HostStoragePool::class, 'host_storage_pool_id');
    }

    /**
     * The VPS plan version associated with this virtual machine.
     *
     * @return BelongsTo<VpsPlanVersion, $this>
     */
    public function vpsPlanVersion(): BelongsTo
    {
        return $this->belongsTo(VpsPlanVersion::class, 'vps_plan_version_id');
    }

    /**
     * OS Image catalog definition for this workload.
     *
     * @return BelongsTo<Image, $this>
     */
    public function image(): BelongsTo
    {
        return $this->belongsTo(Image::class, 'os_image', 'name');
    }

    /**
     * IP allocations assigned to this virtual machine.
     *
     * @return HasMany<IpAllocation, $this>
     */
    public function allocations(): HasMany
    {
        return $this->hasMany(IpAllocation::class, 'virtual_machine_id');
    }

    /**
     * Active IPv4 allocation assigned to this virtual machine.
     *
     * @return HasOne<IpAllocation, $this>
     */
    public function ipv4Allocation(): HasOne
    {
        return $this->hasOne(IpAllocation::class, 'virtual_machine_id')
            ->where('status', IpAllocationStatus::Allocated->value)
            ->where('ip_version', 4);
    }

    /**
     * Active IPv6 allocation assigned to this virtual machine.
     *
     * @return HasOne<IpAllocation, $this>
     */
    public function ipv6Allocation(): HasOne
    {
        return $this->hasOne(IpAllocation::class, 'virtual_machine_id')
            ->where('status', IpAllocationStatus::Allocated->value)
            ->where('ip_version', 6);
    }

    /**
     * Primary active IP allocation assigned to this virtual machine (IPv4).
     *
     * Legacy alias for ipv4Allocation(). Prefer ipv4Allocation() or ipv6Allocation().
     *
     * @return HasOne<IpAllocation, $this>
     */
    public function primaryAllocation(): HasOne
    {
        return $this->ipv4Allocation();
    }

    /**
     * MAC address derived from any active allocation ordered by id ASC.
     */
    public function getMacAddressAttribute(): ?string
    {
        /** @var list<IpAllocation> $loaded */
        $loaded = [];

        foreach (['ipv4Allocation', 'ipv6Allocation', 'primaryAllocation'] as $relation) {
            if ($this->relationLoaded($relation)) {
                $item = $this->getRelation($relation);
                if ($item instanceof IpAllocation) {
                    $loaded[] = $item;
                }
            }
        }

        if ($loaded !== []) {
            usort($loaded, static fn (IpAllocation $a, IpAllocation $b): int => $a->id <=> $b->id);

            foreach ($loaded as $item) {
                if ($item->mac_address !== null) {
                    return $item->mac_address;
                }
            }

            return null;
        }

        if ($this->relationLoaded('allocations')) {
            $allocations = $this->getRelation('allocations');
            if ($allocations instanceof Collection) {
                /** @var Collection<int, IpAllocation> $allocations */
                $firstAllocated = $allocations
                    ->filter(static fn (IpAllocation $allocation): bool => $allocation->status === IpAllocationStatus::Allocated)
                    ->sortBy('id')
                    ->first();

                return $firstAllocated?->mac_address;
            }
        }

        if ($this->relationLoaded('ipv4Allocation') && $this->relationLoaded('ipv6Allocation')) {
            return null;
        }

        $macAddress = $this->allocations()
            ->where('status', IpAllocationStatus::Allocated->value)
            ->orderBy('id')
            ->value('mac_address');

        return is_string($macAddress) ? $macAddress : null;
    }

    /**
     * State drift reports recorded for this virtual machine.
     *
     * @return HasMany<DriftReport, $this>
     */
    public function driftReports(): HasMany
    {
        return $this->hasMany(DriftReport::class);
    }

    /**
     * Snapshots captured for this virtual machine.
     *
     * @return HasMany<VmSnapshot, $this>
     */
    public function snapshots(): HasMany
    {
        return $this->hasMany(VmSnapshot::class, 'virtual_machine_id');
    }

    /**
     * SSH public keys attached to this virtual machine.
     *
     * @return BelongsToMany<SshKey, $this>
     */
    public function sshKeys(): BelongsToMany
    {
        return $this->belongsToMany(SshKey::class, 'ssh_key_vm', 'virtual_machine_id', 'ssh_key_id');
    }

    /**
     * Ephemeral credential provision records associated with this virtual machine.
     *
     * @return HasMany<AccessProvision, $this>
     */
    public function accessProvisions(): HasMany
    {
        return $this->hasMany(AccessProvision::class, 'vm_id');
    }

    /**
     * Most recent ephemeral credential provision record for this virtual machine.
     *
     * @return HasOne<AccessProvision, $this>
     */
    public function latestAccessProvision(): HasOne
    {
        return $this->hasOne(AccessProvision::class, 'vm_id')->latestOfMany('id');
    }

    /**
     * Transient property tracking whether to broadcast full resource or compact delta.
     */
    public ?string $wsBroadcastType = null;

    /**
     * Determine whether this VM carries at least one active policy lock.
     */
    public function isSuspended(): bool
    {
        return $this->relationLoaded('locks')
            ? $this->locks->isNotEmpty()
            : $this->locks()->exists();
    }

    /**
     * Determine whether this VM carries an active lock for the given scope.
     */
    public function hasLock(VmLockScope $scope): bool
    {
        if ($this->relationLoaded('locks')) {
            return $this->locks->contains(static fn (VmLock $lock): bool => $lock->scope === $scope);
        }

        return $this->locks()->where('scope', $scope->value)->exists();
    }

    /**
     * Return the highest-precedence active lock (admin > account > external), or null when unlocked.
     */
    public function primaryLock(): ?VmLock
    {
        $this->loadMissing('locks');

        /** @var VmLock|null $primary */
        $primary = $this->locks
            ->sortBy(static fn (VmLock $lock): int => $lock->scope->priority())
            ->first();

        return $primary;
    }

    /**
     * Broadcast a compact WebSocket delta after lock rows change outside VirtualMachine::save().
     */
    public function broadcastSuspensionDelta(): void
    {
        try {
            $this->load('locks');
            event(new VirtualMachineStatusUpdated($this, true));
            event(new AdminVirtualMachineStatusUpdated($this, true));
        } catch (\Throwable) {
            // Silently ignore broadcast failure so transactions never fail
        }
    }

    /**
     * Determine whether this VM still consumes host capacity, quota, and IP resources.
     */
    public function consumesResources(): bool
    {
        if ($this->status->equals(Deleted::class)) {
            return false;
        }

        if ($this->status->equals(Failed::class)) {
            return (bool) $this->resources_held;
        }

        return true;
    }

    /**
     * Scope VMs that still consume host capacity, quota, and IP resources.
     *
     * @param  EloquentBuilder<self>  $query
     * @return EloquentBuilder<self>
     */
    public function scopeConsumingResources(EloquentBuilder $query): EloquentBuilder
    {
        return $query->where('status', '!=', Deleted::$name)
            ->where(static function (EloquentBuilder $nested): void {
                $nested->where('status', '!=', Failed::$name)
                    ->orWhere('resources_held', true);
            });
    }

    /**
     * Apply the resource-consuming constraint to a base query builder instance.
     */
    public static function applyConsumingResourcesConstraint(QueryBuilder $query): QueryBuilder
    {
        return $query->where('status', '!=', Deleted::$name)
            ->where(static function (QueryBuilder $nested): void {
                $nested->where('status', '!=', Failed::$name)
                    ->orWhere('resources_held', true);
            });
    }

    /**
     * Bootstrap model events to broadcast real-time state transitions via WebSockets.
     */
    #[Override]
    protected static function booted(): void
    {
        self::saving(function (self $vm): void {
            $runtimeKeys = [
                'status',
                'resources_held',
                'ipv4_address',
                'ipv6_address',
                'network_status',
                'ipv6_network_status',
                'metadata',
            ];
            $structuralKeys = ['name', 'host_id', 'host_storage_pool_id', 'cpu_cores', 'ram_mb', 'disk_gb', 'os_image', 'incus_project', 'instance_type'];

            if (! $vm->exists || $vm->isDirty($structuralKeys)) {
                $vm->wsBroadcastType = 'full';
            } elseif ($vm->isDirty($runtimeKeys)) {
                $vm->wsBroadcastType = 'delta';
            } else {
                $vm->wsBroadcastType = null;
            }
        });

        self::saved(function (self $vm): void {
            if ($vm->status->equals(Deleted::class)) {
                try {
                    $vm->snapshots()->delete();
                } catch (\Throwable) {
                    // Ignore if table not yet migrated in isolated unit tests
                }

                self::purgeMetricsCacheAndDispatch($vm);
            }

            if ($vm->wsBroadcastType !== null) {
                $broadcastType = $vm->wsBroadcastType;
                $vm->wsBroadcastType = null;

                try {
                    $isDelta = ($broadcastType === 'delta');
                    event(new VirtualMachineStatusUpdated($vm, $isDelta));
                    event(new AdminVirtualMachineStatusUpdated($vm, $isDelta));
                } catch (\Throwable) {
                    // Silently ignore broadcast failure so transactions never fail
                }
            }
        });

        self::deleted(function (self $vm): void {
            self::purgeMetricsCacheAndDispatch($vm);
        });
    }

    /**
     * Clear cached metric counters/totals and dispatch async DB purge for a deleted VM.
     */
    private static function purgeMetricsCacheAndDispatch(self $vm): void
    {
        try {
            Cache::forget("metrics:counters:{$vm->id}");
            Cache::forget("metrics:totals_latest:{$vm->id}");
            PurgeVmMetricsJob::dispatch($vm->id);
        } catch (\Throwable) {
            // Ignore if queue or cache is unavailable in isolated unit tests
        }
    }
}
