<?php

declare(strict_types=1);

namespace App\Support\Network;

use App\Support\Network\Exceptions\InvalidCidrException;
use App\Support\Network\Exceptions\InvalidIpAddressException;

/**
 * Immutable packed-byte CIDR block supporting both IPv4 (/0-/32) and IPv6 (/0-/128).
 */
final readonly class Cidr
{
    private function __construct(
        private IpAddress $network,
        private IpAddress $last,
        private int $prefix,
    ) {}

    /**
     * Parse CIDR notation (<ip>/<prefix>), normalizing host bits to the canonical network address.
     *
     * @throws InvalidCidrException
     */
    public static function fromString(string $cidr): self
    {
        $trimmed = trim($cidr);
        $parts = explode('/', $trimmed);
        if (count($parts) !== 2 || $parts[1] === '' || ! ctype_digit($parts[1])) {
            throw new InvalidCidrException("Invalid CIDR notation: {$cidr}");
        }

        try {
            $ip = IpAddress::fromString($parts[0]);
        } catch (InvalidIpAddressException $e) {
            throw new InvalidCidrException("Invalid IP address in CIDR '{$cidr}': {$e->getMessage()}", 0, $e);
        }

        $prefix = (int) $parts[1];
        $maxPrefix = $ip->family() === 4 ? 32 : 128;

        if ($prefix < 0 || $prefix > $maxPrefix) {
            throw new InvalidCidrException("CIDR prefix /{$prefix} out of bounds for IPv{$ip->family()} (0..{$maxPrefix}).");
        }

        $packed = $ip->packed();
        $byteCount = strlen($packed);
        $networkBytes = $packed;
        $lastBytes = $packed;

        $fullBytes = intdiv($prefix, 8);
        $remainingBits = $prefix % 8;

        for ($i = 0; $i < $byteCount; $i++) {
            if ($i < $fullBytes) {
                continue;
            }

            if ($i === $fullBytes && $remainingBits > 0) {
                $mask = (0xFF << (8 - $remainingBits)) & 0xFF;
                $networkBytes[$i] = chr(ord($packed[$i]) & $mask);
                $lastBytes[$i] = chr(ord($packed[$i]) | (~$mask & 0xFF));
            } else {
                $networkBytes[$i] = "\x00";
                $lastBytes[$i] = "\xFF";
            }
        }

        return new self(
            IpAddress::fromPacked($networkBytes),
            IpAddress::fromPacked($lastBytes),
            $prefix,
        );
    }

    public function network(): IpAddress
    {
        return $this->network;
    }

    public function first(): IpAddress
    {
        return $this->network;
    }

    public function last(): IpAddress
    {
        return $this->last;
    }

    public function prefix(): int
    {
        return $this->prefix;
    }

    /**
     * @return 4|6
     */
    public function family(): int
    {
        return $this->network->family();
    }

    public function toString(): string
    {
        return $this->network->toString().'/'.$this->prefix;
    }

    /**
     * Determine whether the given address belongs to this CIDR (always false across families).
     */
    public function contains(IpAddress $ip): bool
    {
        if ($ip->family() !== $this->family()) {
            return false;
        }

        return $ip->compare($this->network) >= 0 && $ip->compare($this->last) <= 0;
    }

    /**
     * Determine whether two CIDRs overlap (always false across families).
     */
    public function overlaps(self $other): bool
    {
        if ($other->family() !== $this->family()) {
            return false;
        }

        return $this->network->compare($other->last) <= 0 && $other->network->compare($this->last) <= 0;
    }

    public function hostBits(): int
    {
        return ($this->family() === 4 ? 32 : 128) - $this->prefix;
    }

    /**
     * Compute exact 2^hostBits capacity capped at $cap without integer overflow.
     *
     * @return array{value: int, capped: bool}
     */
    public function capacityCapped(int $cap = NetworkConstants::JS_SAFE_MAX_INT): array
    {
        if ($cap <= 0) {
            return ['value' => 0, 'capped' => true];
        }

        $hostBits = $this->hostBits();

        if ($hostBits >= 53 && $cap <= NetworkConstants::JS_SAFE_MAX_INT) {
            return ['value' => $cap, 'capped' => true];
        }

        if ($hostBits >= 63) {
            return ['value' => $cap, 'capped' => true];
        }

        $value = 1 << $hostBits;
        if ($value > $cap) {
            return ['value' => $cap, 'capped' => true];
        }

        return ['value' => $value, 'capped' => false];
    }

    /**
     * Compute inclusive address count (last - first + 1) using packed-byte subtraction, capped at $cap.
     *
     * @return array{value: int, capped: bool}
     *
     * @throws InvalidCidrException When families differ or $first > $last.
     */
    public static function rangeCountCapped(
        IpAddress $first,
        IpAddress $last,
        int $cap = NetworkConstants::JS_SAFE_MAX_INT,
    ): array {
        if ($first->family() !== $last->family()) {
            throw new InvalidCidrException(
                "Cannot compute range count across IPv{$first->family()} and IPv{$last->family()}."
            );
        }

        if ($first->compare($last) > 0) {
            throw new InvalidCidrException('Range start address cannot be greater than range end address.');
        }

        if ($cap <= 0) {
            return ['value' => 0, 'capped' => true];
        }

        $firstBytes = $first->packed();
        $lastBytes = $last->packed();
        $len = strlen($firstBytes);
        $diffBytes = str_repeat("\x00", $len);
        $borrow = 0;

        for ($i = $len - 1; $i >= 0; $i--) {
            $diff = ord($lastBytes[$i]) - ord($firstBytes[$i]) - $borrow;
            if ($diff < 0) {
                $diff += 256;
                $borrow = 1;
            } else {
                $borrow = 0;
            }
            $diffBytes[$i] = chr($diff);
        }

        // Any non-zero byte above the lowest 64 bits means diff >= 2^64 > PHP_INT_MAX >= $cap.
        for ($i = 0; $i < $len - 8; $i++) {
            if ($diffBytes[$i] !== "\x00") {
                return ['value' => $cap, 'capped' => true];
            }
        }

        // If the high bit of the 64-bit tail is set (for 16-byte addresses), diff >= 2^63 > PHP_INT_MAX >= $cap.
        if ($len >= 8 && ord($diffBytes[$len - 8]) >= 0x80) {
            return ['value' => $cap, 'capped' => true];
        }

        $start = max(0, $len - 8);
        $diff = 0;
        for ($i = $start; $i < $len; $i++) {
            $diff = ($diff << 8) | ord($diffBytes[$i]);
        }

        if ($diff >= $cap) {
            return ['value' => $cap, 'capped' => true];
        }

        return ['value' => $diff + 1, 'capped' => false];
    }

    /**
     * Compute default usable address bounds [first, last] per IPv4/IPv6 pool policy.
     *
     * @return array{first: IpAddress, last: IpAddress}
     */
    public function defaultUsableRange(): array
    {
        if ($this->family() === 4) {
            if ($this->prefix === 32) {
                return ['first' => $this->network, 'last' => $this->network];
            }

            if ($this->prefix === 31) {
                return ['first' => $this->network, 'last' => $this->last];
            }

            return [
                'first' => $this->network->next() ?? $this->network,
                'last' => $this->last->previous() ?? $this->last,
            ];
        }

        if ($this->prefix === 128) {
            return ['first' => $this->network, 'last' => $this->network];
        }

        if ($this->prefix === 127) {
            return ['first' => $this->network, 'last' => $this->last];
        }

        $first = $this->network->next() ?? $this->network;

        if ($this->prefix >= 65) {
            return ['first' => $first, 'last' => $this->last];
        }

        // /48-/64 (and broader prefixes): reserve top 128 subnet-router anycast IDs per RFC 2526.
        return [
            'first' => $first,
            'last' => $this->last->subtractOffset(128) ?? $this->last,
        ];
    }
}
