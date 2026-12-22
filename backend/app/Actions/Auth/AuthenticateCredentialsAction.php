<?php

declare(strict_types=1);

namespace App\Actions\Auth;

use App\Audit\AuditAction;
use App\Audit\AuditEntry;
use App\Audit\AuditLogger;
use App\Audit\AuditOutcome;
use App\DTO\Auth\LoginDTO;
use App\Models\User;
use App\Services\AuthService;
use App\States\User\Active;
use Illuminate\Validation\ValidationException;

/**
 * Verify user credentials and active status without emitting auth.login.success prematurely.
 *
 * Allows 2FA-enabled accounts to defer session creation and auth.login.success until the second factor succeeds.
 */
final class AuthenticateCredentialsAction
{
    public function __construct(
        private readonly AuthService $authService,
        private readonly AuditLogger $auditLogger,
    ) {}

    /**
     * @throws ValidationException
     */
    public function handle(LoginDTO $dto): User
    {
        $attemptedEmail = strtolower(trim($dto->email));

        /** @var User|null $user */
        $user = User::query()
            ->with('activeTwoFactorMethod')
            ->where('email', $attemptedEmail)
            ->first();

        if ($user === null || ! $this->authService->verifyAndUpgradePassword($user, $dto->password)) {
            $this->recordFailedLogin($user, $attemptedEmail);

            throw ValidationException::withMessages([
                'email' => [__('messages.auth.invalid_credentials')],
            ]);
        }

        if (! $user->status->equals(Active::class)) {
            $this->recordFailedLogin($user, $attemptedEmail);

            throw ValidationException::withMessages([
                'email' => [__($user->status->inactiveMessageKey())],
            ]);
        }

        return $user;
    }

    private function recordFailedLogin(?User $user, string $attemptedEmail): void
    {
        $this->auditLogger->recordIndependent(new AuditEntry(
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
    }
}
