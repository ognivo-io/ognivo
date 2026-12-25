<?php

declare(strict_types=1);

use App\Enums\Storage\InstanceTypeScope;
use App\Enums\Storage\StorageDriver;
use App\Enums\Storage\StoragePoolStatus;
use App\Enums\Storage\StoragePoolUsage;
use App\Enums\Vm\InstanceType;

it('exposes accurate capability matrix for all 11 StorageDriver cases', function (): void {
    expect(StorageDriver::cases())->toHaveCount(11);

    $matrix = [
        [StorageDriver::Zfs, true, ['filesystem', 'block'], true, false, true, false],
        [StorageDriver::Lvm, true, ['filesystem', 'block'], true, true, true, true],
        [StorageDriver::LvmCluster, true, ['filesystem', 'block'], true, true, true, true],
        [StorageDriver::Btrfs, true, ['filesystem', 'block'], true, true, true, false],
        [StorageDriver::Dir, true, ['filesystem', 'block'], false, true, false, false],
        [StorageDriver::Ceph, true, ['filesystem', 'block'], true, true, true, false],
        [StorageDriver::TrueNas, true, ['filesystem', 'block'], true, false, true, false],
        [StorageDriver::Linstor, true, ['filesystem', 'block'], true, false, true, false],
        [StorageDriver::CephFs, false, ['filesystem'], true, true, true, false],
        [StorageDriver::CephObject, false, [], false, false, false, false],
        [StorageDriver::Unknown, false, [], false, false, false, false],
    ];

    foreach ($matrix as [$driver, $root, $volTypes, $cow, $nonLatest, $diskQuota, $ioLimits]) {
        expect($driver->supportsRoot())->toBe($root, $driver->value.' supportsRoot');
        expect($driver->supportedVolumeTypes())->toBe($volTypes, $driver->value.' supportedVolumeTypes');
        expect($driver->supportsSnapshotsCow())->toBe($cow, $driver->value.' supportsSnapshotsCow');
        expect($driver->supportsNonLatestSnapshotRestore())->toBe($nonLatest, $driver->value.' supportsNonLatestSnapshotRestore');
        expect($driver->enforcesContainerDiskQuota())->toBe($diskQuota, $driver->value.' enforcesContainerDiskQuota');
        expect($driver->enforcesContainerIoLimits())->toBe($ioLimits, $driver->value.' enforcesContainerIoLimits');
    }
});

it('fails closed to Unknown for unrecognized or null drivers', function (): void {
    expect(StorageDriver::fromTolerant(null))->toBe(StorageDriver::Unknown);
    expect(StorageDriver::fromTolerant(''))->toBe(StorageDriver::Unknown);
    expect(StorageDriver::fromTolerant('mysteryfs'))->toBe(StorageDriver::Unknown);
    expect(StorageDriver::fromTolerant(' ZFS '))->toBe(StorageDriver::Zfs);
});

it('maps Incus pool statuses and helper predicates accurately', function (): void {
    expect(StoragePoolStatus::fromIncus('Created'))->toBe(StoragePoolStatus::Created);
    expect(StoragePoolStatus::fromIncus('Pending'))->toBe(StoragePoolStatus::Pending);
    expect(StoragePoolStatus::fromIncus('Errored'))->toBe(StoragePoolStatus::Error);
    expect(StoragePoolStatus::fromIncus('Unknown'))->toBe(StoragePoolStatus::Error);
    expect(StoragePoolStatus::fromIncus(null))->toBe(StoragePoolStatus::Error);
    expect(StoragePoolStatus::Created->isHealthy())->toBeTrue();
    expect(StoragePoolStatus::Missing->isHealthy())->toBeFalse();
});

it('evaluates pool usage roles and instance type scopes accurately', function (): void {
    expect(StoragePoolUsage::Instances->allowsInstances())->toBeTrue();
    expect(StoragePoolUsage::Instances->allowsVolumes())->toBeFalse();
    expect(StoragePoolUsage::Volumes->allowsInstances())->toBeFalse();
    expect(StoragePoolUsage::Volumes->allowsVolumes())->toBeTrue();
    expect(StoragePoolUsage::InstancesAndVolumes->allowsInstances())->toBeTrue();
    expect(StoragePoolUsage::InstancesAndVolumes->allowsVolumes())->toBeTrue();

    expect(InstanceTypeScope::Both->matches(InstanceType::VirtualMachine))->toBeTrue();
    expect(InstanceTypeScope::Both->matches(InstanceType::Container))->toBeTrue();
    expect(InstanceTypeScope::VirtualMachine->matches(InstanceType::VirtualMachine))->toBeTrue();
    expect(InstanceTypeScope::VirtualMachine->matches(InstanceType::Container))->toBeFalse();
    expect(InstanceTypeScope::Container->matches(InstanceType::Container))->toBeTrue();
    expect(InstanceTypeScope::Container->matches(InstanceType::VirtualMachine))->toBeFalse();
});
