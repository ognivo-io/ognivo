<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Actions\TwoFactor\ConfirmEmailTwoFactorSetupAction;
use App\Actions\TwoFactor\ConfirmTotpSetupAction;
use App\Actions\TwoFactor\ConfirmTwoFactorSwitchAction;
use App\Actions\TwoFactor\DisableTwoFactorAction;
use App\Actions\TwoFactor\RegenerateRecoveryCodesAction;
use App\Actions\TwoFactor\RequestSensitiveActionEmailCodeAction;
use App\Actions\TwoFactor\StartEmailTwoFactorSetupAction;
use App\Actions\TwoFactor\StartTotpSetupAction;
use App\Actions\TwoFactor\StartTwoFactorSwitchAction;
use App\Audit\AuditContext;
use App\Enums\TwoFactor\EmailCodePurpose;
use App\Enums\TwoFactor\TwoFactorMethod;
use App\Exceptions\TwoFactorMailDeliveryException;
use App\Http\Controllers\Controller;
use App\Http\Requests\TwoFactor\ConfirmTwoFactorSetupRequest;
use App\Http\Requests\TwoFactor\DisableTwoFactorRequest;
use App\Http\Requests\TwoFactor\RegenerateRecoveryCodesRequest;
use App\Http\Requests\TwoFactor\StartTwoFactorSetupRequest;
use App\Http\Requests\TwoFactor\StartTwoFactorSwitchRequest;
use App\Models\User;
use App\Queries\TwoFactor\GetUserTwoFactorStatusQuery;
use App\Services\TwoFactor\Drivers\EmailCodeDriver;
use App\Services\TwoFactor\TwoFactorAuditRecorder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Spatie\RouteAttributes\Attributes\Delete;
use Spatie\RouteAttributes\Attributes\Get;
use Spatie\RouteAttributes\Attributes\Middleware;
use Spatie\RouteAttributes\Attributes\Post;
use Spatie\RouteAttributes\Attributes\Prefix;

/**
 * Self-service 2FA management controller for the authenticated user.
 *
 * Strictly blocked during impersonation (both via ForbidImpersonationActions and defense-in-depth).
 * Never attaches idempotency middleware and sets Cache-Control: no-store on secret-bearing responses.
 */
#[Prefix('me/two-factor')]
#[Middleware(['auth:sanctum', 'active'])]
final class TwoFactorController extends Controller
{
    public function __construct(
        private readonly AuditContext $auditContext,
        private readonly TwoFactorAuditRecorder $auditRecorder,
    ) {}

    /**
     * Get the authenticated user's 2FA status and available methods.
     */
    #[Get('', name: 'me.two_factor.status')]
    public function status(Request $request, GetUserTwoFactorStatusQuery $query): JsonResponse
    {
        $user = $this->guardNotImpersonating($request, 'status');

        return response()->json($query->handle($user));
    }

    /**
     * Start TOTP authenticator setup and return local SVG QR code and manual key once.
     */
    #[Post('totp/setup', name: 'me.two_factor.totp.setup')]
    public function setupTotp(StartTwoFactorSetupRequest $request, StartTotpSetupAction $action): JsonResponse
    {
        $user = $this->guardNotImpersonating($request, 'totp.setup');
        $setup = $action->handle($user, $request->toDTO());

        return $this->noStoreJson([
            'manual_key' => $setup->manualKey,
            'otpauth_uri' => $setup->otpauthUri,
            'qr_svg_data_uri' => $setup->qrSvgDataUri,
        ]);
    }

    /**
     * Confirm TOTP setup, enable 2FA, and return one-time recovery codes.
     */
    #[Post('totp/confirm', name: 'me.two_factor.totp.confirm', middleware: ['throttle:two-factor-verify'])]
    public function confirmTotp(ConfirmTwoFactorSetupRequest $request, ConfirmTotpSetupAction $action): JsonResponse
    {
        $user = $this->guardNotImpersonating($request, 'totp.confirm');
        $result = $action->handle($user, $request->toDTO());
        $this->updateSessionVersion($request, $result['session_version']);

        return $this->noStoreJson([
            'enabled' => true,
            'method' => TwoFactorMethod::Totp->value,
            'recovery_codes' => $result['recovery_codes']->codes,
            'recovery_codes_remaining' => $result['recovery_codes']->count(),
        ]);
    }

