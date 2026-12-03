<?php

declare(strict_types=1);

namespace App\Services\Network;

use App\Support\Cast;
use App\Support\Network\Cidr;
use App\Support\Network\Exceptions\InvalidCidrException;
use App\Support\Network\Exceptions\InvalidIpAddressException;
use App\Support\Network\IpAddress;
use App\Support\Network\NetworkConstants;
use InvalidArgumentException;

/**
 * Validates IP pool configuration across all supported network modes and address families (IPv4/IPv6).
 */
final class IpPoolConfigValidator
{
    private const string LINK_LOCAL_ERROR = 'Link-local addresses (169.254.0.0/16) cannot be used as pool CIDR, gateway, or excluded IPs.';

    /**
     * Reserved IPv6 CIDRs disallowed as pool subnets or pool addresses (except link-local L2/manual gateways).
     *
     * @var list<string>
     */
    private const array FORBIDDEN_IPV6_CIDRS = [
        '::/128',
        '::1/128',
        'ff00::/8',
        'fe80::/10',
        '::ffff:0:0/96',
    ];

    /**
     * Validate IP pool configuration for a given network mode and IP family.
     *
     * @param  array<array-key, mixed>  $excludedIps
     * @return array<string, list<string>>
     */
    public static function validate(
        string $networkMode,
        string $cidr,
        ?string $gateway = null,
        array $excludedIps = [],
        ?string $firstUsable = null,
        ?string $lastUsable = null,
        int $ipVersion = 4,
    ): array {
        if (! in_array($networkMode, ['routed', 'bridged', 'macvlan', 'manual'], true)) {
            throw new InvalidArgumentException("Unsupported network mode: {$networkMode}");
        }

        /** @var array<string, list<string>> $errors */
        $errors = [];

        if ($ipVersion !== 4 && $ipVersion !== 6) {
            self::addError(
                $errors,
                'ip_version',
                self::translate('messages.ip.unsupported_ip_version', 'IP version must be 4 or 6.'),
            );

            return $errors;
        }

        $maxExcluded = self::maxExcludedIps();
        if (count($excludedIps) > $maxExcluded) {
            self::addError(
                $errors,
                'excluded_ips',
                self::translate(
                    'messages.ip.max_excluded_ips_exceeded',
                    "Excluded IPs cannot exceed {$maxExcluded} entries.",
                    ['max' => (string) $maxExcluded],
                ),
            );
        }

        if ($ipVersion === 4) {
            self::validateIpv4($networkMode, $cidr, $gateway, $excludedIps, $firstUsable, $lastUsable, $errors);

            return $errors;
        }

        self::validateIpv6($networkMode, $cidr, $gateway, $excludedIps, $firstUsable, $lastUsable, $errors);

        return $errors;
    }

    /**
     * Validate an IPv4 pool configuration.
     *
     * @param  array<array-key, mixed>  $excludedIps
     * @param  array<string, list<string>>  $errors
     */
    private static function validateIpv4(
        string $networkMode,
        string $cidr,
        ?string $gateway,
        array $excludedIps,
        ?string $firstUsable,
        ?string $lastUsable,
        array &$errors,
    ): void {
        self::validateIpv4LinkLocalGateway($gateway, $errors);
        self::validateIpv4ExcludedIps($excludedIps, $errors);

        try {
            $parsedCidr = Cidr::fromString($cidr);
        } catch (InvalidCidrException) {
            self::addError($errors, 'cidr', 'CIDR must be in format IPv4/prefix (e.g. 192.168.1.0/24).');

            return;
        }

        if ($parsedCidr->family() !== 4) {
            self::addError($errors, 'cidr', 'CIDR must be in format IPv4/prefix (e.g. 192.168.1.0/24).');

            return;
        }

        if ($parsedCidr->overlaps(Cidr::fromString(NetworkConstants::LINK_LOCAL_CIDR))) {
            self::addError($errors, 'cidr', self::LINK_LOCAL_ERROR);
        }

        $prefix = $parsedCidr->prefix();
        if ($prefix < 16 || $prefix > 32) {
            self::addError($errors, 'cidr', 'CIDR prefix length must be between 16 and 32.');

            return;
        }

        if (in_array($networkMode, ['bridged', 'macvlan'], true) && $prefix > 30) {
            self::addError($errors, 'cidr', 'Bridged and macvlan modes only support /16 to /30 subnets.');
        }

        $usableRange = $parsedCidr->defaultUsableRange();
        self::validateUsableRange(
            $firstUsable,
            $lastUsable,
            $usableRange['first'],
            $usableRange['last'],
            4,
            $errors,
        );
        self::validateIpv4Gateway($networkMode, $parsedCidr, $gateway, $errors);
    }

