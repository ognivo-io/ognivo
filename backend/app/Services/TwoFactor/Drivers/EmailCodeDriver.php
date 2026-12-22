<?php

declare(strict_types=1);

namespace App\Services\TwoFactor\Drivers;

use App\DTO\TwoFactor\TwoFactorAssertionDTO;
use App\Enums\TwoFactor\EmailCodePurpose;
use App\Enums\TwoFactor\TwoFactorMethod;
use App\Exceptions\TwoFactorMailDeliveryException;
use App\Mail\TwoFactorCodeMail;
use App\Models\SystemSetting;
use App\Models\TwoFactorEmailCode;
use App\Models\User;
use App\Models\UserTwoFactorMethod;
use App\Services\SystemOverviewService;
use App\Services\TwoFactor\Contracts\TwoFactorMethodDriverInterface;
use App\Services\TwoFactor\SmtpAvailabilityChecker;
use App\Support\Cast;
use App\ValueObjects\TwoFactor\TwoFactorChallengeContext;
use App\ValueObjects\TwoFactor\TwoFactorChallengeMetadata;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Override;
use SensitiveParameter;
use Throwable;

/**
 * Single-use 6-digit email verification code driver delivered synchronously via SMTP.
 *
 * Never queues plaintext codes and never falls back to the `log` mailer.
 */
final class EmailCodeDriver implements TwoFactorMethodDriverInterface
{
    public function __construct(
        private readonly SmtpAvailabilityChecker $smtpChecker,
        private readonly SystemOverviewService $systemOverviewService,
    ) {}

    #[Override]
    public function method(): TwoFactorMethod
    {
        return TwoFactorMethod::Email;
    }

    #[Override]
    public function isAvailableForSetup(User $user): bool
    {
        return $this->smtpChecker->isConfigured();
    }

    /**
     * Issue a new hashed 6-digit code and deliver it synchronously over SMTP.
     *
     * @throws TwoFactorMailDeliveryException
     */
    #[Override]
    public function prepareChallenge(User $user, TwoFactorChallengeContext $context): TwoFactorChallengeMetadata
    {
        $targetEmail = $context->targetEmail ?? $user->email;

        if (! $this->smtpChecker->isConfigured()) {
            throw TwoFactorMailDeliveryException::smtpNotConfigured();
        }

        $ttlSeconds = max(60, Cast::int(config('two_factor.email_code_ttl_seconds', 600), 600));
        $cooldownSeconds = max(1, Cast::int(config('two_factor.email_resend_cooldown_seconds', 60), 60));
        $now = Carbon::now();
        $expiresAt = $now->copy()->addSeconds($ttlSeconds);
        $resendAvailableAt = $now->copy()->addSeconds($cooldownSeconds);

        $plainCode = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $salt = bin2hex(random_bytes(32));
        $hash = $this->hashCode($salt, $plainCode);

        $codeRecord = DB::transaction(function () use ($user, $context, $targetEmail, $hash, $salt, $now, $expiresAt): TwoFactorEmailCode {
            $priorCodes = TwoFactorEmailCode::query()
                ->where('user_id', $user->id)
                ->where('purpose', $context->purpose->value)
                ->whereNull('consumed_at')
                ->whereNull('invalidated_at')
                ->lockForUpdate()
                ->get();

            $carriedAttempts = 0;
            foreach ($priorCodes as $prior) {
                $carriedAttempts = max($carriedAttempts, $prior->attempts);
                $prior->invalidated_at = $now;
                $prior->save();
            }

            return TwoFactorEmailCode::create([
                'user_id' => $user->id,
                'purpose' => $context->purpose,
                'target_email' => strtolower(trim($targetEmail)),
                'code_hash' => $hash,
                'code_salt' => $salt,
                'attempts' => $carriedAttempts,
                'expires_at' => $expiresAt,
                'created_at' => $now,
            ]);
        });

        $this->sendSynchronously($targetEmail, $plainCode, $context->purpose, (int) ceil($ttlSeconds / 60), $codeRecord);

        return new TwoFactorChallengeMetadata(
            method: TwoFactorMethod::Email,
            maskedEmail: self::maskEmail($targetEmail),
            expiresAt: $expiresAt->toISOString(),
            resendAvailableAt: $resendAvailableAt->toISOString(),
        );
    }

