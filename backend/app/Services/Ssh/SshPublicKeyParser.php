<?php

declare(strict_types=1);

namespace App\Services\Ssh;

use App\ValueObjects\Ssh\ParsedSshPublicKey;
use InvalidArgumentException;

/**
 * Pure-PHP validator, normalizer, and fingerprint calculator for OpenSSH public keys.
 */
final class SshPublicKeyParser
{
    private const int MIN_RSA_BITS = 3072;

    /**
     * @var list<string>
     */
    private const array ALLOWED_ECDSA_CURVES = [
        'nistp256',
        'nistp384',
        'nistp521',
    ];

    /**
     * Validate and normalize an OpenSSH public key string and compute its SHA256 fingerprint.
     *
     * @throws InvalidArgumentException If the key is empty, malformed, uses an unsupported type, or fails policy checks.
     */
    public function parse(string $rawKey): ParsedSshPublicKey
    {
        if (stripos($rawKey, '-----BEGIN') !== false || stripos($rawKey, 'PRIVATE KEY') !== false) {
            throw new InvalidArgumentException('Private keys are not allowed; provide an OpenSSH public key.');
        }

        if (str_contains($rawKey, "\n") || str_contains($rawKey, "\r")) {
            throw new InvalidArgumentException('SSH public key must not contain embedded newlines.');
        }

        if (preg_match('/[\x00-\x1F\x7F]/', $rawKey) === 1) {
            throw new InvalidArgumentException('SSH public key must not contain control characters.');
        }

        $trimmed = trim($rawKey);
        if ($trimmed === '') {
            throw new InvalidArgumentException('SSH public key cannot be empty.');
        }

        $parts = preg_split('/\s+/', $trimmed, 3);
        if ($parts === false || count($parts) < 2) {
            throw new InvalidArgumentException('SSH public key must contain a key type and base64-encoded key material.');
        }

        $type = $parts[0];
        $base64Blob = $parts[1];
        $comment = isset($parts[2]) ? trim($parts[2]) : null;

        $this->assertSupportedType($type);

        $decoded = base64_decode($base64Blob, true);
        if ($decoded === false || $decoded === '' || base64_encode($decoded) !== $base64Blob) {
            throw new InvalidArgumentException('SSH public key contains invalid base64-encoded key material.');
        }

        $bits = $this->validateWirePayload($type, $decoded);

        $normalizedPublicKey = $comment !== null && $comment !== ''
            ? "{$type} {$base64Blob} {$comment}"
            : "{$type} {$base64Blob}";

        $fingerprint = 'SHA256:'.rtrim(base64_encode(hash('sha256', $decoded, true)), '=');

        return new ParsedSshPublicKey(
            type: $type,
            publicKey: $normalizedPublicKey,
            fingerprint: $fingerprint,
            bits: $bits,
        );
    }

    /**
     * Ensure the key algorithm prefix is an allowed OpenSSH public key type.
     */
    private function assertSupportedType(string $type): void
    {
        if ($type === 'ssh-ed25519' || $type === 'ssh-rsa') {
            return;
        }

        if (str_starts_with($type, 'ecdsa-sha2-')) {
            $curve = substr($type, strlen('ecdsa-sha2-'));
            if (in_array($curve, self::ALLOWED_ECDSA_CURVES, true)) {
                return;
            }
        }

        throw new InvalidArgumentException("Unsupported or invalid SSH public key type: '{$type}'.");
    }

    /**
     * Parse and validate the OpenSSH binary wire payload for the declared key type.
     */
    private function validateWirePayload(string $type, string $decoded): ?int
    {
        $totalLength = strlen($decoded);
        $offset = 0;

        $wireType = $this->readWireString($decoded, $offset, $totalLength);
        if ($wireType !== $type) {
            throw new InvalidArgumentException(
                "SSH public key wire type mismatch: expected '{$type}', got '{$wireType}'."
            );
        }

        if ($type === 'ssh-ed25519') {
            $publicKeyBytes = $this->readWireString($decoded, $offset, $totalLength);
            if (strlen($publicKeyBytes) !== 32) {
                throw new InvalidArgumentException('Invalid Ed25519 public key length: expected 32 bytes.');
            }

            $this->assertNoTrailingBytes($offset, $totalLength);

            return null;
        }

        if (str_starts_with($type, 'ecdsa-sha2-')) {
            $expectedCurve = substr($type, strlen('ecdsa-sha2-'));
            $curve = $this->readWireString($decoded, $offset, $totalLength);
            if ($curve !== $expectedCurve) {
                throw new InvalidArgumentException(
                    "ECDSA curve mismatch: expected '{$expectedCurve}', got '{$curve}'."
                );
            }

            $point = $this->readWireString($decoded, $offset, $totalLength);
            if ($point === '') {
                throw new InvalidArgumentException('Invalid ECDSA public key: curve point cannot be empty.');
            }

            $this->assertNoTrailingBytes($offset, $totalLength);

            return null;
        }

        // Remaining allowed key type is 'ssh-rsa'.
        $exponent = $this->readWireString($decoded, $offset, $totalLength);
        if ($exponent === '') {
            throw new InvalidArgumentException('Invalid RSA public key: exponent cannot be empty.');
        }

        $modulus = $this->readWireString($decoded, $offset, $totalLength);
        if ($modulus === '') {
            throw new InvalidArgumentException('Invalid RSA public key: modulus cannot be empty.');
        }

        $this->assertNoTrailingBytes($offset, $totalLength);

        $trimmedModulus = ltrim($modulus, "\x00");
        if ($trimmedModulus === '') {
            throw new InvalidArgumentException('Invalid RSA public key: modulus cannot be zero.');
        }

        $bits = (strlen($trimmedModulus) - 1) * 8 + (int) floor(log(ord($trimmedModulus[0]), 2)) + 1;

        if ($bits < self::MIN_RSA_BITS) {
            throw new InvalidArgumentException(
                sprintf('RSA public key must be at least %d bits; %d-bit keys are rejected.', self::MIN_RSA_BITS, $bits)
            );
        }

        return $bits;
    }

    /**
     * Read a uint32 big-endian length-prefixed field from the OpenSSH wire buffer.
     */
    private function readWireString(string $binary, int &$offset, int $totalLength): string
    {
        if ($offset + 4 > $totalLength) {
            throw new InvalidArgumentException('Malformed SSH public key wire format: unexpected end of data.');
        }

        $unpacked = unpack('Nlen', substr($binary, $offset, 4));
        if (! is_array($unpacked) || ! isset($unpacked['len']) || ! is_int($unpacked['len'])) {
            throw new InvalidArgumentException('Malformed SSH public key wire format: failed to decode field length.');
        }

        $length = $unpacked['len'];
        $offset += 4;

        if ($length < 0 || $length > $totalLength - $offset) {
            throw new InvalidArgumentException('Malformed SSH public key wire format: field length exceeds payload.');
        }

        $value = substr($binary, $offset, $length);
        $offset += $length;

        return $value;
    }

    private function assertNoTrailingBytes(int $offset, int $totalLength): void
    {
        if ($offset !== $totalLength) {
            throw new InvalidArgumentException('Malformed SSH public key wire format: unexpected trailing bytes.');
        }
    }
}
