<?php

declare(strict_types=1);

namespace App\Services\TwoFactor;

use App\Models\User;
use App\Models\UserTwoFactorRecoveryCode;
use App\Support\Cast;
use App\ValueObjects\TwoFactor\RecoveryCodesBatch;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use SensitiveParameter;

/**
 * Generates, hashes, verifies, and atomically consumes single-use 2FA recovery codes.
 *
 * Codes use unambiguous Crockford Base32 (12 characters, formatted XXXX-XXXX-XXXX, 60 bits of entropy)
 * and are stored strictly as bcrypt hashes.
 */
final class RecoveryCodeManager
{
    private const string ALPHABET = '0123456789ABCDEFGHJKMNPQRSTVWXYZ';

    private const int CODE_LENGTH = 12;

    /**
     * Replace all existing recovery codes for the user with a freshly generated batch.
     */
    public function regenerateBatch(User $user): RecoveryCodesBatch
    {
        $count = max(1, Cast::int(config('two_factor.recovery_codes_count', 8), 8));
        $plaintextCodes = [];

        for ($i = 0; $i < $count; $i++) {
            $plaintextCodes[] = $this->generateFormattedCode();
        }

        DB::transaction(function () use ($user, $plaintextCodes): void {
            UserTwoFactorRecoveryCode::query()
                ->where('user_id', $user->id)
                ->delete();

            $now = now();
            $rows = [];

            foreach ($plaintextCodes as $code) {
                $rows[] = [
                    'user_id' => $user->id,
                    'code_hash' => Hash::make($this->normalize($code)),
                    'used_at' => null,
                    'created_at' => $now,
                ];
            }

            UserTwoFactorRecoveryCode::query()->insert($rows);
        });

        return new RecoveryCodesBatch($plaintextCodes);
    }

    /**
     * Verify and atomically mark a single recovery code as used.
     *
     * Executes inside a transaction with row-level locking so concurrent requests cannot reuse a code.
     */
    public function consume(User $user, #[SensitiveParameter] string $rawCode): bool
    {
        $normalized = $this->normalize($rawCode);
        if ($normalized === '') {
            return false;
        }

        return (bool) DB::transaction(function () use ($user, $normalized): bool {
            $candidates = UserTwoFactorRecoveryCode::query()
                ->where('user_id', $user->id)
                ->whereNull('used_at')
                ->lockForUpdate()
                ->get();

            foreach ($candidates as $candidate) {
                if (! Hash::check($normalized, $candidate->code_hash)) {
                    continue;
                }

                $candidate->used_at = Carbon::now();
                $candidate->save();

                return true;
            }

            return false;
        });
    }

    /**
     * Delete all recovery codes belonging to the user.
     */
    public function deleteAll(User $user): void
    {
        UserTwoFactorRecoveryCode::query()
            ->where('user_id', $user->id)
            ->delete();
    }

    /**
     * Count unused recovery codes remaining for the user.
     */
    public function remainingCount(User $user): int
    {
        return UserTwoFactorRecoveryCode::query()
            ->where('user_id', $user->id)
            ->whereNull('used_at')
            ->count();
    }

    /**
     * Normalize user input by stripping hyphens/whitespace and converting to uppercase.
     */
    public function normalize(#[SensitiveParameter] string $rawCode): string
    {
        $cleaned = preg_replace('/[\s-]+/', '', $rawCode);
        if (! is_string($cleaned)) {
            return '';
        }

        return strtoupper($cleaned);
    }

    private function generateFormattedCode(): string
    {
        $alphabetLength = strlen(self::ALPHABET);
        $raw = '';

        for ($i = 0; $i < self::CODE_LENGTH; $i++) {
            $raw .= self::ALPHABET[random_int(0, $alphabetLength - 1)];
        }

        return substr($raw, 0, 4).'-'.substr($raw, 4, 4).'-'.substr($raw, 8, 4);
    }
}
