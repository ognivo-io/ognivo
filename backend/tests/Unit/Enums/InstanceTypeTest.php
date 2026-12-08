<?php

declare(strict_types=1);

use App\Enums\Vm\InstanceType;

test('InstanceType exposes expected cases, values, predicates, and vm alias normalization', function (): void {
    expect(InstanceType::values())->toBe(['virtual-machine', 'container'])
        ->and(InstanceType::VirtualMachine->isVirtualMachine())->toBeTrue()
        ->and(InstanceType::VirtualMachine->isContainer())->toBeFalse()
        ->and(InstanceType::Container->isContainer())->toBeTrue()
        ->and(InstanceType::Container->isVirtualMachine())->toBeFalse()
        ->and(InstanceType::tryFromNormalized('vm'))->toBe(InstanceType::VirtualMachine)
        ->and(InstanceType::tryFromNormalized('virtual-machine'))->toBe(InstanceType::VirtualMachine)
        ->and(InstanceType::tryFromNormalized('container'))->toBe(InstanceType::Container)
        ->and(InstanceType::tryFromNormalized(InstanceType::Container))->toBe(InstanceType::Container)
        ->and(InstanceType::tryFromNormalized('unknown-type'))->toBeNull()
        ->and(InstanceType::tryFromNormalized(null))->toBeNull();
});