    /**
     * Validate an IPv6 pool configuration.
     *
     * @param  array<array-key, mixed>  $excludedIps
     * @param  array<string, list<string>>  $errors
     */
    private static function validateIpv6(
        string $networkMode,
        string $cidr,
        ?string $gateway,
        array $excludedIps,
        ?string $firstUsable,
        ?string $lastUsable,
        array &$errors,
    ): void {
        try {
            $parsedCidr = Cidr::fromString($cidr);
        } catch (InvalidCidrException) {
            self::addError(
                $errors,
                'cidr',
                self::translate(
                    'messages.ip.invalid_ipv6_cidr',
                    'CIDR must be in format IPv6/prefix (e.g. 2001:db8::/64).',
                ),
            );

            return;
        }

        if ($parsedCidr->family() !== 6) {
            self::addError(
                $errors,
                'cidr',
                self::translate(
                    'messages.ip.invalid_ipv6_cidr',
                    'CIDR must be in format IPv6/prefix (e.g. 2001:db8::/64).',
                ),
            );

            return;
        }

        if (self::overlapsForbiddenIpv6Cidr($parsedCidr)) {
            self::addError(
                $errors,
                'cidr',
                self::translate(
                    'messages.ip.forbidden_ipv6_range',
                    'Reserved or special-purpose IPv6 addresses (unspecified, loopback, multicast, link-local, or IPv4-mapped) cannot be used here.',
                ),
            );
        }

        $prefix = $parsedCidr->prefix();
        if ($prefix < 48 || $prefix > 128) {
            self::addError(
                $errors,
                'cidr',
                self::translate(
                    'messages.ip.invalid_ipv6_prefix',
                    'IPv6 CIDR prefix length must be between 48 and 128.',
                ),
            );

            return;
        }

        if (in_array($networkMode, ['bridged', 'macvlan'], true) && $prefix > 126) {
            self::addError(
                $errors,
                'cidr',
                self::translate(
                    'messages.ip.bridged_macvlan_ipv6_prefix',
                    'Bridged and macvlan modes only support /48 to /126 IPv6 subnets.',
                ),
            );
        }

        $usableRange = $parsedCidr->defaultUsableRange();
        self::validateUsableRange(
            $firstUsable,
            $lastUsable,
            $usableRange['first'],
            $usableRange['last'],
            6,
            $errors,
        );
        self::validateIpv6Gateway($networkMode, $parsedCidr, $gateway, $errors);
        self::validateIpv6ExcludedIps($parsedCidr, $excludedIps, $errors);
    }

    /**
     * Reject IPv4 link-local gateways before full CIDR parsing.
     *
     * @param  array<string, list<string>>  $errors
     */
    private static function validateIpv4LinkLocalGateway(?string $gateway, array &$errors): void
    {
        if ($gateway === null) {
            return;
        }

        $trimmed = trim($gateway);
        if ($trimmed === '') {
            return;
        }

        try {
            $addr = IpAddress::fromString($trimmed);
        } catch (InvalidIpAddressException) {
            return;
        }

        if ($addr->family() === 4 && $addr->isLinkLocal()) {
            self::addError($errors, 'gateway', self::LINK_LOCAL_ERROR);
        }
    }

    /**
     * Validate IPv4 excluded IP entries (single IPv4, non-link-local).
     *
     * @param  array<array-key, mixed>  $excludedIps
     * @param  array<string, list<string>>  $errors
     */
    private static function validateIpv4ExcludedIps(array $excludedIps, array &$errors): void
    {
        foreach ($excludedIps as $entry) {
            if (! is_string($entry) || trim($entry) === '') {
                self::addError($errors, 'excluded_ips', 'Each excluded IP must be a valid IPv4 address.');

                return;
            }

            try {
                $addr = IpAddress::fromString($entry);
            } catch (InvalidIpAddressException) {
                self::addError($errors, 'excluded_ips', 'Each excluded IP must be a valid IPv4 address.');

                return;
            }

            if ($addr->family() !== 4) {
                self::addError($errors, 'excluded_ips', 'Excluded IPs must match the pool family (IPv4).');

                return;
            }

            if ($addr->isLinkLocal()) {
                self::addError($errors, 'excluded_ips', self::LINK_LOCAL_ERROR);

                return;
            }
        }
    }

