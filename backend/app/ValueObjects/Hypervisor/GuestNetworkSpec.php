<?php

declare(strict_types=1);

namespace App\ValueObjects\Hypervisor;

use App\Enums\Network\NetworkMode;
use App\Enums\Vm\InstanceType;

/**
 * Immutable guest network specification passed to GuestOsAdapterInterface::buildNetworkConfig().
 */
final readonly class GuestNetworkSpec
{
    /**
     * @param  list<GuestAddress>  $addresses
     * @param  list<string>  $dnsServers
     */
    public function __construct(
        public string $mac,
        public InstanceType $instanceType,
        public NetworkMode $mode,
        public array $addresses,
        public array $dnsServers,
    ) {}
}