    /**
     * Start Email 2FA setup and send a single-use verification code synchronously via SMTP.
     */
    #[Post('email/setup', name: 'me.two_factor.email.setup', middleware: ['throttle:two-factor-email-send'])]
    public function setupEmail(StartTwoFactorSetupRequest $request, StartEmailTwoFactorSetupAction $action): JsonResponse
    {
        $user = $this->guardNotImpersonating($request, 'email.setup');

        try {
            $meta = $action->handle($user, $request->toDTO());
        } catch (TwoFactorMailDeliveryException $e) {
            return $this->mailFailureResponse($e);
        }

        return response()->json([
            'method' => $meta->method->value,
            'masked_email' => $meta->maskedEmail,
            'expires_at' => $meta->expiresAt,
            'resend_available_at' => $meta->resendAvailableAt,
        ]);
    }

    /**
     * Resend the Email 2FA setup verification code while setup is pending.
     */
    #[Post('email/resend', name: 'me.two_factor.email.resend', middleware: ['throttle:two-factor-email-send'])]
    public function resendEmailSetup(Request $request, RequestSensitiveActionEmailCodeAction $action): JsonResponse
    {
        $user = $this->guardNotImpersonating($request, 'email.resend');

        return $this->handleEmailCodeSend($user, $action, EmailCodePurpose::Setup);
    }

    /**
     * Confirm Email 2FA setup, enable 2FA, and return one-time recovery codes.
     */
    #[Post('email/confirm', name: 'me.two_factor.email.confirm', middleware: ['throttle:two-factor-verify'])]
    public function confirmEmail(ConfirmTwoFactorSetupRequest $request, ConfirmEmailTwoFactorSetupAction $action): JsonResponse
    {
        $user = $this->guardNotImpersonating($request, 'email.confirm');
        $result = $action->handle($user, $request->toDTO());
        $this->updateSessionVersion($request, $result['session_version']);

        return $this->noStoreJson([
            'enabled' => true,
            'method' => TwoFactorMethod::Email->value,
            'recovery_codes' => $result['recovery_codes']->codes,
            'recovery_codes_remaining' => $result['recovery_codes']->count(),
        ]);
    }

    /**
     * Send a sensitive-action email code to the user's current email address.
     */
    #[Post('challenge/email', name: 'me.two_factor.challenge.email', middleware: ['throttle:two-factor-email-send'])]
    public function requestSensitiveEmailCode(Request $request, RequestSensitiveActionEmailCodeAction $action): JsonResponse
    {
        $user = $this->guardNotImpersonating($request, 'challenge.email');

        return $this->handleEmailCodeSend($user, $action, EmailCodePurpose::SensitiveAction);
    }

    /**
     * Disable 2FA after verifying current password and active second factor (or recovery code).
     */
    #[Post('disable', name: 'me.two_factor.disable', middleware: ['throttle:two-factor-verify'])]
    public function disable(DisableTwoFactorRequest $request, DisableTwoFactorAction $action): JsonResponse
    {
        $user = $this->guardNotImpersonating($request, 'disable');
        $newVersion = $action->handle($user, $request->toDTO());
        $this->updateSessionVersion($request, $newVersion);

        return response()->json([
            'enabled' => false,
            'method' => null,
            'recovery_codes_remaining' => 0,
        ]);
    }

    /**
     * Step 1 of switching between TOTP and Email 2FA.
     */
    #[Post('switch/start', name: 'me.two_factor.switch.start', middleware: ['throttle:two-factor-verify'])]
    public function startSwitch(StartTwoFactorSwitchRequest $request, StartTwoFactorSwitchAction $action): JsonResponse
    {
        $user = $this->guardNotImpersonating($request, 'switch.start');

        try {
            $result = $action->handle($user, $request->toDTO());
        } catch (TwoFactorMailDeliveryException $e) {
            return $this->mailFailureResponse($e);
        }

        if ($result['totp'] !== null) {
            return $this->noStoreJson([
                'target_method' => $result['target_method']->value,
                'manual_key' => $result['totp']->manualKey,
                'otpauth_uri' => $result['totp']->otpauthUri,
                'qr_svg_data_uri' => $result['totp']->qrSvgDataUri,
            ]);
        }

        $email = $result['email'];

        return response()->json([
            'target_method' => $result['target_method']->value,
            'masked_email' => $email?->maskedEmail,
            'expires_at' => $email?->expiresAt,
            'resend_available_at' => $email?->resendAvailableAt,
        ]);
    }