    /**
     * Validate IPv6 excluded IP entries (single IPv6, not forbidden, inside pool CIDR).
     *
     * @param  array<array-key, mixed>  $excludedIps
     * @param  array<string, list<string>>  $errors
     */
    private static function validateIpv6ExcludedIps(Cidr $poolCidr, array $excludedIps, array &$errors): void
    {
        foreach ($excludedIps as $entry) {
            if (! is_string($entry) || trim($entry) === '') {
                self::addError($errors, 'excluded_ips', 'Each excluded IP must be a valid IPv6 address.');

                return;
            }

            try {
                $addr = IpAddress::fromString($entry);
            } catch (InvalidIpAddressException) {
                self::addError($errors, 'excluded_ips', 'Each excluded IP must be a valid IPv6 address.');

                return;
            }

            if ($addr->family() !== 6) {
                self::addError($errors, 'excluded_ips', 'Excluded IPs must match the pool family (IPv6).');

                return;
            }

            if (self::isForbiddenIpv6Address($addr)) {
                self::addError(
                    $errors,
                    'excluded_ips',
                    self::translate(
                        'messages.ip.forbidden_ipv6_range',
                        'Reserved or special-purpose IPv6 addresses (unspecified, loopback, multicast, link-local, or IPv4-mapped) cannot be used here.',
                    ),
                );

                return;
            }

            if (! $poolCidr->contains($addr)) {
                self::addError($errors, 'excluded_ips', "Excluded IP {$addr->toString()} is outside the CIDR subnet.");

                return;
            }
        }
    }

    /**
     * Validate optional first_usable and last_usable bounds against the allowed usable range.
     *
     * @param  4|6  $expectedFamily
     * @param  array<string, list<string>>  $errors
     */
    private static function validateUsableRange(
        ?string $firstUsable,
        ?string $lastUsable,
        IpAddress $minAllowed,
        IpAddress $maxAllowed,
        int $expectedFamily,
        array &$errors,
    ): void {
        /** @var array{first_usable: IpAddress|null, last_usable: IpAddress|null} $resolved */
        $resolved = [
            'first_usable' => null,
            'last_usable' => null,
        ];

        $familyLabel = $expectedFamily === 4 ? 'IPv4' : 'IPv6';

        foreach ([
            'first_usable' => ['value' => $firstUsable, 'label' => 'First usable IP'],
            'last_usable' => ['value' => $lastUsable, 'label' => 'Last usable IP'],
        ] as $field => $spec) {
            $trimmed = $spec['value'] !== null ? trim($spec['value']) : '';
            if ($trimmed === '') {
                continue;
            }

            try {
                $addr = IpAddress::fromString($trimmed);
            } catch (InvalidIpAddressException) {
                self::addError($errors, $field, "{$spec['label']} must be a valid {$familyLabel} address.");

                continue;
            }

            if ($addr->family() !== $expectedFamily) {
                self::addError($errors, $field, "{$spec['label']} must be a valid {$familyLabel} address.");

                continue;
            }

            if ($expectedFamily === 6 && self::isForbiddenIpv6Address($addr)) {
                self::addError(
                    $errors,
                    $field,
                    self::translate(
                        'messages.ip.forbidden_ipv6_range',
                        'Reserved or special-purpose IPv6 addresses (unspecified, loopback, multicast, link-local, or IPv4-mapped) cannot be used here.',
                    ),
                );

                continue;
            }

            if ($addr->compare($minAllowed) < 0 || $addr->compare($maxAllowed) > 0) {
                self::addError($errors, $field, "{$spec['label']} is outside the CIDR subnet.");
            }

            $resolved[$field] = $addr;
        }

        if (
            $resolved['first_usable'] !== null
            && $resolved['last_usable'] !== null
            && $resolved['first_usable']->compare($resolved['last_usable']) > 0
        ) {
            self::addError($errors, 'first_usable', 'First usable IP cannot be greater than last usable IP.');
        }
    }

    /**
     * Validate IPv4 gateway requirement and bounds according to network mode.
     *
     * @param  array<string, list<string>>  $errors
     */
    private static function validateIpv4Gateway(
        string $networkMode,
        Cidr $poolCidr,
        ?string $gateway,
        array &$errors,
    ): void {
        $trimmedGateway = $gateway !== null ? trim($gateway) : '';
        $hasGateway = $trimmedGateway !== '';
        $prefix = $poolCidr->prefix();

        if (in_array($networkMode, ['bridged', 'macvlan'], true)) {
            if (! $hasGateway) {
                self::addError($errors, 'gateway', 'Gateway is required for bridged and macvlan pool modes.');

                return;
            }

            self::validateIpv4GatewayFormatAndRange($trimmedGateway, $poolCidr, $errors);

            return;
        }

        if ($networkMode === 'manual') {
            if ($prefix <= 30 && ! $hasGateway) {
                self::addError($errors, 'gateway', 'Gateway is required for subnets /16 to /30.');

                return;
            }

            if ($hasGateway) {
                self::validateIpv4GatewayFormatAndRange($trimmedGateway, $poolCidr, $errors);
            }

            return;
        }

        if ($hasGateway) {
            self::validateIpv4GatewayFormatAndRange($trimmedGateway, $poolCidr, $errors);
        }
    }

