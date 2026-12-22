<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Actions\TwoFactor\CompleteTwoFactorLoginAction;
use App\Actions\TwoFactor\ResendTwoFactorLoginEmailAction;
use App\Enums\TwoFactor\EmailCodePurpose;
use App\Http\Controllers\Controller;
use App\Http\Requests\TwoFactor\VerifyLoginTwoFactorRequest;
use App\Http\Resources\UserResource;
use App\Models\User;
use App\Services\TwoFactor\Drivers\EmailCodeDriver;
use App\Services\TwoFactor\PendingLoginChallengeStore;
use App\Support\Cast;
use Dedoc\Scramble\Attributes\Response;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Spatie\RouteAttributes\Attributes\Post;
use Spatie\RouteAttributes\Attributes\Prefix;

/**
 * Controller handling unauthenticated pending-state login 2FA challenges.
 *
 * Mounted under /api/v1/login/two-factor to inherit Nginx edge rate limiting on /api/v1/(login|register).
 */
#[Prefix('login/two-factor')]
final class TwoFactorChallengeController extends Controller
{
    public function __construct(
        private readonly PendingLoginChallengeStore $challengeStore,
        private readonly CompleteTwoFactorLoginAction $completeLoginAction,
        private readonly ResendTwoFactorLoginEmailAction $resendEmailAction,
        private readonly EmailCodeDriver $emailCodeDriver,
    ) {}

    /**
     * Verify a second-factor code or recovery code to complete login.
     */
    #[Post('', name: 'auth.login.two_factor.verify', middleware: ['throttle:two-factor-verify'])]
    #[Response(status: 401, description: 'Two-factor challenge missing or expired.')]
    #[Response(status: 422, description: 'Invalid code or recovery code.')]
    #[Response(status: 429, description: 'Too many verification attempts.')]
    public function verify(VerifyLoginTwoFactorRequest $request): JsonResponse
    {
        if (! $request->hasSession()) {
            abort(403, 'This endpoint is available to the browser session only.');
        }

        $challengeId = Cast::stringOrNull($request->session()->get(PendingLoginChallengeStore::SESSION_KEY));
        if ($challengeId === null || $challengeId === '') {
            return $this->expiredChallengeResponse($request);
        }

        $result = $this->completeLoginAction->handle($request->toDTO($challengeId));
        if ($result === null) {
            return $this->expiredChallengeResponse($request);
        }

        $user = $result['user'];
        $request->session()->forget(PendingLoginChallengeStore::SESSION_KEY);
        Auth::guard('web')->login($user);
        $request->session()->regenerate();
        $request->session()->put([
            'login_at' => Carbon::now()->getTimestamp(),
            'session_version' => max(1, $user->session_version),
        ]);

        return response()->json([
            'two_factor_required' => false,
            'user' => new UserResource($user),
            'recovery_codes_remaining' => $result['recovery_codes_remaining'],
        ]);
    }

    /**
     * Resend the 6-digit email verification code for a pending login challenge.
     */
    #[Post('resend', name: 'auth.login.two_factor.resend', middleware: ['throttle:two-factor-email-send'])]
    #[Response(status: 401, description: 'Two-factor challenge missing or expired.')]
    #[Response(status: 429, description: 'Resend cooldown or rate limit exceeded.')]
    #[Response(status: 503, description: 'Email delivery failed.')]
    public function resend(Request $request): JsonResponse
    {
        if (! $request->hasSession()) {
            abort(403, 'This endpoint is available to the browser session only.');
        }

        $challengeId = Cast::stringOrNull($request->session()->get(PendingLoginChallengeStore::SESSION_KEY));
        if ($challengeId === null || $challengeId === '') {
            return $this->expiredChallengeResponse($request);
        }

        $result = $this->resendEmailAction->handle($challengeId);

        if ($result['status'] === 'expired') {
            return $this->expiredChallengeResponse($request);
        }

        if ($result['status'] === 'cooldown') {
            return response()->json([
                'message' => __('messages.two_factor.resend_cooldown', ['seconds' => $result['retry_after']]),
                'code' => 'two_factor_resend_cooldown',
                'retry_after' => $result['retry_after'],
            ], 429, ['Retry-After' => (string) $result['retry_after']]);
        }

        if ($result['status'] === 'mail_failed') {
            return response()->json([
                'message' => __('messages.two_factor.email_send_failed'),
                'code' => 'two_factor_email_send_failed',
                'two_factor_required' => true,
                'method' => 'email',
                'recovery_code_allowed' => true,
                'masked_email' => $result['masked_email'],
                'expires_at' => $result['expires_at'],
            ], 503);
        }

        $meta = $result['metadata'];
        if ($meta === null) {
            return $this->expiredChallengeResponse($request);
        }

        return response()->json([
            'masked_email' => $meta->maskedEmail,
            'expires_at' => $meta->expiresAt,
            'resend_available_at' => $meta->resendAvailableAt,
        ]);
    }

    /**
     * Cancel the pending login 2FA challenge and clear its session reference.
     */
    #[Post('cancel', name: 'auth.login.two_factor.cancel')]
    public function cancel(Request $request): JsonResponse
    {
        if ($request->hasSession()) {
            $challengeId = Cast::stringOrNull($request->session()->pull(PendingLoginChallengeStore::SESSION_KEY));
            $challenge = $this->challengeStore->get($challengeId);
            if ($challenge !== null) {
                $user = User::query()->find($challenge['user_id']);
                if ($user !== null) {
                    $this->emailCodeDriver->invalidateAll($user, EmailCodePurpose::Login);
                }
            }
            $this->challengeStore->delete($challengeId);
        }

        return response()->json([
            'message' => __('messages.two_factor.challenge_cancelled'),
        ]);
    }

    private function expiredChallengeResponse(Request $request): JsonResponse
    {
        $request->session()->forget(PendingLoginChallengeStore::SESSION_KEY);

        return response()->json([
            'message' => __('messages.two_factor.challenge_expired'),
            'code' => 'two_factor_challenge_expired',
        ], 401);
    }
}
