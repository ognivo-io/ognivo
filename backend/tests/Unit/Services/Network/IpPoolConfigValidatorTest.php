<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Network;

use App\Services\Network\IpPoolConfigValidator;
use InvalidArgumentException;
use Tests\TestCase;

final class IpPoolConfigValidatorTest extends TestCase
{
    public function test_rejects_unsupported_network_mode_and_ip_version(): void
    {
        $versionErrors = IpPoolConfigValidator::validate('routed', '192.0.2.0/24', ipVersion: 5);
        $this->assertArrayHasKey('ip_version', $versionErrors);

        $this->expectException(InvalidArgumentException::class);
        IpPoolConfigValidator::validate('nat', '192.0.2.0/24');
    }

    public function test_ipv4_validation_preserves_existing_rules_and_rejects_ipv6_inputs(): void
    {
        // Valid IPv4 routed pool
        $this->assertSame([], IpPoolConfigValidator::validate(
            'routed',
            '192.0.2.0/24',
            '192.0.2.1',
            ['192.0.2.2'],
            '192.0.2.10',
            '192.0.2.200',
            4,
        ));

        // Bridged /31 rejected
        $bridged31 = IpPoolConfigValidator::validate('bridged', '192.0.2.0/31', '192.0.2.1', ipVersion: 4);
        $this->assertArrayHasKey('cidr', $bridged31);

        // Link-local 169.254.0.0/16 rejected everywhere
        $llCidr = IpPoolConfigValidator::validate('routed', '169.254.1.0/24', ipVersion: 4);
        $this->assertArrayHasKey('cidr', $llCidr);
        $llGw = IpPoolConfigValidator::validate('bridged', '192.0.2.0/24', '169.254.0.1', ipVersion: 4);
        $this->assertArrayHasKey('gateway', $llGw);
        $llExcl = IpPoolConfigValidator::validate('routed', '192.0.2.0/24', excludedIps: ['169.254.1.10'], ipVersion: 4);
        $this->assertArrayHasKey('excluded_ips', $llExcl);

        // Mixed-family IPv6 inside IPv4 pool rejected
        $this->assertArrayHasKey('cidr', IpPoolConfigValidator::validate('routed', '2001:db8::/64', ipVersion: 4));
        $this->assertArrayHasKey('gateway', IpPoolConfigValidator::validate('bridged', '192.0.2.0/24', '2001:db8::1', ipVersion: 4));
        $this->assertArrayHasKey('first_usable', IpPoolConfigValidator::validate('routed', '192.0.2.0/24', firstUsable: '2001:db8::2', ipVersion: 4));
        $this->assertArrayHasKey('excluded_ips', IpPoolConfigValidator::validate('routed', '192.0.2.0/24', excludedIps: ['2001:db8::3'], ipVersion: 4));
    }

    public function test_ipv6_prefix_limits_per_network_mode_and_host_bits_accepted(): void
    {
        // Documentation and ULA allowed; host bits accepted
        $this->assertSame([], IpPoolConfigValidator::validate('routed', '2001:db8::42/64', ipVersion: 6));
        $this->assertSame([], IpPoolConfigValidator::validate('routed', 'fd12:3456:789a::/48', ipVersion: 6));
        $this->assertSame([], IpPoolConfigValidator::validate('routed', '2001:db8::/127', ipVersion: 6));
        $this->assertSame([], IpPoolConfigValidator::validate('routed', '2001:db8::5/128', ipVersion: 6));
        $this->assertSame([], IpPoolConfigValidator::validate('manual', '2001:db8::/128', ipVersion: 6));

        // /47 rejected across all modes
        $this->assertArrayHasKey('cidr', IpPoolConfigValidator::validate('routed', '2001:db8::/47', ipVersion: 6));
        $this->assertArrayHasKey('cidr', IpPoolConfigValidator::validate('bridged', '2001:db8::/47', 'fe80::1', ipVersion: 6));

        // Bridged and macvlan allow /48-/126 but reject /127 and /128
        $this->assertSame([], IpPoolConfigValidator::validate('bridged', '2001:db8::/126', 'fe80::1', ipVersion: 6));
        $this->assertSame([], IpPoolConfigValidator::validate('macvlan', '2001:db8::/64', 'fe80::1', ipVersion: 6));
        $this->assertArrayHasKey('cidr', IpPoolConfigValidator::validate('bridged', '2001:db8::/127', 'fe80::1', ipVersion: 6));
        $this->assertArrayHasKey('cidr', IpPoolConfigValidator::validate('macvlan', '2001:db8::1/128', 'fe80::1', ipVersion: 6));
    }

    public function test_ipv6_forbidden_addresses_and_ranges_are_rejected(): void
    {
        foreach ([
            '::/128',
            '::/64',
            '::1/128',
            'ff00::/48',
            'fe80::/64',
            '::ffff:0:0/96',
            '::ffff:192.0.2.0/120',
        ] as $forbiddenCidr) {
            $errors = IpPoolConfigValidator::validate('routed', $forbiddenCidr, ipVersion: 6);
            $this->assertArrayHasKey('cidr', $errors, "Expected forbidden CIDR {$forbiddenCidr} to fail.");
        }

        foreach (['::', '::1', 'ff02::1', 'fe80::1', '::ffff:192.0.2.1'] as $forbiddenAddr) {
            $this->assertArrayHasKey(
                'first_usable',
                IpPoolConfigValidator::validate('routed', '2001:db8::/64', firstUsable: $forbiddenAddr, ipVersion: 6),
            );
            $this->assertArrayHasKey(
                'excluded_ips',
                IpPoolConfigValidator::validate('routed', '2001:db8::/64', excludedIps: [$forbiddenAddr], ipVersion: 6),
            );
        }
    }

