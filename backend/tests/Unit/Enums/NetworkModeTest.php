<?php

declare(strict_types=1);

use App\Enums\Network\NetworkMode;

test('NetworkMode exposes expected backing values and predicates', function (): void {
    expect(NetworkMode::values())->toBe(['routed', 'bridged', 'macvlan', 'manual'])
        ->and(NetworkMode::bandwidthUnsupportedValues())->toBe(['manual', 'macvlan'])
        ->and(NetworkMode::Routed->isRouted())->toBeTrue()
        ->and(NetworkMode::Manual->isManual())->toBeTrue()
        ->and(NetworkMode::Bridged->isLayer2())->toBeTrue()
        ->and(NetworkMode::Macvlan->isLayer2())->toBeTrue()
        ->and(NetworkMode::Routed->isLayer2())->toBeFalse()
        ->and(NetworkMode::Routed->supportsBandwidthLimits())->toBeTrue()
        ->and(NetworkMode::Bridged->supportsBandwidthLimits())->toBeTrue()
        ->and(NetworkMode::Macvlan->supportsBandwidthLimits())->toBeFalse()
        ->and(NetworkMode::Manual->supportsBandwidthLimits())->toBeFalse()
        ->and(NetworkMode::Manual->requiresParentInterface())->toBeFalse()
        ->and(NetworkMode::Routed->requiresParentInterface())->toBeTrue()
        ->and(NetworkMode::Routed->allowsIpv6LinkLocalGateway())->toBeFalse()
        ->and(NetworkMode::Bridged->allowsIpv6LinkLocalGateway())->toBeTrue()
        ->and(NetworkMode::Manual->requiresGatewayForPrefix(4, 24))->toBeTrue()
        ->and(NetworkMode::Manual->requiresGatewayForPrefix(4, 32))->toBeFalse()
        ->and(NetworkMode::Bridged->effectiveHypervisorNicMode())->toBe(NetworkMode::Bridged)
        ->and(NetworkMode::Manual->effectiveHypervisorNicMode())->toBe(NetworkMode::Routed);
});