    /**
     * Step 2 of switching between TOTP and Email 2FA (preserves existing recovery codes).
     */
    #[Post('switch/confirm', name: 'me.two_factor.switch.confirm', middleware: ['throttle:two-factor-verify'])]
    public function confirmSwitch(ConfirmTwoFactorSetupRequest $request, ConfirmTwoFactorSwitchAction $action): JsonResponse
    {
        $user = $this->guardNotImpersonating($request, 'switch.confirm');
        $result = $action->handle($user, $request->toDTO());
        $this->updateSessionVersion($request, $result['session_version']);

        return response()->json([
            'enabled' => true,
            'method' => $result['method']->value,
        ]);
    }

    /**
     * Cancel any unconfirmed pending 2FA setup or switch.
     */
    #[Delete('pending', name: 'me.two_factor.pending.cancel')]
    public function cancelPending(Request $request, EmailCodeDriver $emailCodeDriver): JsonResponse
    {
        $user = $this->guardNotImpersonating($request, 'pending.cancel');
        $user->pendingTwoFactorMethod()->delete();
        $emailCodeDriver->invalidateAll($user, EmailCodePurpose::Setup);
        Cache::forget(StartTwoFactorSwitchAction::SWITCH_CACHE_PREFIX.$user->id);

        return response()->json([
            'message' => __('messages.two_factor.pending_cancelled'),
        ]);
    }

    /**
     * Regenerate the user's single-use recovery code batch and return the new codes once.
     */
    #[Post('recovery-codes/regenerate', name: 'me.two_factor.recovery_codes.regenerate', middleware: ['throttle:two-factor-verify'])]
    public function regenerateRecoveryCodes(RegenerateRecoveryCodesRequest $request, RegenerateRecoveryCodesAction $action): JsonResponse
    {
        $user = $this->guardNotImpersonating($request, 'recovery_codes.regenerate');
        $batch = $action->handle($user, $request->toDTO());

        return $this->noStoreJson([
            'recovery_codes' => $batch->codes,
            'recovery_codes_remaining' => $batch->count(),
        ]);
    }

    private function guardNotImpersonating(Request $request, string $action): User
    {
        /** @var User $user */
        $user = $request->user();
        $impersonatorId = $this->auditContext->getImpersonatorId()
            ?? $this->auditContext->impersonatorIdFromRequest($request);

        if ($impersonatorId !== null) {
            $this->auditRecorder->deniedWhileImpersonating($user, $action);
            abort(403, 'Two-factor authentication cannot be viewed or modified while impersonating.');
        }

        return $user;
    }

    private function updateSessionVersion(Request $request, int $version): void
    {
        if ($request->hasSession()) {
            $request->session()->put('session_version', max(1, $version));
        }
    }

    private function handleEmailCodeSend(User $user, RequestSensitiveActionEmailCodeAction $action, EmailCodePurpose $purpose): JsonResponse
    {
        try {
            $result = $action->handle($user, $purpose);
        } catch (TwoFactorMailDeliveryException $e) {
            return $this->mailFailureResponse($e);
        }

        if ($result['status'] === 'cooldown') {
            return response()->json([
                'message' => __('messages.two_factor.resend_cooldown', ['seconds' => $result['retry_after']]),
                'code' => 'two_factor_resend_cooldown',
                'retry_after' => $result['retry_after'],
            ], 429, ['Retry-After' => (string) $result['retry_after']]);
        }

        $meta = $result['metadata'];
        if ($meta === null) {
            return response()->json(['message' => __('messages.two_factor.email_send_failed')], 503);
        }

        return response()->json([
            'masked_email' => $meta->maskedEmail,
            'expires_at' => $meta->expiresAt,
            'resend_available_at' => $meta->resendAvailableAt,
        ]);
    }

    private function mailFailureResponse(TwoFactorMailDeliveryException $e): JsonResponse
    {
        $status = $e->reason === 'smtp_not_configured' ? 422 : 503;

        return response()->json([
            'message' => $e->getMessage(),
            'code' => $e->reason === 'smtp_not_configured' ? 'smtp_not_configured' : 'two_factor_email_send_failed',
        ], $status);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function noStoreJson(array $data): JsonResponse
    {
        return response()->json($data, 200, [
            'Cache-Control' => 'no-store, no-cache, must-revalidate',
            'Pragma' => 'no-cache',
        ]);
    }
}
