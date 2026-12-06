<?php

declare(strict_types=1);

namespace App\Enums\Network;

/**
 * IP pool network attachment mode controlling hypervisor NIC and guest routing behavior.
 */
enum NetworkMode: string
{
    case Routed = 'routed';
    case Bridged = 'bridged';
    case Macvlan = 'macvlan';
    case Manual = 'manual';

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }

    /**
     * Modes that do not support hypervisor NIC ingress/egress bandwidth limits.
     *
     * @return list<string>
     */
    public static function bandwidthUnsupportedValues(): array
    {
        return [self::Manual->value, self::Macvlan->value];
    }

    public function isRouted(): bool
    {
        return $this === self::Routed;
    }

    public function isBridged(): bool
    {
        return $this === self::Bridged;
    }

    public function isMacvlan(): bool
    {
        return $this === self::Macvlan;
    }

    public function isManual(): bool
    {
        return $this === self::Manual;
    }

    public function isLayer2(): bool
    {
        return $this === self::Bridged || $this === self::Macvlan;
    }

    public function supportsBandwidthLimits(): bool
    {
        return $this === self::Routed || $this === self::Bridged;
    }

    public function requiresParentInterface(): bool
    {
        return $this !== self::Manual;
    }

    public function allowsIpv6LinkLocalGateway(): bool
    {
        return $this !== self::Routed;
    }

    public function requiresGatewayForPrefix(int $ipVersion, ?int $cidrPrefix): bool
    {
        return $this->isLayer2()
            || ($ipVersion === 4 && $this === self::Manual && $cidrPrefix !== null && $cidrPrefix <= 30);
    }

    public function effectiveHypervisorNicMode(): self
    {
        return $this->isLayer2() ? $this : self::Routed;
    }
}
