<?php

declare(strict_types=1);

namespace App\Services;

use App\Actions\TwoFactor\VerifySecondFactorAction;
use App\Audit\AuditAction;
use App\Audit\AuditContext;
use App\Audit\AuditEntry;
use App\Audit\AuditLogger;
use App\Audit\AuditOutcome;
use App\DTO\Auth\LoginDTO;
use App\DTO\Auth\RegisterDTO;
use App\DTO\Auth\UpdateProfileDTO;
use App\DTO\TwoFactor\TwoFactorAssertionDTO;
use App\Enums\TwoFactor\EmailCodePurpose;
use App\Enums\TwoFactor\TwoFactorMethodStatus;
use App\Models\QuotaGroup;
use App\Models\SystemSetting;
use App\Models\User;
use App\Models\UserQuota;
use App\Services\TwoFactor\Drivers\EmailCodeDriver;
use App\States\User\Active;
use App\States\User\Pending;
use App\ValueObjects\TwoFactor\TwoFactorChallengeContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Spatie\Permission\Models\Role;

/**
 * Service managing user authentication, registration onboarding, and credential lifecycle.
 */
final class AuthService
{
    private const string BASE62_ALPHABET = '0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz';

    private const int SALT_LENGTH = 24;

    public function __construct(
        private readonly ?AuditLogger $auditLogger = null,
    ) {}

    private function logger(): AuditLogger
    {
        return $this->auditLogger ?? app(AuditLogger::class);
    }

    /**
     * Generate a cryptographically secure random Base62 salt string.
     */
    public function generateBase62Salt(int $length = self::SALT_LENGTH): string
    {
        $salt = '';
        for ($i = 0; $i < $length; $i++) {
            $salt .= self::BASE62_ALPHABET[random_int(0, 61)];
        }

        return $salt;
    }

    /**
     * Compute HMAC-SHA256 pre-hash binding the per-user salt, plaintext password, and server secret key.
     */
    private function computePreHash(string $plainPassword, string $salt, string $pepperKey): string
    {
        return hash_hmac('sha256', $salt.':'.$plainPassword, $pepperKey);
    }

    /**
     * Resolve the active server-side application key.
     */
    private function activeKey(): string
    {
        /** @var mixed $key */
        $key = config('app.key');
        if (! is_string($key) || $key === '') {
            throw new RuntimeException('Application key (app.key) is not configured.');
        }

        return $key;
    }

    /**
     * Resolve the list of previous application keys for seamless key rotation.
     *
     * @return list<string>
     */
    private function previousKeys(): array
    {
        /** @var mixed $keys */
        $keys = config('app.previous_keys', []);
        if (! is_array($keys)) {
            return [];
        }

        $result = [];
        foreach ($keys as $key) {
            if (is_string($key) && $key !== '') {
                $result[] = $key;
            }
        }

        return $result;
    }

    /**
     * Generate a fresh Base62 salt and salted password hash pair atomically.
     *
     * @return array{password: string, password_salt: string}
     */
    public function generateCredentials(string $plainPassword): array
    {
        $salt = $this->generateBase62Salt();
        $preHash = $this->computePreHash($plainPassword, $salt, $this->activeKey());

        return [
            'password' => Hash::make($preHash),
            'password_salt' => $salt,
        ];
    }

    /**
     * Atomically assign a freshly generated password hash and Base62 salt onto a user model.
     */
    public function applyPassword(User $user, string $plainPassword): void
    {
        $credentials = $this->generateCredentials($plainPassword);
        $user->password = $credentials['password'];
        $user->password_salt = $credentials['password_salt'];
    }

    /**
     * Verify a plaintext password against the user's stored salt and active/previous keys,
     * transparently upgrading and rotating the salt and hash when needed.
     */
    public function verifyAndUpgradePassword(User $user, string $plainPassword): bool
    {
        if ($user->password_salt === '' || $user->password === '') {
            return false;
        }

        $activePreHash = $this->computePreHash($plainPassword, $user->password_salt, $this->activeKey());

        if (Hash::check($activePreHash, $user->password)) {
            if (Hash::needsRehash($user->password)) {
                $this->applyPassword($user, $plainPassword);
                $user->save();
            }

            return true;
        }

        foreach ($this->previousKeys() as $previousKey) {
            $previousPreHash = $this->computePreHash($plainPassword, $user->password_salt, $previousKey);

            if (Hash::check($previousPreHash, $user->password)) {
                $this->applyPassword($user, $plainPassword);
                $user->save();

                return true;
            }
        }

        return false;
    }

