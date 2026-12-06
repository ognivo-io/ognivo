<?php

declare(strict_types=1);

namespace App\Services\Hypervisor;

use App\Enums\Network\NetworkMode;
use DomainException;
use InvalidArgumentException;

/**
 * Builds Incus/LXD `eth0` NIC device specifications with mandatory MAC and optional ingress/egress bandwidth limits.
 */
final class NicDeviceBuilder
{
    /**
     * Incus NIC bandwidth limit keys mapped by traffic direction.
     *
     * @var array{download: string, upload: string}
     */
    public const array LIMIT_KEYS = [
        'download' => 'limits.ingress',
        'upload' => 'limits.egress',
    ];

    /**
     * Build the `eth0` NIC device specification for `routed`, `bridged`, or `macvlan` mode.
     *
     * @return array<string, string>
     */
    public function build(
        NetworkMode $networkMode,
        string $parentInterface,
        ?string $ipv4 = null,
        ?string $ipv6 = null,
        ?string $macAddress = null,
        ?int $downloadMbps = null,
        ?int $uploadMbps = null,
    ): array {
        if ($networkMode->isManual()) {
            throw new InvalidArgumentException(sprintf('Unsupported NIC network mode "%s".', $networkMode->value));
        }

        // UNVERIFIED (Spike S3): Incus macvlan NIC limits.ingress/egress rejection pending live Incus verification.
        if ($networkMode->isMacvlan() && ($downloadMbps !== null || $uploadMbps !== null)) {
            throw new DomainException('NETWORK_LIMIT_NOT_SUPPORTED_MODE: Network bandwidth limits (limits.ingress/limits.egress) are not supported on macvlan NICs.');
        }

        $trimmedMac = $macAddress !== null ? trim($macAddress) : '';
        if ($trimmedMac === '') {
            throw new InvalidArgumentException('NIC device requires a non-empty MAC address (Invariant I5).');
        }

        $nic = [
            'type' => 'nic',
            'nictype' => $networkMode->value,
            'parent' => $parentInterface,
        ];

        if ($networkMode->isRouted()) {
            $trimmedIpv4 = $ipv4 !== null ? trim($ipv4) : '';
            if ($trimmedIpv4 !== '') {
                $nic['ipv4.address'] = $trimmedIpv4;
            }

            $trimmedIpv6 = $ipv6 !== null ? trim($ipv6) : '';
            if ($trimmedIpv6 !== '') {
                $nic['ipv6.address'] = $trimmedIpv6;
            }
        } else {
            // UNVERIFIED (Spike S1): bridged/macvlan omit ipv4.address/ipv6.address and security.*_filtering until Spike S1 verifies unmanaged bridge behavior.
        }

        $nic['hwaddr'] = $trimmedMac;

        if ($networkMode->supportsBandwidthLimits()) {
            if ($downloadMbps !== null) {
                $nic[self::LIMIT_KEYS['download']] = sprintf('%dMbit', $downloadMbps);
            }

            if ($uploadMbps !== null) {
                $nic[self::LIMIT_KEYS['upload']] = sprintf('%dMbit', $uploadMbps);
            }
        }

        return $nic;
    }
}
