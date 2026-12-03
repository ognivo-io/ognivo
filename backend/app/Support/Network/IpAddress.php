<?php

declare(strict_types=1);

namespace App\Support\Network;

use App\Support\Network\Exceptions\InvalidIpAddressException;

/**
 * Immutable packed-byte representation of an IPv4 (4 bytes) or IPv6 (16 bytes) address.
 */
final readonly class IpAddress
{
    /**
     * @param  4|6  $family
     */
    private function __construct(
        private string $packed,
        private int $family,
    ) {}

    /**
     * Parse a textual IPv4 or IPv6 address into a normalized IpAddress value object.
     *
     * @throws InvalidIpAddressException
     */
    public static function fromString(string $ip): self
    {
        $trimmed = trim($ip);
        if ($trimmed === '') {
            throw new InvalidIpAddressException('IP address cannot be empty.');
        }

        if (filter_var($trimmed, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            $packed = inet_pton($trimmed);
            if ($packed === false || strlen($packed) !== 4) {
                throw new InvalidIpAddressException("Invalid IPv4 address: {$ip}");
            }

            return new self($packed, 4);
        }

        if (filter_var($trimmed, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false) {
            $packed = inet_pton($trimmed);
            if ($packed === false || strlen($packed) !== 16) {
                throw new InvalidIpAddressException("Invalid IPv6 address: {$ip}");
            }

            return new self($packed, 6);
        }

        throw new InvalidIpAddressException("Invalid IP address: {$ip}");
    }

    /**
     * Construct an IpAddress from raw packed bytes (4 bytes for IPv4, 16 bytes for IPv6).
     *
     * @throws InvalidIpAddressException
     */
    public static function fromPacked(string $packed): self
    {
        return match (strlen($packed)) {
            4 => new self($packed, 4),
            16 => new self($packed, 6),
            default => throw new InvalidIpAddressException('Packed IP address must be exactly 4 or 16 bytes.'),
        };
    }

    /**
     * @return 4|6
     */
    public function family(): int
    {
        return $this->family;
    }

    public function packed(): string
    {
        return $this->packed;
    }

    /**
     * Format as canonical RFC 5952 lower-case compressed IPv6 or dotted-quad IPv4 string.
     */
    public function toString(): string
    {
        $formatted = inet_ntop($this->packed);
        if ($formatted === false) {
            throw new InvalidIpAddressException('Failed to format packed IP address.');
        }

        return $formatted;
    }

    /**
     * Compare two addresses of the same family lexicographically by packed bytes.
     *
     * @throws InvalidIpAddressException When address families differ.
     */
    public function compare(self $other): int
    {
        if ($this->family !== $other->family) {
            throw new InvalidIpAddressException(
                "Cannot compare IPv{$this->family} address with IPv{$other->family} address."
            );
        }

        return $this->packed <=> $other->packed;
    }

    public function equals(self $other): bool
    {
        return $this->family === $other->family && $this->packed === $other->packed;
    }

    /**
     * Return the immediately following address, or null on all-0xFF overflow.
     */
    public function next(): ?self
    {
        return $this->addOffset(1);
    }

    /**
     * Return the immediately preceding address, or null on all-0x00 underflow.
     */
    public function previous(): ?self
    {
        return $this->subtractOffset(1);
    }

    /**
     * Add a non-negative (or negative) integer offset using byte-by-byte carry arithmetic.
     */
    public function addOffset(int $offset): ?self
    {
        if ($offset === 0) {
            return $this;
        }

        if ($offset < 0) {
            if ($offset === PHP_INT_MIN) {
                throw new InvalidIpAddressException('Offset out of supported range.');
            }

            return $this->subtractOffset(-$offset);
        }

        $bytes = $this->packed;
        $carry = $offset;

        for ($i = strlen($bytes) - 1; $i >= 0 && $carry > 0; $i--) {
            $sum = ord($bytes[$i]) + ($carry & 0xFF);
            $bytes[$i] = chr($sum & 0xFF);
            $carry = ($carry >> 8) + ($sum >> 8);
        }

        if ($carry > 0) {
            return null;
        }

        return new self($bytes, $this->family);
    }

    /**
     * Subtract a non-negative (or negative) integer offset using byte-by-byte borrow arithmetic.
     */
    public function subtractOffset(int $offset): ?self
    {
        if ($offset === 0) {
            return $this;
        }

        if ($offset < 0) {
            if ($offset === PHP_INT_MIN) {
                throw new InvalidIpAddressException('Offset out of supported range.');
            }

            return $this->addOffset(-$offset);
        }

        $bytes = $this->packed;
        $borrow = $offset;

        for ($i = strlen($bytes) - 1; $i >= 0 && $borrow > 0; $i--) {
            $sub = $borrow & 0xFF;
            $borrow >>= 8;
            $byte = ord($bytes[$i]);
            if ($byte < $sub) {
                $byte += 256;
                $borrow++;
            }
            $bytes[$i] = chr(($byte - $sub) & 0xFF);
        }

        if ($borrow > 0) {
            return null;
        }

        return new self($bytes, $this->family);
    }

    /**
     * Check whether address is link-local (169.254.0.0/16 for IPv4, fe80::/10 for IPv6).
     */
    public function isLinkLocal(): bool
    {
        if ($this->family === 4) {
            return ord($this->packed[0]) === 169 && ord($this->packed[1]) === 254;
        }

        return ord($this->packed[0]) === 0xFE && (ord($this->packed[1]) & 0xC0) === 0x80;
    }

    /**
     * Check whether address is loopback (127.0.0.0/8 for IPv4, ::1 for IPv6).
     */
    public function isLoopback(): bool
    {
        if ($this->family === 4) {
            return ord($this->packed[0]) === 127;
        }

        return $this->packed === "\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x01";
    }

    /**
     * Check whether address is multicast (224.0.0.0/4 for IPv4, ff00::/8 for IPv6).
     */
    public function isMulticast(): bool
    {
        if ($this->family === 4) {
            return (ord($this->packed[0]) & 0xF0) === 0xE0;
        }

        return ord($this->packed[0]) === 0xFF;
    }

    /**
     * Check whether address is unspecified (0.0.0.0 for IPv4, :: for IPv6).
     */
    public function isUnspecified(): bool
    {
        if ($this->family === 4) {
            return $this->packed === "\x00\x00\x00\x00";
        }

        return $this->packed === "\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00";
    }

    /**
     * Check whether address is an IPv4-mapped IPv6 address (::ffff:0:0/96).
     */
    public function isIpv4Mapped(): bool
    {
        if ($this->family === 4) {
            return false;
        }

        return substr($this->packed, 0, 12) === "\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\xFF\xFF";
    }
}
