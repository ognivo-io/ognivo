<?php

declare(strict_types=1);

namespace App\Models;

use App\Casts\TolerantOsTypeCast;
use App\Enums\Image\OsType;
use App\Enums\Vm\InstanceType;
use App\Services\ImageAttachmentService;
use Database\Factories\ImageFactory;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Override;

/**
 * Model representing an administrator-approved image allowlist entry.
 *
 * @property int $id
 * @property string $name
 * @property string $alias
 * @property string $source
 * @property string $protocol
 * @property OsType $os_type
 * @property bool $enabled
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Collection<int, Host> $hosts
 * @property-read Collection<int, ImageTypeProfile> $profiles
 * @property-read Collection<int, VirtualMachine> $virtualMachines
 */
final class Image extends Model
{
    /** @use HasFactory<ImageFactory> */
    use HasFactory;

    /**
     * Bootstrap model events to attach newly registered images to eligible compute nodes.
     */
    #[Override]
    protected static function booted(): void
    {
        self::saving(function (Image $image): void {
            if (empty($image->alias) && ! empty($image->name)) {
                $image->alias = $image->name;
            }
        });

        self::created(function (Image $image): void {
            try {
                app(ImageAttachmentService::class)->attachToAutoAttachHosts($image);
            } catch (\Throwable) {
                // Silently ignore during migrations or before schema readiness
            }
        });
    }

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'alias',
        'source',
        'protocol',
        'os_type',
        'enabled',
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
            'os_type' => TolerantOsTypeCast::class,
            'enabled' => 'boolean',
        ];
    }

    /**
     * Compute nodes associated with this image.
     *
     * @return BelongsToMany<Host, $this>
     */
    public function hosts(): BelongsToMany
    {
        return $this->belongsToMany(Host::class, 'host_image')->withTimestamps();
    }

    /**
     * Instance-type capability profiles associated with this image.
     *
     * @return HasMany<ImageTypeProfile, $this>
     */
    public function profiles(): HasMany
    {
        return $this->hasMany(ImageTypeProfile::class);
    }

    /**
     * Retrieve the capability profile for the given instance type ('container' or 'virtual-machine'/'vm').
     */
    public function profileForType(InstanceType|string $instanceType): ?ImageTypeProfile
    {
        $normalized = InstanceType::tryFromNormalized($instanceType);
        if ($normalized === null) {
            return null;
        }

        if ($this->relationLoaded('profiles')) {
            return $this->profiles->first(
                static fn (ImageTypeProfile $profile): bool => $profile->instance_type === $normalized
            );
        }

        return $this->profiles()->where('instance_type', $normalized->value)->first();
    }

    /**
     * Virtual machines referencing this image.
     *
     * @return HasMany<VirtualMachine, $this>
     */
    public function virtualMachines(): HasMany
    {
        return $this->hasMany(VirtualMachine::class, 'os_image', 'name');
    }
}