    /**
     * Seconds remaining before another email code can be requested for the given purpose.
     */
    public function resendCooldownRemainingSeconds(User $user, EmailCodePurpose $purpose): int
    {
        $cooldownSeconds = max(1, Cast::int(config('two_factor.email_resend_cooldown_seconds', 60), 60));

        $latest = TwoFactorEmailCode::query()
            ->where('user_id', $user->id)
            ->where('purpose', $purpose->value)
            ->orderByDesc('id')
            ->first();

        if ($latest === null || $latest->created_at === null) {
            return 0;
        }

        $elapsed = (int) $latest->created_at->diffInSeconds(Carbon::now());

        return max(0, $cooldownSeconds - $elapsed);
    }

    /**
     * Invalidate all unused email codes for a user (e.g., on email change, disable, or reset).
     */
    public function invalidateAll(User $user, ?EmailCodePurpose $purpose = null): void
    {
        TwoFactorEmailCode::query()
            ->where('user_id', $user->id)
            ->whereNull('consumed_at')
            ->whereNull('invalidated_at')
            ->when($purpose !== null, static function (Builder $q) use ($purpose): void {
                if ($purpose !== null) {
                    $q->where('purpose', $purpose->value);
                }
            })
            ->update(['invalidated_at' => Carbon::now()]);
    }

    #[Override]
    public function verifyAssertion(User $user, TwoFactorAssertionDTO $assertion, TwoFactorChallengeContext $context): bool
    {
        $code = $this->normalizeCode($assertion->code);
        if ($code === null) {
            return false;
        }

        $expectedEmail = strtolower(trim($context->targetEmail ?? $user->email));
        $maxAttempts = max(1, Cast::int(config('two_factor.email_max_attempts', 5), 5));

        return (bool) DB::transaction(function () use ($user, $context, $code, $expectedEmail, $maxAttempts): bool {
            $record = TwoFactorEmailCode::query()
                ->where('user_id', $user->id)
                ->where('purpose', $context->purpose->value)
                ->whereNull('consumed_at')
                ->whereNull('invalidated_at')
                ->orderByDesc('id')
                ->lockForUpdate()
                ->first();

            if ($record === null) {
                return false;
            }

            if ($record->expires_at->isPast() || $record->target_email !== $expectedEmail || $record->attempts >= $maxAttempts) {
                $record->invalidated_at = Carbon::now();
                $record->save();

                return false;
            }

            $computed = $this->hashCode($record->code_salt, $code);
            if (! hash_equals($record->code_hash, $computed)) {
                $record->attempts++;
                if ($record->attempts >= $maxAttempts) {
                    $record->invalidated_at = Carbon::now();
                }
                $record->save();

                return false;
            }

            $record->consumed_at = Carbon::now();
            $record->save();

            UserTwoFactorMethod::query()
                ->where('user_id', $user->id)
                ->where('method', TwoFactorMethod::Email->value)
                ->update(['last_used_at' => Carbon::now()]);

            return true;
        });
    }

    public static function maskEmail(string $email): string
    {
        $parts = explode('@', $email, 2);
        if (count($parts) !== 2) {
            return '***';
        }

        [$local, $domain] = $parts;
        $localLen = strlen($local);
        $visible = $localLen <= 2 ? substr($local, 0, 1) : substr($local, 0, 2);

        return $visible.'***@'.$domain;
    }

    private function sendSynchronously(
        string $targetEmail,
        #[SensitiveParameter]
        string $plainCode,
        EmailCodePurpose $purpose,
        int $expiresInMinutes,
        TwoFactorEmailCode $codeRecord,
    ): void {
        $smtp = SystemSetting::getSmtpSettings();
        if (trim((string) $smtp['host']) !== '') {
            $this->systemOverviewService->applyMailConfig($smtp);
        }

        $timeout = max(1, Cast::int(config('two_factor.smtp_timeout_seconds', 10), 10));
        config(['mail.mailers.smtp.timeout' => $timeout]);

        try {
            Mail::mailer('smtp')
                ->to($targetEmail)
                ->send(new TwoFactorCodeMail($plainCode, $purpose, $expiresInMinutes));
        } catch (Throwable $e) {
            $codeRecord->invalidated_at = Carbon::now();
            $codeRecord->save();

            throw TwoFactorMailDeliveryException::transportError($e);
        }
    }

    private function hashCode(string $salt, #[SensitiveParameter] string $code): string
    {
        return hash('sha256', $salt.':'.$code);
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