    /**
     * Validate that an IPv4 gateway is valid IPv4, inside the CIDR, and not network/broadcast for /16-/30.
     *
     * @param  array<string, list<string>>  $errors
     */
    private static function validateIpv4GatewayFormatAndRange(
        string $gateway,
        Cidr $poolCidr,
        array &$errors,
    ): void {
        try {
            $addr = IpAddress::fromString($gateway);
        } catch (InvalidIpAddressException) {
            self::addError($errors, 'gateway', 'Gateway must be a valid IPv4 address.');

            return;
        }

        if ($addr->family() !== 4) {
            self::addError($errors, 'gateway', 'Gateway must be a valid IPv4 address.');

            return;
        }

        if ($addr->isLinkLocal()) {
            return;
        }

        if (! $poolCidr->contains($addr)) {
            self::addError($errors, 'gateway', 'Gateway IP is outside the CIDR subnet.');

            return;
        }

        if ($poolCidr->prefix() <= 30 && ($addr->equals($poolCidr->network()) || $addr->equals($poolCidr->last()))) {
            self::addError($errors, 'gateway', 'Gateway IP cannot be the network or broadcast address.');
        }
    }

    /**
     * Validate IPv6 gateway requirement and bounds according to network mode (§4.6).
     *
     * @param  array<string, list<string>>  $errors
     */
    private static function validateIpv6Gateway(
        string $networkMode,
        Cidr $poolCidr,
        ?string $gateway,
        array &$errors,
    ): void {
        $trimmedGateway = $gateway !== null ? trim($gateway) : '';
        $hasGateway = $trimmedGateway !== '';

        if (in_array($networkMode, ['bridged', 'macvlan'], true) && ! $hasGateway) {
            self::addError($errors, 'gateway', 'Gateway is required for bridged and macvlan pool modes.');

            return;
        }

        if (! $hasGateway) {
            return;
        }

        try {
            $addr = IpAddress::fromString($trimmedGateway);
        } catch (InvalidIpAddressException) {
            self::addError($errors, 'gateway', 'Gateway must be a valid IPv6 address.');

            return;
        }

        if ($addr->family() !== 6) {
            self::addError($errors, 'gateway', 'Gateway must be a valid IPv6 address.');

            return;
        }

        $allowLinkLocal = in_array($networkMode, ['bridged', 'macvlan', 'manual'], true);
        if ($allowLinkLocal && $addr->isLinkLocal()) {
            return;
        }

        if (self::isForbiddenIpv6Address($addr)) {
            self::addError(
                $errors,
                'gateway',
                self::translate(
                    'messages.ip.forbidden_ipv6_range',
                    'Reserved or special-purpose IPv6 addresses (unspecified, loopback, multicast, link-local, or IPv4-mapped) cannot be used here.',
                ),
            );

            return;
        }

        if (! $poolCidr->contains($addr)) {
            self::addError($errors, 'gateway', 'Gateway IP is outside the CIDR subnet.');

            return;
        }

        if ($poolCidr->prefix() < 127 && $addr->equals($poolCidr->network())) {
            self::addError($errors, 'gateway', 'Gateway IP cannot be the network address.');
        }
    }

    private static function overlapsForbiddenIpv6Cidr(Cidr $cidr): bool
    {
        foreach (self::FORBIDDEN_IPV6_CIDRS as $forbidden) {
            if ($cidr->overlaps(Cidr::fromString($forbidden))) {
                return true;
            }
        }

        return false;
    }

    private static function isForbiddenIpv6Address(IpAddress $addr): bool
    {
        return $addr->isUnspecified()
            || $addr->isLoopback()
            || $addr->isMulticast()
            || $addr->isLinkLocal()
            || $addr->isIpv4Mapped();
    }

    private static function maxExcludedIps(): int
    {
        if (function_exists('app') && app()->bound('config')) {
            return max(1, Cast::int(config('network.max_excluded_ips', 1024), 1024));
        }

        return 1024;
    }

    /**
     * @param  array<string, string>  $replace
     */
    private static function translate(string $key, string $fallback, array $replace = []): string
    {
        if (function_exists('app') && app()->bound('translator')) {
            $translated = __($key, $replace);
            if (is_string($translated) && $translated !== $key) {
                return $translated;
            }
        }

        return $fallback;
    }

    /**
     * Append a validation error message under the given field key.
     *
     * @param  array<string, list<string>>  $errors
     */
    private static function addError(array &$errors, string $field, string $message): void
    {
        $errors[$field] ??= [];
        $errors[$field][] = $message;
    }
}
