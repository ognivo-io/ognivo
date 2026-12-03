<?php

declare(strict_types=1);

namespace App\Services\Network;

use App\Support\Network\Cidr;
use App\Support\Network\Exceptions\InvalidCidrException;
use App\Support\Network\Exceptions\InvalidIpAddressException;
use App\Support\Network\IpAddress;

/**
 * Legacy helper class for IPv4 CIDR calculations, range boundaries, and overlap detection.
 * Delegates internally to {@see IpAddress} and {@see Cidr}.
 */
final class CidrHelper
{
    /**
     * Parse an IPv4 CIDR into [ip, prefix] or return null if invalid.
     *
     * @return array{0: string, 1: int}|null
     */
    public static function parse(string $cidr): ?array
    {
        try {
            $parsed = Cidr::fromString($cidr);
        } catch (InvalidCidrException) {
            return null;
        }

        if ($parsed->family() !== 4) {
            return null;
        }

        $parts = explode('/', trim($cidr));

        return [$parts[0], $parsed->prefix()];
    }

    /**
     * Get unsigned network and broadcast integer boundaries for an IPv4 CIDR.
     *
     * @return array{0: int, 1: int}|null
     */
    public static function subnetRange(string $cidr): ?array
    {
        try {
            $parsed = Cidr::fromString($cidr);
        } catch (InvalidCidrException) {
            return null;
        }

        if ($parsed->family() !== 4) {
            return null;
        }

        return [
            self::packedIpv4ToUnsigned($parsed->network()->packed()),
            self::packedIpv4ToUnsigned($parsed->last()->packed()),
        ];
    }

    /**
     * Calculate default first_usable and last_usable for a CIDR (IPv4 or IPv6).
     *
     * @return array{first: string, last: string}|null
     */
    public static function calculateUsableRange(string $cidr): ?array
    {
        try {
            $range = Cidr::fromString($cidr)->defaultUsableRange();
        } catch (InvalidCidrException) {
            return null;
        }

        return [
            'first' => $range['first']->toString(),
            'last' => $range['last']->toString(),
        ];
    }

    /**
     * Convert an IPv4 address string to an unsigned integer (0 to 4294967295), or null if invalid.
     */
    public static function ipToUnsigned(string $ip): ?int
    {
        try {
            $addr = IpAddress::fromString($ip);
        } catch (InvalidIpAddressException) {
            return null;
        }

        if ($addr->family() !== 4) {
            return null;
        }

        return self::packedIpv4ToUnsigned($addr->packed());
    }

    /**
     * Check if an IPv4 address falls within unsigned integer boundaries [network, broadcast].
     */
    public static function isIpInRange(string $ip, int $network, int $broadcast): bool
    {
        $u = self::ipToUnsigned($ip);
        if ($u === null) {
            return false;
        }

        return $u >= $network && $u <= $broadcast;
    }

    /**
     * Check if two CIDR blocks overlap (always false across address families or on invalid input).
     */
    public static function overlaps(string $cidrA, string $cidrB): bool
    {
        try {
            return Cidr::fromString($cidrA)->overlaps(Cidr::fromString($cidrB));
        } catch (InvalidCidrException) {
            return false;
        }
    }

    private static function packedIpv4ToUnsigned(string $packed): int
    {
        $unpacked = unpack('N', $packed);
        if ($unpacked === false || ! isset($unpacked[1]) || ! is_int($unpacked[1])) {
            return 0;
        }

        return $unpacked[1];
    }
}
