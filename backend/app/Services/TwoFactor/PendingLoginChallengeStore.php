<?php

declare(strict_types=1);

namespace App\Services\TwoFactor;

use App\Enums\TwoFactor\TwoFactorMethod;
use App\Models\User;
use App\Support\Cast;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

/**
 * Server-side Cache/Redis store for short-lived pending 2FA login challenges.
 *
 * The browser session holds only an opaque 64-hex challenge ID; challenge state never leaves the server.
 */
final class PendingLoginChallengeStore
{
    public const string SESSION_KEY = 'two_factor_pending_challenge_id';

    private const string KEY_PREFIX = '2fa:login_challenge:';

    private const string LOCK_PREFIX = '2fa:challenge_lock:';

    /**
     * Create a new pending login challenge for the given user and active method.
     *
     * @return array{challenge_id: string, user_id: int, method: string, attempts: int, expires_at: string, created_at: string}
     */
    public function create(User $user, TwoFactorMethod $method): array
    {
        $challengeId = bin2hex(random_bytes(32));
        $ttlSeconds = max(60, Cast::int(config('two_factor.challenge_ttl_seconds', 600), 600));
        $now = Carbon::now();
        $expiresAt = $now->copy()->addSeconds($ttlSeconds);

        $record = [
            'challenge_id' => $challengeId,
            'user_id' => $user->id,
            'method' => $method->value,
            'attempts' => 0,
            'expires_at' => $expiresAt->toISOString() ?? $expiresAt->toIso8601String(),
            'created_at' => $now->toISOString() ?? $now->toIso8601String(),
        ];

        Cache::put($this->key($challengeId), $record, $expiresAt);

        return $record;
    }

    /**
     * Retrieve a pending challenge record by opaque ID.
     *
     * @return array{challenge_id: string, user_id: int, method: string, attempts: int, expires_at: string, created_at: string}|null
     */
    public function get(?string $challengeId): ?array
    {
        if ($challengeId === null || $challengeId === '') {
            return null;
        }

        $raw = Cache::get($this->key($challengeId));
        if (! is_array($raw)) {
            return null;
        }

        $userId = Cast::int($raw['user_id'] ?? 0, 0);
        $method = Cast::string($raw['method'] ?? '', '');
        if ($userId <= 0 || $method === '') {
            return null;
        }

        $expiresAt = Cast::string($raw['expires_at'] ?? '', '');
        $createdAt = Cast::string($raw['created_at'] ?? '', '');

        return [
            'challenge_id' => $challengeId,
            'user_id' => $userId,
            'method' => $method,
            'attempts' => Cast::int($raw['attempts'] ?? 0, 0),
            'expires_at' => $expiresAt,
            'created_at' => $createdAt,
        ];
    }

    /**
     * Increment failed attempts on a challenge and invalidate it once the maximum is reached.
     *
     * Returns true when the challenge has been invalidated due to exceeding max attempts.
     */
    public function recordFailedAttempt(string $challengeId): bool
    {
        $record = $this->get($challengeId);
        if ($record === null) {
            return true;
        }

        $maxAttempts = max(1, Cast::int(config('two_factor.email_max_attempts', 5), 5));
        $record['attempts']++;

        if ($record['attempts'] >= $maxAttempts) {
            $this->delete($challengeId);

            return true;
        }

        $expiresAt = Carbon::parse($record['expires_at']);
        if ($expiresAt->isPast()) {
            $this->delete($challengeId);

            return true;
        }

        Cache::put($this->key($challengeId), $record, $expiresAt);

        return false;
    }

    public function delete(?string $challengeId): void
    {
        if ($challengeId === null || $challengeId === '') {
            return;
        }

        Cache::forget($this->key($challengeId));
    }

    /**
     * Execute a callback under a short-lived cache lock scoped to the challenge ID.
     *
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    public function withLock(string $challengeId, callable $callback): mixed
    {
        /** @var T */
        return Cache::lock(self::LOCK_PREFIX.$challengeId, 5)->block(3, $callback);
    }

    private function key(string $challengeId): string
    {
        return self::KEY_PREFIX.$challengeId;
    }
}
