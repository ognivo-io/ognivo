<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\Image\CapabilitiesSource;
use App\Enums\Image\SshServerMode;
use App\Enums\Vm\InstanceType;
use Database\Factories\ImageTypeProfileFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Override;

/**
 * Model representing instance-type-specific capability metadata for an OS image.
 *
 * @property int $id
 * @property int $image_id
 * @property InstanceType $instance_type
 * @property bool $has_cloud_init
 * @property string|null $cloud_init_alias_override
 * @property bool $has_agent
 * @property bool $agent_requires_cdrom
 * @property SshServerMode $ssh_server
 * @property string|null $default_user
 * @property CapabilitiesSource $capabilities_source
 * @property array<string, mixed>|null $discovered_metadata
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Image $image
 */
final class ImageTypeProfile extends Model
{
    /** @use HasFactory<ImageTypeProfileFactory> */
    use HasFactory;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'image_id',
        'instance_type',
        'has_cloud_init',
        'cloud_init_alias_override',
        'has_agent',
        'agent_requires_cdrom',
        'ssh_server',
        'default_user',
        'capabilities_source',
        'discovered_metadata',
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
            'image_id' => 'integer',
            'instance_type' => InstanceType::class,
            'has_cloud_init' => 'boolean',
            'has_agent' => 'boolean',
            'agent_requires_cdrom' => 'boolean',
            'ssh_server' => SshServerMode::class,
            'capabilities_source' => CapabilitiesSource::class,
            'discovered_metadata' => 'array',
        ];
    }

    /**
     * OS image this capability profile belongs to.
     *
     * @return BelongsTo<Image, $this>
     */
    public function image(): BelongsTo
    {
        return $this->belongsTo(Image::class);
    }

    /**
     * Determine whether instances using this profile support host-side command execution.
     */
    public function canExec(): bool
    {
        return $this->instance_type->isContainer() || $this->has_agent;
    }

    /**
     * Determine the initial provisioning access mechanism for this profile.
     */
    public function initialAccessMethod(): string
    {
        if ($this->canExec()) {
            return 'exec';
        }

        if ($this->has_cloud_init) {
            return 'cloud_init';
        }

        return 'none';
    }

    /**
     * Determine whether post-creation guest access (e.g. password reset, SSH key injection) is supported.
     */
    public function supportsPostCreateAccess(): bool
    {
        return $this->canExec();
    }

    /**
     * Determine whether this profile has enough known capabilities to provision an instance.
     */
    public function isUsable(): bool
    {
        return $this->capabilities_source !== CapabilitiesSource::Unknown
            && ($this->instance_type->isContainer() || $this->has_cloud_init || $this->has_agent);
    }
}
