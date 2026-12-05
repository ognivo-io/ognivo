<?php

declare(strict_types=1);

namespace App\Models;

use Database\Factories\SshKeyFactory;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Carbon;
use Override;

/**
 * Model representing an SSH public key belonging to a user.
 *
 * @property int $id
 * @property int $user_id
 * @property string $name
 * @property string $public_key
 * @property string $fingerprint
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read User $user
 * @property-read Collection<int, VirtualMachine> $virtualMachines
 */
final class SshKey extends Model
{
    /** @use HasFactory<SshKeyFactory> */
    use HasFactory;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'user_id',
        'name',
        'public_key',
        'fingerprint',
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
        ];
    }

    /**
     * User who owns this SSH key.
     *
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Virtual machines associated with this SSH key.
     *
     * @return BelongsToMany<VirtualMachine, $this>
     */
    public function virtualMachines(): BelongsToMany
    {
        return $this->belongsToMany(VirtualMachine::class, 'ssh_key_vm', 'ssh_key_id', 'virtual_machine_id');
    }
}
