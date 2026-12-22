<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\TwoFactor\EmailCodePurpose;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Override;

/**
 * Model representing a salted SHA-256 hashed single-use 2FA email verification code.
 *
 * @property int $id
 * @property int $user_id
 * @property EmailCodePurpose $purpose
 * @property string $target_email
 * @property string $code_hash
 * @property string $code_salt
 * @property int $attempts
 * @property Carbon $expires_at
 * @property Carbon|null $consumed_at
 * @property Carbon|null $invalidated_at
 * @property Carbon|null $created_at
 * @property-read User $user
 */
final class TwoFactorEmailCode extends Model
{
    /**
     * @var string
     */
    protected $table = 'two_factor_email_codes';

    /**
     * @var bool
     */
    public $timestamps = false;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'user_id',
        'purpose',
        'target_email',
        'code_hash',
        'code_salt',
        'attempts',
        'expires_at',
        'consumed_at',
        'invalidated_at',
        'created_at',
    ];

    /**
     * @var list<string>
     */
    protected $hidden = [
        'code_hash',
        'code_salt',
    ];

    /**
     * @return array<string, string>
     */
    #[Override]
    protected function casts(): array
    {
        return [
            'purpose' => EmailCodePurpose::class,
            'attempts' => 'integer',
            'expires_at' => 'datetime',
            'consumed_at' => 'datetime',
            'invalidated_at' => 'datetime',
            'created_at' => 'datetime',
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
