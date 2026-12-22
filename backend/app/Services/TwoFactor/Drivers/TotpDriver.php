<?php

declare(strict_types=1);

namespace App\Services\TwoFactor\Drivers;

use App\DTO\TwoFactor\TwoFactorAssertionDTO;
use App\Enums\TwoFactor\TwoFactorMethod;
use App\Enums\TwoFactor\TwoFactorMethodStatus;
use App\Models\User;
use App\Models\UserTwoFactorMethod;
use App\Services\TwoFactor\Contracts\TwoFactorMethodDriverInterface;
use App\Services\TwoFactor\TotpQrRenderer;
use App\Support\Cast;
use App\ValueObjects\TwoFactor\TotpSetupData;
use App\ValueObjects\TwoFactor\TwoFactorChallengeContext;
use App\ValueObjects\TwoFactor\TwoFactorChallengeMetadata;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Override;
use PragmaRX\Google2FA\Google2FA;
use SensitiveParameter;

/**
 * RFC 6238 TOTP second-factor driver backed by pragmarx/google2fa.
 */
final class TotpDriver implements TwoFactorMethodDriverInterface
{
    private const int SECRET_LENGTH = 32;

    public function __construct(
        private readonly Google2FA $google2fa,
        private readonly TotpQrRenderer $qrRenderer,
    ) {}

    #[Override]
    public function method(): TwoFactorMethod
    {
        return TwoFactorMethod::Totp;
    }

    #[Override]
    public function isAvailableForSetup(User $user): bool
    {
        return true;
    }

    #[Override]
    public function prepareChallenge(User $user, TwoFactorChallengeContext $context): TwoFactorChallengeMetadata
    {
        return new TwoFactorChallengeMetadata(
            method: TwoFactorMethod::Totp,
        );
    }

    /**
     * Generate a fresh 160-bit Base32 TOTP secret, otpauth URI, and local SVG data URI QR code.
     */
    public function generateSetupData(User $user): TotpSetupData
    {
        $secret = $this->google2fa->generateSecretKey(self::SECRET_LENGTH);
        $issuer = Cast::string(config('app.name', 'Ognivo'), 'Ognivo');
        $otpauthUri = $this->google2fa->getQRCodeUrl($issuer, $user->email, $secret);
        $qrSvgDataUri = $this->qrRenderer->renderDataUri($otpauthUri);

        return new TotpSetupData(
            secret: $secret,
            manualKey: $secret,
            otpauthUri: $otpauthUri,
            qrSvgDataUri: $qrSvgDataUri,
        );
    }

    #[Override]
    public function verifyAssertion(User $user, TwoFactorAssertionDTO $assertion, TwoFactorChallengeContext $context): bool
    {
        $code = $this->normalizeCode($assertion->code);
        if ($code === null) {
            return false;
        }

        return $this->verifyAndAdvanceTimestamp($user, $code, $context->methodStatus);
    }

    /**
     * Verify a TOTP code against the user's pending or active secret with atomic replay protection.
     */
    public function verifyAndAdvanceTimestamp(
        User $user,
        #[SensitiveParameter]
        string $rawCode,
        TwoFactorMethodStatus $status = TwoFactorMethodStatus::Active,
    ): bool {
        $code = $this->normalizeCode($rawCode);
        if ($code === null) {
            return false;
        }

        $window = max(0, Cast::int(config('two_factor.totp_window', 1), 1));

        return (bool) DB::transaction(function () use ($user, $code, $status, $window): bool {
            $method = UserTwoFactorMethod::query()
                ->where('user_id', $user->id)
                ->where('method', TwoFactorMethod::Totp->value)
                ->where('status', $status->value)
                ->lockForUpdate()
                ->first();

            if ($method === null || $method->secret === null || $method->secret === '') {
                return false;
            }

            $lastTimestamp = $method->last_totp_timestamp ?? 0;
            $verifiedTimestamp = $this->google2fa->verifyKeyNewer(
                $method->secret,
                $code,
                $lastTimestamp,
                $window,
            );

            if (! is_int($verifiedTimestamp)) {
                return false;
            }

            $method->last_totp_timestamp = $verifiedTimestamp;
            $method->last_used_at = Carbon::now();
            $method->save();

            return true;
        });
    }

    private function normalizeCode(#[SensitiveParameter] ?string $rawCode): ?string
    {
        if ($rawCode === null) {
            return null;
        }

        $cleaned = preg_replace('/[\s-]+/', '', $rawCode);
        if (! is_string($cleaned) || preg_match('/^\d{6}$/', $cleaned) !== 1) {
            return null;
        }

        return $cleaned;
    }
}
