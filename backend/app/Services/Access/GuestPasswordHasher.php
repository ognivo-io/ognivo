<?php

declare(strict_types=1);

namespace App\Services\Access;

use App\Support\Cast;
use InvalidArgumentException;
use RuntimeException;

/**
 * Generates unambiguous URL-safe guest passwords and computes/verifies SHA-512 crypt ($6$) hashes.
 */
final class GuestPasswordHasher
{
    private const string PLAINTEXT_ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz23456789-_';

    private const string CRYPT_SALT_ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789./';

    private const int CRYPT_SALT_LENGTH = 16;

    private const int MIN_ROUNDS = 1000;

    private const int MAX_ROUNDS = 999_999_999;

    private const int DEFAULT_ROUNDS = 100_000;

    private const int MIN_HASH_LENGTH = 100;

    /**
     * Generate a cryptographically random plaintext password over an unambiguous URL-safe alphabet.
     */
    public function generatePlaintext(int $length = 20): string
    {
        if ($length < 1) {
            throw new InvalidArgumentException('Guest password length must be at least 1 character.');
        }

        $maxIndex = strlen(self::PLAINTEXT_ALPHABET) - 1;
        $password = '';

        for ($i = 0; $i < $length; $i++) {
            $password .= self::PLAINTEXT_ALPHABET[random_int(0, $maxIndex)];
        }

        return $password;
    }

    /**
     * Compute a SHA-512 crypt ($6$rounds=...) hash with a 16-character CSPRNG salt.
     */
    public function hash(string $plaintext, ?int $rounds = null): string
    {
        if ($plaintext === '') {
            throw new InvalidArgumentException('Guest password plaintext cannot be empty.');
        }

        if ($rounds === null) {
            $configured = Cast::int(config('provisioning.password_hash_rounds', self::DEFAULT_ROUNDS), self::DEFAULT_ROUNDS);
            $effectiveRounds = max(self::MIN_ROUNDS, min(self::MAX_ROUNDS, $configured));
        } else {
            if ($rounds < self::MIN_ROUNDS || $rounds > self::MAX_ROUNDS) {
                throw new InvalidArgumentException('SHA-512 crypt rounds must be between 1000 and 999999999.');
            }
            $effectiveRounds = $rounds;
        }

        $salt = $this->generateCryptSalt();
        $saltPrefix = sprintf('$6$rounds=%d$%s$', $effectiveRounds, $salt);
        $hash = crypt($plaintext, $saltPrefix);

        if (! str_starts_with($hash, '$6$rounds=') || strlen($hash) < self::MIN_HASH_LENGTH) {
            throw new RuntimeException('Failed to compute SHA-512 crypt password hash.');
        }

        return $hash;
    }

    /**
     * Verify a plaintext password against a stored SHA-512 crypt hash in constant time.
     */
    public function verify(string $plaintext, string $hash): bool
    {
        if ($plaintext === '' || $hash === '' || ! str_starts_with($hash, '$6$')) {
            return false;
        }

        $computed = crypt($plaintext, $hash);

        return str_starts_with($computed, '$6$') && hash_equals($hash, $computed);
    }

    private function generateCryptSalt(): string
    {
        $maxIndex = strlen(self::CRYPT_SALT_ALPHABET) - 1;
        $salt = '';

        for ($i = 0; $i < self::CRYPT_SALT_LENGTH; $i++) {
            $salt .= self::CRYPT_SALT_ALPHABET[random_int(0, $maxIndex)];
        }

        return $salt;
    }
}