    /**
     * Register a new tenant user and provision default quotas and permissions.
     *
     * @return array{user: User, message: string}
     */
    public function register(RegisterDTO $dto): array
    {
        if (! SystemSetting::isPublicRegistrationOpen()) {
            $msg = __('messages.auth.registration_disabled');
            abort(403, is_string($msg) ? $msg : 'Public registration is disabled.');
        }

        $requiresVerification = SystemSetting::isRegistrationVerificationEnabled();

        return DB::transaction(function () use ($dto, $requiresVerification): array {
            /** @var User $user */
            $user = User::create([
                'name' => $dto->name,
                'email' => $dto->email,
                ...$this->generateCredentials($dto->password),
                'status' => $requiresVerification ? Pending::class : Active::class,
            ]);

            /** @var Role|null $customerRole */
            $customerRole = Role::where('name', 'customer')->first();
            if ($customerRole !== null) {
                $user->assignRole($customerRole);
            }

            $defaultGroup = QuotaGroup::getDefaultGroup();
            if ($defaultGroup !== null) {
                $user->quota_group_id = $defaultGroup->id;
                $user->save();
            }

            UserQuota::create(array_merge(
                [
                    'user_id' => $user->id,
                    'quota_group_id' => $defaultGroup?->id,
                ],
                SystemSetting::getDefaultQuota()
            ));

            $this->logger()->record(new AuditEntry(
                action: AuditAction::AuthRegister,
                outcome: AuditOutcome::Success,
                subject: $user,
                tenantUserId: $user->id,
                visibility: 'tenant',
                pii: [
                    'name' => $user->name,
                    'email' => $user->email,
                ],
            ));

            if ($requiresVerification) {
                // Queue asynchronous email verification notification
                $user->sendEmailVerificationNotification();

                return [
                    'user' => $user,
                    'message' => (string) __('messages.auth.verification_email_sent'),
                ];
            }

            $successMessage = __('messages.auth.registration_success');

            return [
                'user' => $user,
                'message' => is_string($successMessage) ? $successMessage : 'Registration successful! Your account is now active.',
            ];
        });
    }

    /**
     * Authenticate an existing user.
     *
     * @throws ValidationException
     */
    public function login(LoginDTO $dto): User
    {
        $attemptedEmail = strtolower(trim($dto->email));

        /** @var User|null $user */
        $user = User::where('email', $attemptedEmail)->first();

        if ($user === null || ! $this->verifyAndUpgradePassword($user, $dto->password)) {
            $this->logger()->recordIndependent(new AuditEntry(
                action: AuditAction::AuthLoginFailed,
                outcome: AuditOutcome::Failed,
                subject: $user,
                tenantUserId: $user?->id,
                visibility: $user !== null ? 'tenant' : 'admin',
                pii: [
                    'attempted_email' => $attemptedEmail,
                ],
                actorId: null,
            ));

            throw ValidationException::withMessages([
                'email' => [__('messages.auth.invalid_credentials')],
            ]);
        }

        if (! $user->status->equals(Active::class)) {
            $this->logger()->recordIndependent(new AuditEntry(
                action: AuditAction::AuthLoginFailed,
                outcome: AuditOutcome::Failed,
                subject: $user,
                tenantUserId: $user->id,
                visibility: 'tenant',
                pii: [
                    'attempted_email' => $attemptedEmail,
                ],
                actorId: null,
            ));

            throw ValidationException::withMessages([
                'email' => [__($user->status->inactiveMessageKey())],
            ]);
        }

        $this->logger()->record(new AuditEntry(
            action: AuditAction::AuthLoginSuccess,
            outcome: AuditOutcome::Success,
            subject: $user,
            tenantUserId: $user->id,
            visibility: 'tenant',
            context: [
                'two_factor' => false,
            ],
            pii: [
                'email' => $user->email,
            ],
        ));

        return $user;
    }

