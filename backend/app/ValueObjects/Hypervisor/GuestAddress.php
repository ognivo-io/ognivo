<?php

declare(strict_types=1);

namespace App\ValueObjects\Hypervisor;

/**
 * Immutable guest IP address configuration for a single address family (IPv4 or IPv6).
 */
final readonly class GuestAddress
{
    /**
     * @param  4|6  $family
     */
    public function __construct(
        public int $family,
        public string $address,
        public int $prefix,
        public ?string $gateway,
        public bool $onLink,
    ) {}
}
