<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\TwoFactor\TwoFactorMethod;
use App\Enums\TwoFactor\TwoFactorMethodStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Override;

/**
 * Model representing a pending or active 2FA method configured by a user.
 *
 * @property int $id
 * @property int $user_id
 * @property TwoFactorMethod $method
 * @property TwoFactorMethodStatus $status
 * @property string|null $secret
 * @property int|null $last_totp_timestamp
 * @property array<string, mixed>|null $meta
 * @property Carbon|null $confirmed_at
 * @property Carbon|null $last_used_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read User $user
 */
final class UserTwoFactorMethod extends Model
{
    /**
     * @var string
     */
    protected $table = 'user_two_factor_methods';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'user_id',
        'method',
        'status',
        'secret',
        'last_totp_timestamp',
        'meta',
        'confirmed_at',
        'last_used_at',
    ];

    /**
     * @var list<string>
     */
    protected $hidden = [
        'secret',
    ];

    /**
     * @return array<string, string>
     */
    #[Override]
    protected function casts(): array
    {
        return [
            'method' => TwoFactorMethod::class,
            'status' => TwoFactorMethodStatus::class,
            'secret' => 'encrypted',
            'last_totp_timestamp' => 'integer',
            'meta' => 'array',
            'confirmed_at' => 'datetime',
            'last_used_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
