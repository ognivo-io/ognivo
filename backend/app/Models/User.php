<?php

declare(strict_types=1);

namespace App\Models;

use App\Audit\Auditable;
use App\Enums\SuspensionSource;
use App\Enums\TwoFactor\TwoFactorMethodStatus;
use App\Enums\User\UserStatusReason;
use App\Notifications\QueuedResetPasswordNotification;
use App\Notifications\QueuedVerifyEmailNotification;
use App\States\User\UserState;
use Database\Factories\UserFactory;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Laravel\Sanctum\HasApiTokens;
use Laravel\Sanctum\PersonalAccessToken;
use Override;
use Spatie\ModelStates\HasStates;
use Spatie\Permission\Traits\HasRoles;

/**
 * Model representing an application user.
 *
 * @property int $id
 * @property string $name
 * @property string $email
 * @property UserState $status (active, pending, suspended, inactive, deleting, deletion_failed)
 * @property UserStatusReason|null $status_reason
 * @property string|null $status_note
 * @property Carbon|null $status_changed_at
 * @property int|null $status_changed_by_id
 * @property SuspensionSource|null $status_changed_by_source
 * @property string|null $project_name
 * @property int|null $quota_group_id
 * @property Carbon|null $email_verified_at
 * @property string $password
 * @property string $password_salt
 * @property string|null $remember_token
 * @property int $session_version
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read QuotaGroup|null $quotaGroup
 * @property-read UserTwoFactorMethod|null $activeTwoFactorMethod
 * @property-read UserTwoFactorMethod|null $pendingTwoFactorMethod
 *
 * @method MorphMany<PersonalAccessToken, $this> tokens()
 */
final class User extends Authenticatable implements MustVerifyEmail
{
    use Auditable;
    use HasApiTokens;

    /** @use HasFactory<UserFactory> */
    use HasFactory;

    use HasRoles;
    use HasStates;
    use Notifiable;

    /**
     * Whitelist of attributes tracked for audit logging.
     *
     * @var list<string>
     */
    protected array $auditable = [
        'name',
        'email',
        'status',
        'role',
        'quota_group_id',
    ];

    /**
     * Temporary holder for original role prior to syncRoles.
     */
    public ?string $originalRole = null;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'email',
        'status',
        'password',
        'password_salt',
        'project_name',
        'quota_group_id',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'password_salt',
        'remember_token',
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
            'email_verified_at' => 'datetime',
            'status' => UserState::class,
            'status_reason' => UserStatusReason::class,
            'status_note' => 'string',
            'status_changed_at' => 'datetime',
            'status_changed_by_id' => 'integer',
            'status_changed_by_source' => SuspensionSource::class,
            'session_version' => 'integer',
        ];
    }

    /**
     * Quota assigned to this user.
     *
     * @return HasOne<UserQuota, $this>
     */
    public function quota(): HasOne
    {
        return $this->hasOne(UserQuota::class);
    }

    /**
     * The administrator who performed the most recent status transition, if applicable.
     *
     * @return BelongsTo<self, $this>
     */
    public function statusChangedBy(): BelongsTo
    {
        return $this->belongsTo(self::class, 'status_changed_by_id');
    }

    /**
     * Determine whether an external integration may reactivate this user account.
     */
    public function canBeReactivatedByExternal(): bool
    {
        if ($this->status_changed_by_source === SuspensionSource::Admin) {
            return false;
        }

        return $this->status_reason?->isRestrictedFromExternalReactivation() !== true;
    }

    /**
     * Quota group assigned to this user.
     *
     * @return BelongsTo<QuotaGroup, $this>
     */
    public function quotaGroup(): BelongsTo
    {
        return $this->belongsTo(QuotaGroup::class);
    }

    /**
     * Virtual machines owned by this user.
     *
     * @return HasMany<VirtualMachine, $this>
     */
    public function virtualMachines(): HasMany
    {
        return $this->hasMany(VirtualMachine::class);
    }

    /**
     * Snapshots owned by this user.
     *
     * @return HasMany<VmSnapshot, $this>
     */
    public function snapshots(): HasMany
    {
        return $this->hasMany(VmSnapshot::class, 'user_id');
    }

    /**
     * Ensure this user has an assigned UUID-based project name for hypervisor isolation.
     */
    public function ensureProjectName(): string
    {
        if ($this->project_name !== null && $this->project_name !== '') {
            return $this->project_name;
        }

        $projectName = sprintf('proj-%s', Str::uuid()->toString());
        $this->project_name = $projectName;
        $this->save();

        return $projectName;
    }

    /**
     * IP allocations assigned to or reserved by this user.
     *
     * @return HasMany<IpAllocation, $this>
     */
    public function ipAllocations(): HasMany
    {
        return $this->hasMany(IpAllocation::class);
    }

    /**
     * SSH public keys owned by this user.
     *
     * @return HasMany<SshKey, $this>
     */
    public function sshKeys(): HasMany
    {
        return $this->hasMany(SshKey::class);
    }

    /**
     * All two-factor authentication method bindings for this user.
     *
     * @return HasMany<UserTwoFactorMethod, $this>
     */
    public function twoFactorMethods(): HasMany
    {
        return $this->hasMany(UserTwoFactorMethod::class);
    }

    /**
     * Active two-factor authentication method binding for this user, if any.
     *
     * @return HasOne<UserTwoFactorMethod, $this>
     */
    public function activeTwoFactorMethod(): HasOne
    {
        return $this->hasOne(UserTwoFactorMethod::class)
            ->where('status', TwoFactorMethodStatus::Active->value);
    }

    /**
     * Pending (unconfirmed setup or switch) two-factor authentication method binding, if any.
     *
     * @return HasOne<UserTwoFactorMethod, $this>
     */
    public function pendingTwoFactorMethod(): HasOne
    {
        return $this->hasOne(UserTwoFactorMethod::class)
            ->where('status', TwoFactorMethodStatus::Pending->value);
    }

    /**
     * Recovery codes owned by this user.
     *
     * @return HasMany<UserTwoFactorRecoveryCode, $this>
     */
    public function twoFactorRecoveryCodes(): HasMany
    {
        return $this->hasMany(UserTwoFactorRecoveryCode::class);
    }

    /**
     * Email verification codes issued to this user.
     *
     * @return HasMany<TwoFactorEmailCode, $this>
     */
    public function twoFactorEmailCodes(): HasMany
    {
        return $this->hasMany(TwoFactorEmailCode::class);
    }

    /**
     * Determine whether the user currently has an active two-factor authentication method.
     */
    public function hasTwoFactorEnabled(): bool
    {
        if ($this->relationLoaded('activeTwoFactorMethod')) {
            return $this->activeTwoFactorMethod !== null;
        }

        return $this->activeTwoFactorMethod()->exists();
    }

    /**
     * Atomically increment session_version to invalidate all other active browser sessions.
     */
    public function bumpSessionVersion(): int
    {
        $this->increment('session_version');
        $fresh = $this->fresh(['activeTwoFactorMethod']);
        $version = $fresh !== null ? $fresh->session_version : ($this->session_version + 1);
        $this->session_version = $version;

        return $version;
    }

    /**
     * Send password reset notification asynchronously via Redis queue.
     *
     * @param  string  $token
     */
    #[Override]
    public function sendPasswordResetNotification($token): void
    {
        $this->notify(new QueuedResetPasswordNotification($token));
    }

    /**
     * Send email verification notification asynchronously via Redis queue.
     */
    #[Override]
    public function sendEmailVerificationNotification(): void
    {
        $this->notify(new QueuedVerifyEmailNotification);
    }
}