    public function test_ipv6_usable_range_enforces_rfc2526_and_ordering(): void
    {
        // /64 max usable is last - 128 (...ff7f); ...ff80 is inside reserved RFC 2526 anycast range
        $this->assertSame([], IpPoolConfigValidator::validate(
            'routed',
            '2001:db8::/64',
            firstUsable: '2001:db8::1',
            lastUsable: '2001:db8::ffff:ffff:ffff:ff7f',
            ipVersion: 6,
        ));
        $this->assertArrayHasKey('last_usable', IpPoolConfigValidator::validate(
            'routed',
            '2001:db8::/64',
            lastUsable: '2001:db8::ffff:ffff:ffff:ff80',
            ipVersion: 6,
        ));

        // /65 allows all the way up to last
        $this->assertSame([], IpPoolConfigValidator::validate(
            'routed',
            '2001:db8::/65',
            firstUsable: '2001:db8::1',
            lastUsable: '2001:db8::7fff:ffff:ffff:ffff',
            ipVersion: 6,
        ));

        // first > last rejected
        $this->assertArrayHasKey('first_usable', IpPoolConfigValidator::validate(
            'routed',
            '2001:db8::/64',
            firstUsable: '2001:db8::20',
            lastUsable: '2001:db8::10',
            ipVersion: 6,
        ));
    }

    public function test_ipv6_gateway_rules_per_network_mode(): void
    {
        // Routed: optional; inside CIDR allowed; network address (< /127) and link-local rejected
        $this->assertSame([], IpPoolConfigValidator::validate('routed', '2001:db8::/64', null, ipVersion: 6));
        $this->assertSame([], IpPoolConfigValidator::validate('routed', '2001:db8::/64', '2001:db8::1', ipVersion: 6));
        $this->assertArrayHasKey('gateway', IpPoolConfigValidator::validate('routed', '2001:db8::/64', '2001:db8::', ipVersion: 6));
        $this->assertArrayHasKey('gateway', IpPoolConfigValidator::validate('routed', '2001:db8::/64', 'fe80::1', ipVersion: 6));
        $this->assertArrayHasKey('gateway', IpPoolConfigValidator::validate('routed', '2001:db8::/64', '2001:db9::1', ipVersion: 6));

        // Bridged / macvlan: required; link-local OR inside-CIDR non-network allowed
        $this->assertArrayHasKey('gateway', IpPoolConfigValidator::validate('bridged', '2001:db8::/64', null, ipVersion: 6));
        $this->assertArrayHasKey('gateway', IpPoolConfigValidator::validate('macvlan', '2001:db8::/64', '', ipVersion: 6));
        $this->assertSame([], IpPoolConfigValidator::validate('bridged', '2001:db8::/64', 'fe80::1', ipVersion: 6));
        $this->assertSame([], IpPoolConfigValidator::validate('macvlan', '2001:db8::/64', 'fe80::1', ipVersion: 6));
        $this->assertSame([], IpPoolConfigValidator::validate('bridged', '2001:db8::/64', '2001:db8::1', ipVersion: 6));
        $this->assertArrayHasKey('gateway', IpPoolConfigValidator::validate('bridged', '2001:db8::/64', '2001:db8::', ipVersion: 6));
        $this->assertArrayHasKey('gateway', IpPoolConfigValidator::validate('bridged', '2001:db8::/64', '2001:db9::1', ipVersion: 6));
        $this->assertArrayHasKey('gateway', IpPoolConfigValidator::validate('bridged', '2001:db8::/64', '192.0.2.1', ipVersion: 6));

        // Manual: optional; link-local or inside-CIDR allowed
        $this->assertSame([], IpPoolConfigValidator::validate('manual', '2001:db8::/64', null, ipVersion: 6));
        $this->assertSame([], IpPoolConfigValidator::validate('manual', '2001:db8::/64', 'fe80::1', ipVersion: 6));
        $this->assertSame([], IpPoolConfigValidator::validate('manual', '2001:db8::/64', '2001:db8::1', ipVersion: 6));
        $this->assertArrayHasKey('gateway', IpPoolConfigValidator::validate('manual', '2001:db8::/64', '2001:db9::1', ipVersion: 6));
    }

    public function test_ipv6_excluded_ips_must_be_single_addresses_inside_cidr_and_respect_max_limit(): void
    {
        $this->assertSame([], IpPoolConfigValidator::validate(
            'routed',
            '2001:db8::/64',
            excludedIps: ['2001:db8::1', '2001:db8::10'],
            ipVersion: 6,
        ));

        // CIDR / range entry rejected
        $this->assertArrayHasKey('excluded_ips', IpPoolConfigValidator::validate(
            'routed',
            '2001:db8::/64',
            excludedIps: ['2001:db8::/120'],
            ipVersion: 6,
        ));

        // Outside pool CIDR rejected
        $this->assertArrayHasKey('excluded_ips', IpPoolConfigValidator::validate(
            'routed',
            '2001:db8::/64',
            excludedIps: ['2001:db9::1'],
            ipVersion: 6,
        ));

        // Mixed-family IPv4 rejected
        $this->assertArrayHasKey('excluded_ips', IpPoolConfigValidator::validate(
            'routed',
            '2001:db8::/64',
            excludedIps: ['192.0.2.1'],
            ipVersion: 6,
        ));

        // Max excluded IPs enforced from config('network.max_excluded_ips')
        config(['network.max_excluded_ips' => 2]);
        $errors = IpPoolConfigValidator::validate(
            'routed',
            '2001:db8::/64',
            excludedIps: ['2001:db8::1', '2001:db8::2', '2001:db8::3'],
            ipVersion: 6,
        );
        $this->assertArrayHasKey('excluded_ips', $errors);
    }
}
