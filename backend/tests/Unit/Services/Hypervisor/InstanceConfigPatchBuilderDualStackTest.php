<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Hypervisor;

use App\Services\Hypervisor\InstanceConfigPatchBuilder;
use App\ValueObjects\Hypervisor\InstanceResourceSpec;
use App\ValueObjects\Hypervisor\NetworkLimitsSpec;

it('preserves ipv6.address, ipv4.address, and hwaddr on eth0 during plan bandwidth updates', function (): void {
    $builder = new InstanceConfigPatchBuilder;

    $current = [
        'name' => 'vps-dualstack-01',
        'type' => 'virtual-machine',
        'status' => 'Running',
        'config' => [
            'cloud-init.user-data' => "#cloud-config\nhostname: vps-dualstack-01\n",
            'cloud-init.network-config' => "network:\n  version: 2\n",
            'limits.cpu' => '2',
            'limits.memory' => '2048MiB',
        ],
        'devices' => [
            'root' => [
                'type' => 'disk',
                'path' => '/',
                'pool' => 'tank',
                'size' => '20GiB',
            ],
            'eth0' => [
                'type' => 'nic',
                'nictype' => 'routed',
                'parent' => 'bond0',
                'ipv4.address' => '198.51.100.20',
                'ipv6.address' => '2001:db8:100::20',
                'hwaddr' => '02:54:aa:bb:cc:11',
                'limits.ingress' => '100Mbit',
                'limits.egress' => '50Mbit',
            ],
        ],
    ];

    $upgraded = $builder->buildPutPayload($current, new InstanceResourceSpec(
        cpuCores: 4,
        ramMb: 4096,
        diskGb: 40,
        instanceType: 'virtual-machine',
        network: new NetworkLimitsSpec(downloadMbps: 1000, uploadMbps: 500),
    ));

    expect($upgraded['devices']['eth0'])->toBe([
        'type' => 'nic',
        'nictype' => 'routed',
        'parent' => 'bond0',
        'ipv4.address' => '198.51.100.20',
        'ipv6.address' => '2001:db8:100::20',
        'hwaddr' => '02:54:aa:bb:cc:11',
        'limits.ingress' => '1000Mbit',
        'limits.egress' => '500Mbit',
    ]);

    $unlimited = $builder->buildPutPayload($upgraded, new InstanceResourceSpec(
        cpuCores: 4,
        ramMb: 4096,
        diskGb: 40,
        instanceType: 'virtual-machine',
        network: null,
    ));

    expect($unlimited['devices']['eth0'])->toBe([
        'type' => 'nic',
        'nictype' => 'routed',
        'parent' => 'bond0',
        'ipv4.address' => '198.51.100.20',
        'ipv6.address' => '2001:db8:100::20',
        'hwaddr' => '02:54:aa:bb:cc:11',
    ]);
});
