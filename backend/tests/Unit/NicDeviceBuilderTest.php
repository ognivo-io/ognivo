<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Enums\Network\NetworkMode;
use App\Services\Hypervisor\NicDeviceBuilder;
use DomainException;
use InvalidArgumentException;
use Tests\TestCase;

final class NicDeviceBuilderTest extends TestCase
{
    private NicDeviceBuilder $builder;

    protected function setUp(): void
    {
        parent::setUp();

        $this->builder = new NicDeviceBuilder;
    }

    public function test_limit_keys_constant_matches_incus_ingress_and_egress_keys(): void
    {
        $this->assertSame([
            'download' => 'limits.ingress',
            'upload' => 'limits.egress',
        ], NicDeviceBuilder::LIMIT_KEYS);
    }

    public function test_builds_routed_ipv4_only_nic_device_with_and_without_bandwidth_limits(): void
    {
        $withoutLimits = $this->builder->build(
            networkMode: NetworkMode::Routed,
            parentInterface: 'bond0',
            ipv4: '203.0.113.25',
            macAddress: '02:54:cb:00:71:19',
        );

        $this->assertSame([
            'type' => 'nic',
            'nictype' => 'routed',
            'parent' => 'bond0',
            'ipv4.address' => '203.0.113.25',
            'hwaddr' => '02:54:cb:00:71:19',
        ], $withoutLimits);

        $withLimits = $this->builder->build(
            networkMode: NetworkMode::Routed,
            parentInterface: 'bond0',
            ipv4: '203.0.113.25',
            macAddress: '02:54:cb:00:71:19',
            downloadMbps: 1000,
            uploadMbps: 500,
        );

        $this->assertSame([
            'type' => 'nic',
            'nictype' => 'routed',
            'parent' => 'bond0',
            'ipv4.address' => '203.0.113.25',
            'hwaddr' => '02:54:cb:00:71:19',
            'limits.ingress' => '1000Mbit',
            'limits.egress' => '500Mbit',
        ], $withLimits);
    }

    public function test_builds_routed_dual_stack_and_ipv6_only_nic_devices(): void
    {
        $dualStack = $this->builder->build(
            networkMode: NetworkMode::Routed,
            parentInterface: 'eth0',
            ipv4: '203.0.113.25',
            ipv6: '2001:db8:100::25',
            macAddress: '02:54:cb:00:71:19',
            downloadMbps: 500,
            uploadMbps: 250,
        );

        $this->assertSame([
            'type' => 'nic',
            'nictype' => 'routed',
            'parent' => 'eth0',
            'ipv4.address' => '203.0.113.25',
            'ipv6.address' => '2001:db8:100::25',
            'hwaddr' => '02:54:cb:00:71:19',
            'limits.ingress' => '500Mbit',
            'limits.egress' => '250Mbit',
        ], $dualStack);
        $this->assertArrayNotHasKey('ipv4.gateway', $dualStack);
        $this->assertArrayNotHasKey('ipv6.gateway', $dualStack);

        $ipv6Only = $this->builder->build(
            networkMode: NetworkMode::Routed,
            parentInterface: 'eth0',
            ipv4: null,
            ipv6: '2001:db8:100::26',
            macAddress: '02:54:cb:00:71:1a',
        );

        $this->assertSame([
            'type' => 'nic',
            'nictype' => 'routed',
            'parent' => 'eth0',
            'ipv6.address' => '2001:db8:100::26',
            'hwaddr' => '02:54:cb:00:71:1a',
        ], $ipv6Only);
    }

    public function test_builds_bridged_and_macvlan_nic_devices_without_address_keys_and_with_mandatory_mac(): void
    {
        foreach ([NetworkMode::Bridged, NetworkMode::Macvlan] as $mode) {
            $withoutLimits = $this->builder->build(
                networkMode: $mode,
                parentInterface: 'incusbr0',
                ipv4: '198.51.100.50',
                ipv6: '2001:db8:200::50',
                macAddress: '02:54:0a:f1:4f:32',
            );

            $this->assertSame([
                'type' => 'nic',
                'nictype' => $mode->value,
                'parent' => 'incusbr0',
                'hwaddr' => '02:54:0a:f1:4f:32',
            ], $withoutLimits);
            $this->assertArrayNotHasKey('ipv4.address', $withoutLimits);
            $this->assertArrayNotHasKey('ipv6.address', $withoutLimits);
            $this->assertArrayNotHasKey('limits.ingress', $withoutLimits);
            $this->assertArrayNotHasKey('limits.egress', $withoutLimits);
        }

        $bridgedWithLimits = $this->builder->build(
            networkMode: NetworkMode::Bridged,
            parentInterface: 'incusbr0',
            ipv4: '198.51.100.50',
            ipv6: '2001:db8:200::50',
            macAddress: '02:54:0a:f1:4f:32',
            downloadMbps: 250,
            uploadMbps: 100,
        );

        $this->assertSame([
            'type' => 'nic',
            'nictype' => 'bridged',
            'parent' => 'incusbr0',
            'hwaddr' => '02:54:0a:f1:4f:32',
            'limits.ingress' => '250Mbit',
            'limits.egress' => '100Mbit',
        ], $bridgedWithLimits);
    }

    public function test_rejects_macvlan_nic_when_bandwidth_limits_are_provided(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('NETWORK_LIMIT_NOT_SUPPORTED_MODE');

        $this->builder->build(
            networkMode: NetworkMode::Macvlan,
            parentInterface: 'eno1',
            ipv4: '198.51.100.50',
            macAddress: '02:54:0a:f1:4f:32',
            downloadMbps: 250,
            uploadMbps: null,
        );
    }

    public function test_throws_when_mac_address_is_missing_or_empty(): void
    {
        foreach ([null, '', '   '] as $missingMac) {
            try {
                $this->builder->build(
                    networkMode: NetworkMode::Routed,
                    parentInterface: 'eth0',
                    ipv4: '203.0.113.25',
                    macAddress: $missingMac,
                );
                $this->fail('Expected InvalidArgumentException when MAC address is missing.');
            } catch (InvalidArgumentException $e) {
                $this->assertStringContainsString('MAC address', $e->getMessage());
            }
        }
    }

    public function test_throws_on_unsupported_network_mode(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->builder->build(
            networkMode: NetworkMode::Manual,
            parentInterface: 'eth0',
            macAddress: '02:54:00:00:00:01',
        );
    }
}
