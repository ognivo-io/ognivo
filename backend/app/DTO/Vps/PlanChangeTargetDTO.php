<?php

declare(strict_types=1);

namespace App\DTO\Vps;

use App\Enums\Snapshot\AutoSnapshotFrequency;
use App\Enums\Vm\InstanceType;
use App\Models\VpsPlanVersion;

/**
 * Represents either a published VPS plan version or a custom resource specification
 * as the target of a VM resource change.
 */
final readonly class PlanChangeTargetDTO
{
    private function __construct(
        public ?VpsPlanVersion $version,
        public int $cpuCores,
        public int $ramMb,
        public int $diskGb,
        public InstanceType $instanceType,
        public ?int $netDownloadMbps,
        public ?int $netUploadMbps,
        public ?AutoSnapshotFrequency $autoSnapshotFrequency = null,
        public ?int $autoSnapshotRetention = null,
    ) {}

    public static function fromVersion(VpsPlanVersion $version): self
    {
        return new self(
            version: $version,
            cpuCores: (int) $version->cpu_cores,
            ramMb: (int) $version->ram_mb,
            diskGb: (int) $version->disk_gb,
            instanceType: $version->instance_type,
            netDownloadMbps: $version->net_download_mbps,
            netUploadMbps: $version->net_upload_mbps,
            autoSnapshotFrequency: $version->auto_snapshot_frequency,
            autoSnapshotRetention: $version->auto_snapshot_retention,
        );
    }

    public static function fromCustom(
        int $cpuCores,
        int $ramMb,
        int $diskGb,
        InstanceType $instanceType,
        ?int $netDownloadMbps = null,
        ?int $netUploadMbps = null,
    ): self {
        return new self(
            version: null,
            cpuCores: $cpuCores,
            ramMb: $ramMb,
            diskGb: $diskGb,
            instanceType: $instanceType,
            netDownloadMbps: $netDownloadMbps,
            netUploadMbps: $netUploadMbps,
        );
    }

    public function isCustom(): bool
    {
        return $this->version === null;
    }

    /**
     * @return array<string, mixed>
     */
    public function toResourceSnapshot(): array
    {
        return [
            'cpu_cores' => $this->cpuCores,
            'ram_mb' => $this->ramMb,
            'disk_gb' => $this->diskGb,
            'net_download_mbps' => $this->netDownloadMbps,
            'net_upload_mbps' => $this->netUploadMbps,
        ];
    }
}
