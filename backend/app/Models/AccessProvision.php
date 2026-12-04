<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Override;

/**
 * Ephemeral encrypted credential provision record for a VirtualMachine.
 *
 * @property int $id
 * @property int $vm_id
 * @property int $credential_revision
 * @property string|null $hashed_password
 * @property Carbon $expires_at
 * @property Carbon|null $consumed_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read VirtualMachine $vm
 */
final class AccessProvision extends Model
{
    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'vm_id',
        'credential_revision',
        'hashed_password',
        'expires_at',
        'consumed_at',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'hashed_password',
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
            'vm_id' => 'integer',
            'credential_revision' => 'integer',
            'hashed_password' => 'encrypted',
            'expires_at' => 'datetime',
            'consumed_at' => 'datetime',
        ];
    }

    /**
     * Virtual machine this access provision belongs to.
     *
     * @return BelongsTo<VirtualMachine, $this>
     */
    public function vm(): BelongsTo
    {
        return $this->belongsTo(VirtualMachine::class, 'vm_id');
    }

    /**
     * Determine whether this access provision has passed its expiration time.
     */
    public function isExpired(): bool
    {
        return $this->expires_at->isPast();
    }

    /**
     * Determine whether this access provision has already been consumed.
     */
    public function isConsumed(): bool
    {
        return $this->consumed_at !== null;
    }

    /**
     * Scrub the encrypted hashed password and record consumption timestamp if unset.
     */
    public function clearSecret(): void
    {
        $this->update([
            'hashed_password' => null,
            'consumed_at' => $this->consumed_at ?? now(),
        ]);
    }
}
