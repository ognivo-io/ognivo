<?php

declare(strict_types=1);

namespace App\Models;

use Database\Factories\ServiceTokenFactory;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Override;

/**
 * Model representing a service token (API key) for external services, daemons, or integrations.
 *
 * @property int $id
 * @property string $name
 * @property string|null $token_prefix
 * @property string|null $description
 * @property string $token_hash
 * @property list<string> $abilities
 * @property int $rate_limit_per_minute
 * @property Carbon|null $last_used_at
 * @property Carbon|null $expires_at
 * @property Carbon|null $revoked_at
 * @property int|null $created_by_user_id
 * @property int|null $revoked_by_user_id
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read User|null $createdBy
 * @property-read User|null $revokedBy
 */
final class ServiceToken extends Model
{
    /** @use HasFactory<ServiceTokenFactory> */
    use HasFactory;

    public const string TOKEN_PREFIX = 'srv_';

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'token_prefix',
        'description',
        'token_hash',
        'abilities',
        'rate_limit_per_minute',
        'last_used_at',
        'expires_at',
        'revoked_at',
        'created_by_user_id',
        'revoked_by_user_id',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'token_hash',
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
            'abilities' => 'array',
            'rate_limit_per_minute' => 'integer',
            'last_used_at' => 'datetime',
            'expires_at' => 'datetime',
            'revoked_at' => 'datetime',
            'created_by_user_id' => 'integer',
            'revoked_by_user_id' => 'integer',
        ];
    }

    /**
     * The user who created this service token, if any.
     *
     * @return BelongsTo<User, $this>
     */
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    /**
     * The user who revoked this service token, if any.
     *
     * @return BelongsTo<User, $this>
     */
    public function revokedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'revoked_by_user_id');
    }

    /**
     * Scope query to active (non-revoked, non-expired) service tokens.
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query
            ->whereNull('revoked_at')
            ->where(function (Builder $q): void {
                $q->whereNull('expires_at')->orWhere('expires_at', '>', now());
            });
    }

    /**
     * Generate and persist a new service token, returning the model and one-time plain-text secret.
     *
     * @param  list<string>  $abilities
     * @return array{token: self, plain_text_token: string}
     */
    public static function generate(
        string $name,
        array $abilities,
        ?DateTimeInterface $expiresAt = null,
        ?User $creator = null,
        ?string $description = null,
        int $rateLimitPerMinute = 60,
    ): array {
        $secret = bin2hex(random_bytes(20));
        $tokenHash = hash('sha256', $secret);
        $tokenPrefix = self::TOKEN_PREFIX.substr($secret, 0, 8);

        $model = self::query()->create([
            'name' => $name,
            'token_prefix' => $tokenPrefix,
            'description' => $description,
            'token_hash' => $tokenHash,
            'abilities' => $abilities,
            'rate_limit_per_minute' => $rateLimitPerMinute,
            'expires_at' => $expiresAt,
            'created_by_user_id' => $creator?->id,
        ]);

        return [
            'token' => $model,
            'plain_text_token' => self::TOKEN_PREFIX.$secret,
        ];
    }

    /**
     * Look up an active service token by its full plain-text Bearer secret using constant-time hash comparison.
     */
    public static function findByPlainText(string $plainTextToken): ?self
    {
        if (! str_starts_with($plainTextToken, self::TOKEN_PREFIX)) {
            return null;
        }

        $secret = substr($plainTextToken, strlen(self::TOKEN_PREFIX));
        if ($secret === '') {
            return null;
        }

        $hash = hash('sha256', $secret);
        $token = self::query()->where('token_hash', $hash)->first();

        if ($token === null || ! hash_equals($token->token_hash, $hash) || ! $token->isValid()) {
            return null;
        }

        return $token;
    }

    /**
     * Determine whether the token grants the given ability or legacy wildcard '*'.
     */
    public function hasAbility(string $ability): bool
    {
        return in_array('*', $this->abilities, true) || in_array($ability, $this->abilities, true);
    }

    /**
     * Determine whether the token has been revoked.
     */
    public function isRevoked(): bool
    {
        return $this->revoked_at !== null;
    }

    /**
     * Determine whether the token has passed its expiration timestamp.
     */
    public function isExpired(): bool
    {
        return $this->expires_at !== null && $this->expires_at->isPast();
    }

    /**
     * Determine whether the token is neither revoked nor expired.
     */
    public function isValid(): bool
    {
        return ! $this->isRevoked() && ! $this->isExpired();
    }

    /**
     * Alias for isValid() indicating whether the token is currently active.
     */
    public function isActive(): bool
    {
        return $this->isValid();
    }

    /**
     * Soft-revoke the token, preserving its record and audit trail.
     */
    public function revoke(?User $revokedBy = null): void
    {
        $this->revoked_at = Carbon::now();
        $this->revoked_by_user_id = $revokedBy?->id;
        $this->save();
    }
}
