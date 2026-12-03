<?php

declare(strict_types=1);

namespace App\ValueObjects\Hypervisor;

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
        public string $instanceType,
        public string $mode,
        public array $addresses,
        public array $dnsServers,
    ) {}
}