    /**
     * Update user profile attributes and verify credential change requests.
     *
     * @throws ValidationException
     */
    public function updateProfile(User $user, UpdateProfileDTO $dto): User
    {
        $oldEmail = $user->email;
        $emailChanged = strcasecmp($user->email, $dto->email) !== 0;
        $passwordChanged = $dto->password !== null && $dto->password !== '';

        $auditContext = app(AuditContext::class);
        $isImpersonated = $auditContext->getImpersonatorId() !== null;

        if ($isImpersonated) {
            if ($passwordChanged) {
                $this->logger()->recordIndependent(new AuditEntry(
                    action: AuditAction::AuthPasswordChanged,
                    outcome: AuditOutcome::Denied,
                    subject: $user,
                    tenantUserId: $user->id,
                    impersonatorId: $auditContext->getImpersonatorId(),
                    visibility: 'tenant',
                    context: [
                        'reason' => 'forbidden_while_impersonating',
                    ],
                ));

                abort(403, 'Changing password is forbidden while impersonating.');
            }

            if ($emailChanged) {
                $this->logger()->recordIndependent(new AuditEntry(
                    action: AuditAction::AuthEmailChanged,
                    outcome: AuditOutcome::Denied,
                    subject: $user,
                    tenantUserId: $user->id,
                    impersonatorId: $auditContext->getImpersonatorId(),
                    visibility: 'tenant',
                    context: [
                        'reason' => 'forbidden_while_impersonating',
                    ],
                ));

                abort(403, 'Changing email is forbidden while impersonating.');
            }
        }

        $twoFactorVerified = false;
        $twoFactorMethod = null;

        if ($emailChanged || $passwordChanged) {
            if ($dto->currentPassword === null || $dto->currentPassword === '' || ! $this->verifyAndUpgradePassword($user, $dto->currentPassword)) {
                throw ValidationException::withMessages([
                    'current_password' => [__('messages.auth.current_password_invalid')],
                ]);
            }

            $activeMethod = $user->activeTwoFactorMethod()->first();
            if ($activeMethod !== null) {
                $assertion = new TwoFactorAssertionDTO(
                    code: $dto->twoFactorCode,
                    recoveryCode: $dto->recoveryCode,
                );
                $verification = app(VerifySecondFactorAction::class)->handle(
                    user: $user,
                    method: $activeMethod->method,
                    assertion: $assertion,
                    context: new TwoFactorChallengeContext(EmailCodePurpose::SensitiveAction, TwoFactorMethodStatus::Active),
                    allowRecoveryCode: true,
                    failureActorId: $user->id,
                );

                if (! $verification['verified']) {
                    $field = $assertion->usesRecoveryCode() ? 'recovery_code' : 'two_factor_code';

                    throw ValidationException::withMessages([
                        $field => [__($field === 'recovery_code' ? 'messages.two_factor.invalid_recovery_code' : 'messages.two_factor.invalid_code')],
                    ]);
                }

                $twoFactorVerified = true;
                $twoFactorMethod = $activeMethod->method->value;
            }
        }

        return DB::transaction(function () use ($user, $dto, $oldEmail, $emailChanged, $passwordChanged, $twoFactorVerified, $twoFactorMethod): User {
            if ($passwordChanged) {
                $this->applyPassword($user, (string) $dto->password);

                $passwordContext = $twoFactorVerified
                    ? ['two_factor_verified' => true, 'method' => $twoFactorMethod]
                    : [];

                $this->logger()->record(new AuditEntry(
                    action: AuditAction::AuthPasswordChanged,
                    outcome: AuditOutcome::Success,
                    subject: $user,
                    tenantUserId: $user->id,
                    visibility: 'tenant',
                    context: $passwordContext,
                    pii: [
                        'email' => $user->email,
                    ],
                ));

                $this->logger()->record(new AuditEntry(
                    action: AuditAction::AuthTokensRevoked,
                    outcome: AuditOutcome::Success,
                    subject: $user,
                    tenantUserId: $user->id,
                    visibility: 'tenant',
                    context: [
                        'reason' => 'password',
                    ],
                ));
            }

            $user->name = $dto->name;

            if ($emailChanged) {
                $user->email = $dto->email;
                $user->email_verified_at = null;
                app(EmailCodeDriver::class)->invalidateAll($user);

                if (SystemSetting::isRegistrationVerificationEnabled() && ! $user->status->equals(Pending::class)) {
                    $user->status->transitionTo(Pending::class);
                } else {
                    $user->save();
                }

                $emailContext = $twoFactorVerified
                    ? ['two_factor_verified' => true, 'method' => $twoFactorMethod]
                    : ['two_factor_verified' => false, 'method' => null];

                $this->logger()->record(new AuditEntry(
                    action: AuditAction::AuthEmailChanged,
                    outcome: AuditOutcome::Success,
                    subject: $user,
                    tenantUserId: $user->id,
                    visibility: 'tenant',
                    context: $emailContext,
                    pii: [
                        'old_email' => $oldEmail,
                        'new_email' => $user->email,
                    ],
                ));

                // Send verification notification to the updated email address
                $user->sendEmailVerificationNotification();
            } else {
                $user->save();
            }

            return $user->fresh(['roles', 'quota']) ?? $user;
        });
    }

    /**
     * Atomically reset a user's password, rotate remember token, revoke API tokens, and record audit logs.
     */
    public function resetPassword(User $user, string $plainPassword): void
    {
        DB::transaction(function () use ($user, $plainPassword): void {
            $this->applyPassword($user, $plainPassword);
            $user->setRememberToken(Str::random(60));
            $user->save();
            $user->bumpSessionVersion();
            $user->tokens()->delete();
            $this->recordPasswordReset($user);
        });
    }

    /**
     * Record password change when reset token is consumed.
     */
    public function recordPasswordReset(User $user): void
    {
        $this->logger()->record(new AuditEntry(
            action: AuditAction::AuthPasswordChanged,
            outcome: AuditOutcome::Success,
            subject: $user,
            tenantUserId: $user->id,
            visibility: 'tenant',
            pii: [
                'email' => $user->email,
            ],
        ));

        $this->logger()->record(new AuditEntry(
            action: AuditAction::AuthTokensRevoked,
            outcome: AuditOutcome::Success,
            subject: $user,
            tenantUserId: $user->id,
            visibility: 'tenant',
            context: [
                'reason' => 'password',
            ],
        ));
    }

    /**
     * Record user logout in the audit log.
     */
    public function logout(User $user): void
    {
        $this->logger()->record(new AuditEntry(
            action: AuditAction::AuthLogout,
            outcome: AuditOutcome::Success,
            subject: $user,
            tenantUserId: $user->id,
            visibility: 'tenant',
            pii: [
                'email' => $user->email,
            ],
        ));
    }
}
