<?php

declare(strict_types=1);

namespace App\Enums\Storage;

/**
 * Incus/LXD storage pool driver with fail-closed capability matrix.
 */
enum StorageDriver: string
{
    case Zfs = 'zfs';
    case Lvm = 'lvm';
    case LvmCluster = 'lvmcluster';
    case Btrfs = 'btrfs';
    case Dir = 'dir';
    case Ceph = 'ceph';
    case TrueNas = 'truenas';
    case Linstor = 'linstor';
    case CephFs = 'cephfs';
    case CephObject = 'cephobject';
    case Unknown = 'unknown';

    /**
     * Resolve a raw driver string into a known enum case, failing closed to Unknown.
     */
    public static function fromTolerant(?string $value): self
    {
        if ($value === null) {
            return self::Unknown;
        }

        $normalized = strtolower(trim($value));

        return self::tryFrom($normalized) ?? self::Unknown;
    }

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }

    /**
     * Whether this driver supports instance root disks.
     */
    public function supportsRoot(): bool
    {
        return match ($this) {
            self::Zfs,
            self::Lvm,
            self::LvmCluster,
            self::Btrfs,
            self::Dir,
            self::Ceph,
            self::TrueNas,
            self::Linstor => true,
            self::CephFs,
            self::CephObject,
            self::Unknown => false,
        };
    }

    /**
     * Supported custom volume content types for this driver.
     *
     * @return list<string>
     */
    public function supportedVolumeTypes(): array
    {
        return match ($this) {
            self::Zfs,
            self::Lvm,
            self::LvmCluster,
            self::Btrfs,
            self::Dir,
            self::Ceph,
            self::TrueNas,
            self::Linstor => ['filesystem', 'block'],
            self::CephFs => ['filesystem'],
            self::CephObject,
            self::Unknown => [],
        };
    }

    /**
     * Whether this driver uses copy-on-write snapshots.
     */
    public function supportsSnapshotsCow(): bool
    {
        return match ($this) {
            self::Zfs,
            self::Lvm,
            self::LvmCluster,
            self::Btrfs,
            self::Ceph,
            self::TrueNas,
            self::Linstor,
            self::CephFs => true,
            self::Dir,
            self::CephObject,
            self::Unknown => false,
        };
    }

    /**
     * Whether this driver supports restoring a non-latest snapshot without removing newer ones.
     */
    public function supportsNonLatestSnapshotRestore(): bool
    {
        return match ($this) {
            self::Lvm,
            self::LvmCluster,
            self::Btrfs,
            self::Dir,
            self::Ceph,
            self::CephFs => true,
            self::Zfs,
            self::TrueNas,
            self::Linstor,
            self::CephObject,
            self::Unknown => false,
        };
    }

    /**
     * Whether this driver enforces container root disk size quotas natively.
     */
    public function enforcesContainerDiskQuota(): bool
    {
        return match ($this) {
            self::Zfs,
            self::Lvm,
            self::LvmCluster,
            self::Btrfs,
            self::Ceph,
            self::TrueNas,
            self::Linstor,
            self::CephFs => true,
            self::Dir,
            self::CephObject,
            self::Unknown => false,
        };
    }

    /**
     * Forward-compatibility hook indicating whether container I/O limits are enforced.
     */
    public function enforcesContainerIoLimits(): bool
    {
        return match ($this) {
            self::Lvm,
            self::LvmCluster => true,
            self::Zfs,
            self::Btrfs,
            self::Dir,
            self::Ceph,
            self::TrueNas,
            self::Linstor,
            self::CephFs,
            self::CephObject,
            self::Unknown => false,
        };
    }
}
